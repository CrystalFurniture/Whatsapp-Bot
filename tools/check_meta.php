<?php
declare(strict_types=1);

// Read-only check of config/whatsapp.php against Meta. Sends no messages, changes nothing, prints no secrets.
//   C:\php83\php.exe tools\check_meta.php

require __DIR__ . '/../src/bootstrap.php';
if (function_exists('sapi_windows_cp_set')) {
    sapi_windows_cp_set(65001);
}

$cfgFile = WA_CONFIG_FILE;
$cfg = (require $cfgFile) + ['api_version' => 'v21.0', 'ca_file' => ''];
$ok = true;
$say = function (bool $pass, string $msg) use (&$ok): void {
    $ok = $ok && $pass;
    echo ($pass ? '  OK    ' : '  PROBLEM ') . $msg . "\n";
};

function graph_get(array $cfg, string $path, array $query): array
{
    $url = 'https://graph.facebook.com/' . $cfg['api_version'] . '/' . $path . '?' . http_build_query($query);
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20];
    if (!empty($cfg['ca_file'])) {
        $opts[CURLOPT_CAINFO] = $cfg['ca_file'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return [0, null, 'Connection failed: ' . $err];
    }
    $data = json_decode((string) $raw, true);
    $msg = isset($data['error']) ? (($data['error']['code'] ?? '') . ' ' . ($data['error']['message'] ?? '')) : '';
    return [$code, $data, trim($msg)];
}

echo "Settings file\n";
$token = (string) ($cfg['access_token'] ?? '');
$secret = (string) ($cfg['app_secret'] ?? '');
$phoneId = (string) ($cfg['phone_number_id'] ?? '');
$say($phoneId !== '' && $phoneId !== 'LOCAL_TEST' && ctype_digit($phoneId), 'phone_number_id filled in (digits, ' . strlen($phoneId) . ' long)');
$say(strlen($token) > 50 && str_starts_with($token, 'EA'), 'access_token filled in (' . strlen($token) . ' characters)');
$say((bool) preg_match('/^[0-9a-f]{32}$/', $secret), 'app_secret looks like a Meta App Secret (32 hex characters)');
$say(strlen((string) ($cfg['verify_token'] ?? '')) >= 16, 'verify_token set');
echo '  INFO  send_enabled = ' . (!empty($cfg['send_enabled']) ? 'true (LIVE)' : 'false (dry run)') . ", api_version = {$cfg['api_version']}\n";
if (!$ok) {
    exit("\nFix the settings above, save, and run this again.\n");
}

echo "\nMeta\n";
[$code, $num, $err] = graph_get($cfg, $phoneId, [
    'fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status',
    'access_token' => $token,
]);
$say($code === 200, $code === 200
    ? "token and Phone number ID work: {$num['display_phone_number']} \"{$num['verified_name']}\" (quality: " . ($num['quality_rating'] ?? '?') . ')'
    : "token / Phone number ID rejected: HTTP $code $err");

if ($code === 200) {
    [$code2, , $err2] = graph_get($cfg, $phoneId, [
        'fields' => 'display_phone_number',
        'access_token' => $token,
        'appsecret_proof' => hash_hmac('sha256', $token, $secret),
    ]);
    $say($code2 === 200, $code2 === 200 ? 'App Secret is correct (matches this token\'s app)' : "App Secret does not match: HTTP $code2 $err2");

    [$code3, $app, $err3] = graph_get($cfg, 'app', ['access_token' => $token]);
    if ($code3 === 200 && !empty($app['id'])) {
        echo "  INFO  Meta app: " . ($app['name'] ?? '?') . " (id {$app['id']})\n";
        if ($code2 === 200) {
            [$code4, $subs, $err4] = graph_get($cfg, $app['id'] . '/subscriptions', ['access_token' => $app['id'] . '|' . $secret]);
            if ($code4 === 200) {
                $wa = array_values(array_filter($subs['data'] ?? [], fn($s) => ($s['object'] ?? '') === 'whatsapp_business_account'));
                if (!$wa) {
                    echo "  INFO  No WhatsApp webhook is set on this app yet: nothing else is receiving its messages.\n";
                } else {
                    foreach ($wa as $s) {
                        $fields = implode(', ', array_map(fn($f) => is_array($f) ? ($f['name'] ?? '?') : $f, $s['fields'] ?? []));
                        echo "  INFO  Existing WhatsApp webhook: {$s['callback_url']} (" . (!empty($s['active']) ? 'active' : 'inactive') . "), fields: $fields\n";
                        echo "        Changing it would send this app's incoming WhatsApp messages to the bot instead.\n";
                    }
                }
            } else {
                echo "  INFO  Could not read the app's webhook settings: HTTP $code4 $err4\n";
            }
        }
    } else {
        echo "  INFO  Could not read the app id: HTTP $code3 $err3\n";
    }
}

echo $ok ? "\nAll good.\n" : "\nSee the problems above.\n";
