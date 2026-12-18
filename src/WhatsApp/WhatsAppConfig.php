<?php
declare(strict_types=1);

final class WhatsAppConfig
{
    private const DEFAULTS = [
        'api_version' => 'v21.0',
        'send_enabled' => false,     // false = dry run: replies are recorded, nothing is sent to Meta
        'bot_enabled' => true,       // false = messages are stored but not answered
        'ca_file' => '',
        'rate_per_minute' => 10,
        'rate_per_day' => 300,
        'texts' => [],
    ];

    public static function load(string $file): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('WhatsApp config not found: ' . $file . ' (copy config/whatsapp.sample.php)');
        }
        $cfg = (require $file) + self::DEFAULTS;
        $required = ['app_secret', 'verify_token', 'phone_number_id'];
        if (!empty($cfg['send_enabled'])) {
            $required[] = 'access_token';
        }
        foreach ($required as $k) {
            if (empty($cfg[$k]) || !is_string($cfg[$k])) {
                throw new RuntimeException("WhatsApp config is missing '$k'");
            }
        }
        return $cfg;
    }

    public static function sender(array $cfg): MessageSender
    {
        return !empty($cfg['send_enabled']) ? new CloudApiClient($cfg) : new DryRunSender();
    }
}

/** Indian numbers: 10 digits get 91 in front; a leading 0 is dropped. Returns digits only, or '' if not a number. */
function normalize_phone(string $s): string
{
    $d = (string) preg_replace('/\D+/', '', $s);
    if (strlen($d) === 11 && $d[0] === '0') {
        $d = substr($d, 1);
    }
    if (strlen($d) === 10) {
        $d = '91' . $d;
    }
    return strlen($d) >= 11 && strlen($d) <= 15 ? $d : '';
}
