<?php
declare(strict_types=1);

/**
 * Handles stored messages and sends the replies. Run by bin/worker.php, never inside the webhook request,
 * so Meta always gets its "200 OK" at once and a slow stock lookup cannot cause repeated deliveries.
 *
 * For each message, in order:
 *   bot switched off -> no reply | older than 24 h -> no reply (outside WhatsApp's reply window)
 *   number not registered -> "not registered" (at most once a day per number), no stock
 *   too many messages -> "too quickly" (at most once a minute)
 *   button tap -> that button's reply | not text -> ask for text
 *   greeting / help -> welcome menu with buttons | thanks -> nothing | model numbers -> stock reply
 */
final class BotProcessor
{
    private const RETRY_DELAYS = [10, 30, 120, 600];   // seconds before attempts 2..5
    private const MAX_ATTEMPTS = 5;
    private const DAY = 86400;

    /** @var callable(string):void */
    private $log;

    public function __construct(
        private BotStore $store,
        private MessageSender $sender,
        private StockAnswerer $stock,
        private MessageInterpreter $interpreter,
        private Replies $replies,
        private array $cfg,
        ?callable $log = null,
    ) {
        $this->log = $log ?? static function (string $line): void {
        };
    }

    /** Store what a verified webhook delivered (used by the webhook). Returns [new messages, duplicates, statuses]. */
    public static function acceptWebhook(BotStore $store, array $payload, string $phoneNumberId, int $now): array
    {
        $parsed = WebhookParser::parse($payload, $phoneNumberId);
        $new = $dup = 0;
        foreach ($parsed['messages'] as $m) {
            $store->addInbound($m, $now) ? $new++ : $dup++;
        }
        foreach ($parsed['statuses'] as $s) {
            $store->applyStatus($s['wamid'], $s['status'], $s['error'] ?: null, $now);
        }
        return [$new, $dup, count($parsed['statuses'])];
    }

    public function processInbound(int $now): int
    {
        $rows = $this->store->pendingInbound();
        foreach ($rows as $row) {
            $t0 = microtime(true);
            try {
                [$status, $kind] = $this->handle($row, $now);
                $error = null;
            } catch (Throwable $e) {
                [$status, $kind, $error] = ['error', null, get_class($e) . ': ' . $e->getMessage()];
                log_enquiry_error($e, (string) $row['body']);
            }
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $this->store->finishInbound($row['wamid'], $status, $kind, $ms, $error, $now);
            ($this->log)(sprintf('IN  %s "%s" -> %s%s (%.1f s)', self::mask($row['phone']), self::short((string) $row['body'], $row['type']),
                $status, $kind ? "/$kind" : '', $ms / 1000));
        }
        return count($rows);
    }

    /** @return array{0:string, 1:?string} [inbound status, reply kind] */
    private function handle(array $row, int $now): array
    {
        $phone = (string) $row['phone'];
        $wamid = (string) $row['wamid'];

        if (empty($this->cfg['bot_enabled'])) {
            return ['disabled', null];
        }
        if ((int) $row['wa_timestamp'] > 0 && $now - (int) $row['wa_timestamp'] > self::DAY) {
            return ['expired', null];
        }

        $sender = $this->store->sender($phone);
        if (!$sender || !(int) $sender['active']) {
            if (!$this->store->repliedRecently($phone, 'unregistered', $now - self::DAY)) {
                $this->reply($wamid, $phone, 'unregistered', $this->replies->get('unregistered'), $now);
                return ['unauthorized', 'unregistered'];
            }
            return ['unauthorized', null];
        }

        $perMinute = (int) ($this->cfg['rate_per_minute'] ?? 10);
        $perDay = (int) ($this->cfg['rate_per_day'] ?? 300);
        if ($this->store->countInboundSince($phone, $now - 60) > $perMinute
            || $this->store->countInboundSince($phone, $now - self::DAY) > $perDay) {
            if (!$this->store->repliedRecently($phone, 'rate_limited', $now - 60)) {
                $this->reply($wamid, $phone, 'rate_limited', $this->replies->get('rate_limited'), $now);
                return ['rate_limited', 'rate_limited'];
            }
            return ['rate_limited', null];
        }

        if ($row['type'] === 'button') {
            $kind = Replies::BUTTON_REPLIES[(string) $row['body']] ?? 'help';
            $this->replyKind($wamid, $phone, $kind, $now);
            return ['done', $kind];
        }
        if ($row['type'] !== 'text') {
            $this->reply($wamid, $phone, 'non_text', $this->replies->get('non_text'), $now);
            return ['done', 'non_text'];
        }

        try {
            $intent = $this->interpreter->interpret((string) $row['body'], fn() => $this->stock->catalog());
            if ($intent['kind'] === 'ignore') {
                return ['ignored', null];
            }
            if ($intent['kind'] !== 'models') {
                $this->replyKind($wamid, $phone, $intent['kind'], $now);
                return ['done', $intent['kind']];
            }
            $text = $this->stock->answerModels($intent['models']);
            $kind = 'stock';
        } catch (Throwable $e) {
            log_enquiry_error($e, (string) $row['body']);
            $text = Formatter::UNAVAILABLE;            // never a guessed figure, never 0
            $kind = 'unavailable';
        }
        $this->reply($wamid, $phone, $kind, $text, $now);
        return ['done', $kind];
    }

    /** A fixed reply; the welcome and help texts go out as the button menu. */
    private function replyKind(string $inboundWamid, string $phone, string $kind, int $now): void
    {
        if (in_array($kind, Replies::MENU_KINDS, true)) {
            $this->store->queueOutbound($inboundWamid, $phone, $kind, $this->replies->get($kind), $now, Replies::MENU_BUTTONS);
            return;
        }
        $this->reply($inboundWamid, $phone, $kind, $this->replies->get($kind), $now);
    }

    private function reply(string $inboundWamid, string $phone, string $kind, string $text, int $now): void
    {
        foreach (Replies::split($text) as $part) {
            $this->store->queueOutbound($inboundWamid, $phone, $kind, $part, $now);
        }
    }

    /** Send queued replies; retry rate limits, Meta-side errors and timeouts with growing delays. */
    public function sendDue(int $now): int
    {
        $rows = $this->store->dueOutbound($now);
        foreach ($rows as $row) {
            $attempts = (int) $row['attempts'] + 1;
            $buttons = json_decode((string) ($row['buttons'] ?? ''), true) ?: [];
            // A menu stands on its own; other replies quote the message they answer.
            $res = $buttons
                ? $this->sender->sendText((string) $row['phone'], (string) $row['body'], null, $buttons, $this->replies->get('menu_footer'))
                : $this->sender->sendText((string) $row['phone'], (string) $row['body'], $row['inbound_wamid'] ?: null);
            if ($res['ok']) {
                $status = str_starts_with($res['wamid'], 'dryrun.') ? 'dry_run' : 'sent';
                $this->store->markOutbound((int) $row['id'], $status, $attempts, $now, $res['wamid'], null, $now);
                ($this->log)(sprintf('OUT #%d %s %s%s', $row['id'], self::mask($row['phone']), $status,
                    $status === 'dry_run' ? "\n" . self::indent((string) $row['body'] . ($buttons ? "\n[" . implode('] [', array_column($buttons, 'title')) . ']' : '')) : ''));
                continue;
            }
            if ($res['retryable'] && $attempts < self::MAX_ATTEMPTS) {
                $next = $now + self::RETRY_DELAYS[$attempts - 1];
                $this->store->markOutbound((int) $row['id'], 'retry', $attempts, $next, null, $res['error'], $now);
                ($this->log)(sprintf('OUT #%d %s retry %d in %d s: %s', $row['id'], self::mask($row['phone']), $attempts, $next - $now, $res['error']));
            } else {
                $this->store->markOutbound((int) $row['id'], 'failed', $attempts, $now, null, $res['error'], $now);
                ($this->log)(sprintf('OUT #%d %s FAILED: %s', $row['id'], self::mask($row['phone']), $res['error']));
            }
        }
        return count($rows);
    }

    public static function mask(string $phone): string
    {
        return strlen($phone) > 6 ? substr($phone, 0, 2) . str_repeat('x', strlen($phone) - 6) . substr($phone, -4) : $phone;
    }

    private static function short(string $body, string $type): string
    {
        $b = match ($type) {
            'text' => preg_replace('/\s+/', ' ', $body),
            'button' => "[button $body]",
            default => "[$type]",
        };
        return mb_strlen($b) > 60 ? mb_substr($b, 0, 57) . '...' : $b;
    }

    private static function indent(string $text): string
    {
        return '      | ' . str_replace("\n", "\n      | ", $text);
    }
}
