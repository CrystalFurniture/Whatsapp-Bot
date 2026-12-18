<?php
declare(strict_types=1);

// Sends a WhatsApp-style webhook to the local webhook, signed like Meta signs it. For testing without Meta.
//   php tools\simulate.php <mobile> "<message>" [--port=8096] [--bad-signature] [--twice]
//   php tools\simulate.php --verify            (tests the GET verification handshake)

require __DIR__ . '/../src/bootstrap.php';

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$flags = array_filter(array_slice($argv, 1), fn($a) => str_starts_with($a, '--'));
$port = 8096;
foreach ($flags as $f) {
    if (str_starts_with($f, '--port=')) {
        $port = (int) substr($f, 7);
    }
}
$url = "http://127.0.0.1:$port/";
$cfg = WhatsAppConfig::load(WA_CONFIG_FILE);

function http(string $method, string $url, ?string $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $out = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, (string) $out];
}

if (in_array('--verify', $flags, true)) {
    $q = http_build_query(['hub.mode' => 'subscribe', 'hub.verify_token' => $cfg['verify_token'], 'hub.challenge' => '1158201444']);
    [$code, $out] = http('GET', $url . '?' . $q);
    echo "Correct token: HTTP $code, body '$out'\n";
    $q = http_build_query(['hub.mode' => 'subscribe', 'hub.verify_token' => 'wrong', 'hub.challenge' => '1158201444']);
    [$code, $out] = http('GET', $url . '?' . $q);
    echo "Wrong token:   HTTP $code\n";
    exit;
}

if (count($args) < 2) {
    exit("Usage: php tools\\simulate.php <mobile> \"<message>\" [--bad-signature] [--twice]\n");
}
$phone = normalize_phone($args[0]);
$wamid = 'wamid.SIM' . strtoupper(bin2hex(random_bytes(8)));
$payload = [
    'object' => 'whatsapp_business_account',
    'entry' => [[
        'id' => 'SIMULATED_WABA',
        'changes' => [[
            'field' => 'messages',
            'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '910000000000', 'phone_number_id' => $cfg['phone_number_id']],
                'contacts' => [['profile' => ['name' => 'Simulated user'], 'wa_id' => $phone]],
                'messages' => [['from' => $phone, 'id' => $wamid, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $args[1]]]],
            ],
        ]],
    ]],
];
$body = json_encode($payload, JSON_UNESCAPED_UNICODE);
$sig = in_array('--bad-signature', $flags, true) ? 'sha256=' . str_repeat('0', 64) : Signature::sign($body, $cfg['app_secret']);
$times = in_array('--twice', $flags, true) ? 2 : 1;
for ($i = 1; $i <= $times; $i++) {
    [$code, $out] = http('POST', $url, $body, ['Content-Type: application/json', 'X-Hub-Signature-256: ' . $sig]);
    echo "POST #$i $wamid -> HTTP $code $out\n";
}
