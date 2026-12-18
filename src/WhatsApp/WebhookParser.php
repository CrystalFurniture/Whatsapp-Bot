<?php
declare(strict_types=1);

/**
 * Reads the parts of a Meta "messages" webhook the bot uses. Events for any other phone number on the same
 * Meta app are ignored, so the bot never answers for, or touches, another number.
 */
final class WebhookParser
{
    /**
     * @return array{messages: array<int, array{wamid:string, phone:string, type:string, body:string, timestamp:int, name:string}>,
     *               statuses: array<int, array{wamid:string, status:string, timestamp:int, error:string}>}
     */
    public static function parse(array $payload, string $phoneNumberId): array
    {
        $out = ['messages' => [], 'statuses' => []];
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            return $out;
        }
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (($change['field'] ?? '') !== 'messages'
                    || (string) ($value['metadata']['phone_number_id'] ?? '') !== $phoneNumberId) {
                    continue;
                }
                $names = [];
                foreach ($value['contacts'] ?? [] as $c) {
                    $names[(string) ($c['wa_id'] ?? '')] = (string) ($c['profile']['name'] ?? '');
                }
                foreach ($value['messages'] ?? [] as $m) {
                    if (!isset($m['id'], $m['from'])) {
                        continue;
                    }
                    $type = (string) ($m['type'] ?? '');
                    $body = $type === 'text' ? (string) ($m['text']['body'] ?? '') : '';
                    // A tapped reply button arrives as type "interactive" (or "button" for template buttons):
                    // stored as type "button" with the button's id as the body.
                    if ($type === 'interactive' && ($m['interactive']['type'] ?? '') === 'button_reply') {
                        [$type, $body] = ['button', (string) ($m['interactive']['button_reply']['id'] ?? '')];
                    } elseif ($type === 'button') {
                        $body = (string) ($m['button']['payload'] ?? '');
                    }
                    $out['messages'][] = [
                        'wamid' => (string) $m['id'],
                        'phone' => preg_replace('/\D+/', '', (string) $m['from']),
                        'type' => $type,
                        'body' => $body,
                        'timestamp' => (int) ($m['timestamp'] ?? 0),
                        'name' => $names[(string) $m['from']] ?? '',
                    ];
                }
                foreach ($value['statuses'] ?? [] as $s) {
                    if (!isset($s['id'], $s['status'])) {
                        continue;
                    }
                    $err = $s['errors'][0] ?? null;
                    $out['statuses'][] = [
                        'wamid' => (string) $s['id'],
                        'status' => (string) $s['status'],
                        'timestamp' => (int) ($s['timestamp'] ?? 0),
                        'error' => $err ? trim(($err['code'] ?? '') . ' ' . ($err['title'] ?? '') . ' ' . ($err['error_data']['details'] ?? '')) : '',
                    ];
                }
            }
        }
        return $out;
    }
}
