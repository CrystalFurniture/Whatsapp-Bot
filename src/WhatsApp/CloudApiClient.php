<?php
declare(strict_types=1);

interface MessageSender
{
    /**
     * Send a text message, or, with buttons, a message with up to 3 reply buttons.
     * @param array<int, array{id:string, title:string}> $buttons
     * @return array{ok:bool, wamid:string, retryable:bool, error:string}
     */
    public function sendText(string $to, string $body, ?string $replyToWamid = null, array $buttons = [], string $footer = ''): array;
}

/** Meta WhatsApp Cloud API: text and reply-button messages (inside the 24-hour customer service window, no template needed). */
final class CloudApiClient implements MessageSender
{
    public function __construct(private array $cfg)
    {
    }

    /**
     * curl options for verifying Meta's HTTPS certificate. With no ca_file set, Windows' own certificate store is
     * used, so HTTPS works on any PHP install, whether or not its php.ini names a CA bundle (a fresh PHP has none,
     * and a copied php.ini may name a file that is not on this PC). ca_file, when set, is used as well.
     */
    public static function tlsOptions(string $caFile): array
    {
        $opts = defined('CURLSSLOPT_NATIVE_CA') ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [];
        if ($caFile !== '') {
            $opts[CURLOPT_CAINFO] = $caFile;
        }
        return $opts;
    }

    public function sendText(string $to, string $body, ?string $replyToWamid = null, array $buttons = [], string $footer = ''): array
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to];
        if ($buttons) {
            $interactive = [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => array_map(
                    fn(array $b) => ['type' => 'reply', 'reply' => ['id' => $b['id'], 'title' => $b['title']]],
                    array_slice($buttons, 0, 3)
                )],
            ];
            if ($footer !== '') {
                $interactive['footer'] = ['text' => $footer];
            }
            $payload += ['type' => 'interactive', 'interactive' => $interactive];
        } else {
            $payload += ['type' => 'text', 'text' => ['preview_url' => false, 'body' => $body]];
        }
        if ($replyToWamid !== null) {
            $payload['context'] = ['message_id' => $replyToWamid];
        }
        $url = 'https://graph.facebook.com/' . $this->cfg['api_version'] . '/' . rawurlencode($this->cfg['phone_number_id']) . '/messages';
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->cfg['access_token'], 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ] + self::tlsOptions((string) ($this->cfg['ca_file'] ?? ''));
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'wamid' => '', 'retryable' => true, 'error' => 'Connection failed: ' . $curlErr];
        }
        $data = json_decode((string) $raw, true);
        if ($code >= 200 && $code < 300 && !empty($data['messages'][0]['id'])) {
            return ['ok' => true, 'wamid' => (string) $data['messages'][0]['id'], 'retryable' => false, 'error' => ''];
        }
        $msg = $data['error']['message'] ?? ('HTTP ' . $code);
        if (!empty($data['error']['error_data']['details'])) {
            $msg .= ' (' . $data['error']['error_data']['details'] . ')';
        }
        if (isset($data['error']['code'])) {
            $msg = $data['error']['code'] . ': ' . $msg;
        }
        // Worth retrying: rate limits, Meta-side errors and timeouts. Not: bad number, expired window, bad token.
        $retryable = $code === 429 || $code >= 500 || $code === 0;
        return ['ok' => false, 'wamid' => '', 'retryable' => $retryable, 'error' => $msg];
    }
}

/** Dry run: nothing leaves this computer; replies are only recorded. */
final class DryRunSender implements MessageSender
{
    private int $n = 0;

    public function sendText(string $to, string $body, ?string $replyToWamid = null, array $buttons = [], string $footer = ''): array
    {
        return ['ok' => true, 'wamid' => 'dryrun.' . date('YmdHis') . '.' . (++$this->n) . '.' . bin2hex(random_bytes(3)), 'retryable' => false, 'error' => ''];
    }
}
