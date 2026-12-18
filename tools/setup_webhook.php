<?php
declare(strict_types=1);

// Points the Meta app's WhatsApp webhook at the bot and connects the configured number's WhatsApp Business
// Account to the app. Use again whenever the public address changes. Prints no secrets.
//   .\bot.bat tools\setup_webhook.php https://your-address.example/

require __DIR__ . '/../src/bootstrap.php';

$callback = $argv[1] ?? '';
if (!preg_match('#^https://[^\s]+$#', $callback)) {
    exit("Usage: php tools\\setup_webhook.php https://public-address/\n");
}
$cfg = (require WA_CONFIG_FILE) + ['api_version' => 'v21.0'];
$base = 'https://graph.facebook.com/' . $cfg['api_version'] . '/';

function graph(string $method, string $url, array $params): array
{
    $ch = curl_init($method === 'GET' ? $url . '?' . http_build_query($params) : $url);
    global $cfg;
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10]
        + CloudApiClient::tlsOptions((string) ($cfg['ca_file'] ?? ''));
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($params);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string) $raw, true) ?: [];
    $err = isset($data['error']) ? trim(($data['error']['code'] ?? '') . ' ' . ($data['error']['message'] ?? '')) : ($raw === false ? 'connection failed' : '');
    return [$code, $data, $err];
}

$userToken = $cfg['access_token'];
[$c, $app, $e] = graph('GET', $base . 'app', ['access_token' => $userToken]);
if ($c !== 200 || empty($app['id'])) {
    exit("Cannot read the app from the access token: HTTP $c $e\n");
}
$appId = $app['id'];
$appToken = $appId . '|' . $cfg['app_secret'];
echo "App: {$app['name']} ($appId)\n";

// 1. App webhook (Meta calls the callback with the verify token before accepting it).
[$c, $res, $e] = graph('POST', $base . $appId . '/subscriptions', [
    'object' => 'whatsapp_business_account',
    'callback_url' => $callback,
    'verify_token' => $cfg['verify_token'],
    'fields' => 'messages',
    'include_values' => 'true',
    'access_token' => $appToken,
]);
echo ($c === 200 && !empty($res['success']) ? '  OK    ' : '  FAILED ') . "webhook set to $callback (field: messages)" . ($e ? " - HTTP $c $e" : '') . "\n";
if ($c !== 200) {
    exit(1);
}

// 2. Which WhatsApp Business Account owns the configured phone number?
[$c, $dbg, $e] = graph('GET', $base . 'debug_token', ['input_token' => $userToken, 'access_token' => $appToken]);
$wabaIds = [];
foreach ($dbg['data']['granular_scopes'] ?? [] as $s) {
    if (in_array($s['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
        $wabaIds = array_merge($wabaIds, $s['target_ids'] ?? []);
    }
}
$owner = null;
foreach (array_unique($wabaIds) as $w) {
    [$c, $nums] = graph('GET', $base . $w . '/phone_numbers', ['fields' => 'id,display_phone_number', 'access_token' => $userToken]);
    foreach ($nums['data'] ?? [] as $n) {
        if ((string) $n['id'] === (string) $cfg['phone_number_id']) {
            $owner = $w;
            echo "  OK    number {$n['display_phone_number']} belongs to WhatsApp Business Account $w\n";
        }
    }
}
if ($owner === null) {
    exit("  FAILED could not find the WhatsApp Business Account of the configured number (token scopes: " . count($wabaIds) . " accounts)\n");
}

// 3. Connect that account to the app, if not already connected.
[$c, $subs, $e] = graph('GET', $base . $owner . '/subscribed_apps', ['access_token' => $userToken]);
$connected = false;
foreach ($subs['data'] ?? [] as $s) {
    $id = $s['whatsapp_business_api_data']['id'] ?? ($s['id'] ?? '');
    $connected = $connected || (string) $id === (string) $appId;
}
if ($connected) {
    echo "  OK    account already connected to the app\n";
} else {
    [$c, $res, $e] = graph('POST', $base . $owner . '/subscribed_apps', ['access_token' => $userToken]);
    echo ($c === 200 && !empty($res['success']) ? '  OK    ' : '  FAILED ') . 'account connected to the app' . ($e ? " - HTTP $c $e" : '') . "\n";
}

// 4. Confirm.
[$c, $list] = graph('GET', $base . $appId . '/subscriptions', ['access_token' => $appToken]);
foreach ($list['data'] ?? [] as $s) {
    if (($s['object'] ?? '') === 'whatsapp_business_account') {
        $fields = implode(', ', array_map(fn($f) => is_array($f) ? ($f['name'] ?? '?') : $f, $s['fields'] ?? []));
        echo "  NOW   {$s['callback_url']} (" . (!empty($s['active']) ? 'active' : 'inactive') . "), fields: $fields\n";
    }
}
