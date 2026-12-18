<?php
declare(strict_types=1);

/**
 * Meta WhatsApp webhook. The only file meant to be reachable from the internet (start_webhook.bat).
 *  GET  : Meta's one-time verification (hub.verify_token must match config/whatsapp.php).
 *  POST : signature checked against the App Secret, then messages are stored once each and 200 is returned
 *         at once. Replies are made by bin/worker.php, not here.
 */
require __DIR__ . '/../../src/bootstrap.php';

const MAX_BODY = 1048576;   // 1 MB

function respond(int $code, string $text = ''): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($text);
}

try {
    $cfg = WhatsAppConfig::load(WA_CONFIG_FILE);
} catch (Throwable $e) {
    log_enquiry_error($e, 'webhook: config');
    respond(500);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    // PHP turns "hub.mode" into "hub_mode".
    $mode = (string) ($_GET['hub_mode'] ?? '');
    $token = (string) ($_GET['hub_verify_token'] ?? '');
    $challenge = (string) ($_GET['hub_challenge'] ?? '');
    if ($mode === 'subscribe' && hash_equals($cfg['verify_token'], $token) && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $challenge)) {
        respond(200, $challenge);
    }
    respond(403);
}

if ($method !== 'POST') {
    respond(405);
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) {
    respond(413);
}
if (!Signature::isValid($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, $cfg['app_secret'])) {
    log_enquiry_error(new RuntimeException('Webhook signature invalid from ' . ($_SERVER['REMOTE_ADDR'] ?? '?')), 'webhook');
    respond(401);
}
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    respond(400);
}

try {
    BotProcessor::acceptWebhook(new BotStore(BOT_STORE_FILE), $payload, $cfg['phone_number_id'], time());
} catch (Throwable $e) {
    log_enquiry_error($e, 'webhook: store');
    respond(500);   // Meta retries later; nothing is lost
}
respond(200, 'OK');
