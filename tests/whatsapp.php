<?php
declare(strict_types=1);

// Offline tests for the WhatsApp side. No database, no Meta, nothing sent.
// Run: .\bot.bat tests\whatsapp.php

require __DIR__ . '/lib.php';

// ---------- test doubles ----------
final class RecordingSender implements MessageSender
{
    public array $sent = [];
    /** @var array<int, array> queued results; default is success */
    public array $results = [];
    public function sendText(string $to, string $body, ?string $replyToWamid = null, array $buttons = [], string $footer = ''): array
    {
        $this->sent[] = ['to' => $to, 'body' => $body, 'context' => $replyToWamid, 'buttons' => array_column($buttons, 'id'), 'footer' => $footer];
        return array_shift($this->results) ?? ['ok' => true, 'wamid' => 'wamid.OUT' . count($this->sent), 'retryable' => false, 'error' => ''];
    }
}

final class FakeAnswerer implements StockAnswerer
{
    public int $stockCalls = 0;
    public bool $fail = false;
    public function __construct(private Catalog $cat, private array $net) {}
    public function catalog(): Catalog { return $this->cat; }
    public function answerModels(array $models): string
    {
        $this->stockCalls++;
        if ($this->fail) {
            throw new RuntimeException('simulated database failure');
        }
        $src = new class($this->net) implements StockSource {
            public function __construct(private array $net) {}
            public function netAvailable(array $keys): array
            {
                $o = [];
                foreach ($keys as $k) {
                    $o[Catalog::reportKey($k)] = $this->net[Catalog::reportKey($k)] ?? 0.0;
                }
                return $o;
            }
        };
        return (new StockEnquiry($this->cat, $src))->answerModels($models, new DateTimeImmutable('2026-12-10 14:32'));
    }
}

$catalog = Catalog::fromRows([
    ['ItemName' => 'CS-156 (156.4P)'],
    ['ItemName' => 'CS-156 (ST-152)'],
    ['ItemName' => 'MD-211 (211.6 HDS)'],
    ['ItemName' => 'Allen Bed Drawer - Set Of 2'],
]);
$net = ['cs-156(st-152)' => 61.0, 'cs-156(156.4p)' => 5.0];
$PHONE_ID = 'PHONE_ID_1';
$cfg = ['phone_number_id' => $PHONE_ID, 'bot_enabled' => true, 'rate_per_minute' => 10, 'rate_per_day' => 300];

function payload(string $phoneId, string $from, string $wamid, string $text, ?int $ts = null, string $type = 'text'): array
{
    $msg = ['from' => $from, 'id' => $wamid, 'timestamp' => (string) ($ts ?? time()), 'type' => $type];
    if ($type === 'text') {
        $msg['text'] = ['body' => $text];
    } elseif ($type === 'interactive') {
        $msg['interactive'] = ['type' => 'button_reply', 'button_reply' => ['id' => $text, 'title' => 'Some title']];
    }
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneId],
        'contacts' => [['profile' => ['name' => 'Test'], 'wa_id' => $from]], 'messages' => [$msg]]]]]]];
}

function statusPayload(string $phoneId, string $wamid, string $status): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneId],
        'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) time(), 'recipient_id' => '919000000001']
            + ($status === 'failed' ? ['errors' => [['code' => 131047, 'title' => 'Re-engagement message']]] : [])]]]]]]];
}

function freshSetup(Catalog $catalog, array $net, array $cfg): array
{
    $file = tempnam(sys_get_temp_dir(), 'bot') . '.sqlite';
    $store = new BotStore($file);
    $sender = new RecordingSender();
    $answerer = new FakeAnswerer($catalog, $net);
    $proc = new BotProcessor($store, $sender, $answerer, new MessageInterpreter(), new Replies(), $cfg);
    return [$store, $sender, $answerer, $proc];
}

// ---------- signature ----------
echo "Webhook signature\n";
$body = '{"object":"whatsapp_business_account"}';
$sig = Signature::sign($body, 'secret1');
check('valid signature accepted', Signature::isValid($body, $sig, 'secret1'));
check('changed body rejected', !Signature::isValid($body . ' ', $sig, 'secret1'));
check('wrong App Secret rejected', !Signature::isValid($body, $sig, 'secret2'));
check('missing header rejected', !Signature::isValid($body, null, 'secret1'));
check('empty App Secret never accepts', !Signature::isValid($body, Signature::sign($body, ''), ''));

// ---------- parser ----------
echo "\nWebhook parsing\n";
$p = WebhookParser::parse(payload($PHONE_ID, '919000000001', 'wamid.A', 'hi'), $PHONE_ID);
check('text message read', count($p['messages']) === 1 && $p['messages'][0]['body'] === 'hi' && $p['messages'][0]['phone'] === '919000000001');
check('other phone number on the same Meta app ignored', WebhookParser::parse(payload('OTHER_NUMBER', '919000000001', 'wamid.B', 'hi'), $PHONE_ID)['messages'] === []);
check('non-WhatsApp payload ignored', WebhookParser::parse(['object' => 'page'], $PHONE_ID)['messages'] === []);
$p = WebhookParser::parse(payload($PHONE_ID, '919000000001', 'wamid.C', '', null, 'image'), $PHONE_ID);
check('image message read as type image', $p['messages'][0]['type'] === 'image');
$p = WebhookParser::parse(payload($PHONE_ID, '919000000001', 'wamid.BT', 'menu_check', null, 'interactive'), $PHONE_ID);
check('button tap read as type button with its id', $p['messages'][0]['type'] === 'button' && $p['messages'][0]['body'] === 'menu_check');
$p = WebhookParser::parse(statusPayload($PHONE_ID, 'wamid.OUT1', 'failed'), $PHONE_ID);
check('delivery status read, with error', $p['statuses'][0]['status'] === 'failed' && str_contains($p['statuses'][0]['error'], '131047'));

// ---------- interpreter ----------
echo "\nUnderstanding messages\n";
$mi = new MessageInterpreter();
$provider = fn() => $catalog;
$cases = [
    ['hi', 'greeting', []],
    ['Good morning sir', 'greeting', []],
    ['नमस्ते', 'greeting', []],
    ['namaskar ji', 'greeting', []],
    ['help', 'help', []],
    ['stock?', 'help', []],
    ['ok', 'ignore', []],
    ['Thank you', 'ignore', []],
    ['👍', 'ignore', []],
    ['CS-156 (ST-152)', 'models', ['CS-156 (ST-152)']],
    ['CS-156 (ST-152) hai kya?', 'models', ['CS-156 (ST-152)']],
    ['namaste sir, CS-156 (ST-152) ka stock batao', 'models', ['CS-156 (ST-152)']],
    ['MD-211 aur CS-156 ka stock', 'models', ['MD-211', 'CS-156']],
    ['CS-156 kiti aahe', 'models', ['CS-156']],
    ['स्टॉक CS-156 है क्या', 'models', ['CS-156']],
    ['CS-156 MD-211', 'models', ['CS-156', 'MD-211']],
    ['Allen Bed Drawer - Set Of 2 hai kya', 'models', ['Allen Bed Drawer - Set Of 2']],
    ['Is XYZ-99 available?', 'models', ['XYZ-99']],
    ['CS-156, MD-211', 'models', ['CS-156', 'MD-211']],
];
foreach ($cases as [$text, $kind, $models]) {
    $r = $mi->interpret($text, $provider);
    check(sprintf('%-45s -> %s %s', '"' . $text . '"', $kind, $models ? json_encode($models, JSON_UNESCAPED_UNICODE) : ''),
        $r['kind'] === $kind && $r['models'] === $models, json_encode($r, JSON_UNESCAPED_UNICODE));
}
$calls = 0;
$mi->interpret('hello', function () use (&$calls, $catalog) { $calls++; return $catalog; });
check('greeting does not need the database', $calls === 0);

// ---------- processing ----------
echo "\nProcessing\n";
$now = time();
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, $cfg);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000009', 'wamid.U1', 'CS-156 (ST-152)'), $PHONE_ID, $now);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000009', 'wamid.U2', 'CS-156 (ST-152)'), $PHONE_ID, $now);
$proc->processInbound($now);
$proc->sendDue($now);
check('unregistered number: one "not registered" reply', count($sender->sent) === 1 && str_contains($sender->sent[0]['body'], 'not registered'));
check('unregistered number: stock never looked up', $ans->stockCalls === 0);
check('unregistered number: no second reply within a day', $store->getInbound('wamid.U2')['status'] === 'unauthorized' && count($sender->sent) === 1);

$store->saveSender('919000000001', 'Test Dealer', 'dealer', true, null, $now);
$sender->sent = [];
[$new, $dup] = BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.R1', 'CS-156 (ST-152) hai kya?'), $PHONE_ID, $now);
[$new2, $dup2] = BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.R1', 'CS-156 (ST-152) hai kya?'), $PHONE_ID, $now);
check('repeated delivery of the same message stored once', $new === 1 && $new2 === 0 && $dup2 === 1);
$proc->processInbound($now);
$proc->sendDue($now);
check('registered number gets the stock reply', count($sender->sent) === 1 && str_contains($sender->sent[0]['body'], '✅ CS-156 (ST-152) — *61*'), json_encode($sender->sent, JSON_UNESCAPED_UNICODE));
check('reply is linked to the question', $sender->sent[0]['context'] === 'wamid.R1');

$sender->sent = [];
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.G1', 'Hello'), $PHONE_ID, $now);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.I1', '', null, 'image'), $PHONE_ID, $now);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.K1', 'thanks'), $PHONE_ID, $now);
$proc->processInbound($now);
$proc->sendDue($now);
check('greeting reply is the welcome menu', str_contains($sender->sent[0]['body'] ?? '', 'Welcome to Crystal Furnitech')
    && $sender->sent[0]['buttons'] === ['menu_check', 'menu_multi', 'menu_support'] && $sender->sent[0]['context'] === null);
check('image gets "send as text"', str_contains($sender->sent[1]['body'] ?? '', 'as a text message'));
check('"thanks" gets no reply', count($sender->sent) === 2 && $store->getInbound('wamid.K1')['status'] === 'ignored');

$sender->sent = [];
$ans->fail = true;
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.F1', 'CS-156 (ST-152)'), $PHONE_ID, $now);
$proc->processInbound($now);
$proc->sendDue($now);
check('database failure: "temporarily unavailable", never 0', ($sender->sent[0]['body'] ?? '') === Formatter::UNAVAILABLE);
$ans->fail = false;

$sender->sent = [];
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.E1', 'CS-156', $now - 2 * 86400), $PHONE_ID, $now);
$proc->processInbound($now);
check('message older than 24 h: no reply', $sender->sent === [] && $store->getInbound('wamid.E1')['status'] === 'expired');

// rate limit
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, $cfg);
$store->saveSender('919000000001', 'Test Dealer', 'dealer', true, null, $now);
for ($i = 1; $i <= 12; $i++) {
    BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', "wamid.L$i", 'hi'), $PHONE_ID, $now);
}
$proc->processInbound($now);
$proc->sendDue($now);
$limited = array_filter($sender->sent, fn($s) => str_contains($s['body'], 'too quickly'));
check('more than 10 a minute: one "too quickly" reply, then silence', count($limited) === 1 && count($sender->sent) === 1,
    count($sender->sent) . ' replies');

// bot switched off
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, ['bot_enabled' => false] + $cfg);
$store->saveSender('919000000001', 'Test Dealer', 'dealer', true, null, $now);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.D1', 'CS-156'), $PHONE_ID, $now);
$proc->processInbound($now);
$proc->sendDue($now);
check('bot switched off: stored, not answered', $sender->sent === [] && $store->getInbound('wamid.D1')['status'] === 'disabled');

// disabled number
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, $cfg);
$store->saveSender('919000000001', 'Test Dealer', 'dealer', true, null, $now);
$store->setSenderActive('919000000001', false, $now);
BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.X1', 'CS-156'), $PHONE_ID, $now);
$proc->processInbound($now);
$proc->sendDue($now);
check('disabled number treated as not registered', str_contains($sender->sent[0]['body'] ?? '', 'not registered') && $ans->stockCalls === 0);

// ---------- sending, retries, statuses ----------
echo "\nSending\n";
if (extension_loaded('curl')) {
    $tls = CloudApiClient::tlsOptions('');
    check('HTTPS to Meta uses Windows\' certificate store when no ca_file is set (fresh PHP has no CA bundle)',
        defined('CURLSSLOPT_NATIVE_CA') && ($tls[CURLOPT_SSL_OPTIONS] ?? 0) === CURLSSLOPT_NATIVE_CA && !isset($tls[CURLOPT_CAINFO]));
    check('a ca_file that is set is used too', (CloudApiClient::tlsOptions('C:\\ca.pem')[CURLOPT_CAINFO] ?? '') === 'C:\\ca.pem');
}
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, $cfg);
$id = $store->queueOutbound('wamid.Q', '919000000001', 'stock', 'hello', $now);
$sender->results = [['ok' => false, 'wamid' => '', 'retryable' => true, 'error' => '429 rate limited']];
$proc->sendDue($now);
$row = $store->recentOutbound(1)[0];
check('temporary error: retried later', $row['status'] === 'retry' && (int) $row['next_attempt_at'] === $now + 10);
$proc->sendDue($now + 5);
check('not resent before the delay', count($sender->sent) === 1);
$proc->sendDue($now + 10);
$row = $store->recentOutbound(1)[0];
check('resent after the delay and marked sent', $row['status'] === 'sent' && count($sender->sent) === 2 && (int) $row['attempts'] === 2);

$store->queueOutbound('wamid.Q2', '919000000002', 'stock', 'hello', $now);
$sender->results = [['ok' => false, 'wamid' => '', 'retryable' => false, 'error' => '131026 not a WhatsApp number']];
$proc->sendDue($now + 10);
check('permanent error: failed, not retried', $store->recentOutbound(1)[0]['status'] === 'failed');

$store->queueOutbound('wamid.Q3', '919000000003', 'stock', 'hello', $now);
for ($i = 0; $i < 5; $i++) {
    $sender->results[] = ['ok' => false, 'wamid' => '', 'retryable' => true, 'error' => '500'];
}
foreach ([0, 10, 40, 160, 760] as $t) {
    $proc->sendDue($now + 10 + $t);
}
$row = $store->recentOutbound(1)[0];
check('gives up after 5 attempts', $row['status'] === 'failed' && (int) $row['attempts'] === 5, json_encode($row));

$out = $store->recentOutbound(3);
$sentRow = array_values(array_filter($out, fn($r) => $r['status'] === 'sent'))[0] ?? $store->recentOutbound(5)[2];
$w = $sentRow['wamid'];
BotProcessor::acceptWebhook($store, statusPayload($PHONE_ID, $w, 'delivered'), $PHONE_ID, $now);
check('delivery status: delivered', $store->recentOutbound(5)[2]['status'] === 'delivered');
BotProcessor::acceptWebhook($store, statusPayload($PHONE_ID, $w, 'read'), $PHONE_ID, $now);
BotProcessor::acceptWebhook($store, statusPayload($PHONE_ID, $w, 'delivered'), $PHONE_ID, $now);
check('delivery status: read is not moved back to delivered', $store->recentOutbound(5)[2]['status'] === 'read');

check('long reply split under 4,096 characters', (function () {
    $parts = Replies::split(implode("\n", array_fill(0, 300, str_repeat('x', 40))));
    return count($parts) === 4 && max(array_map('mb_strlen', $parts)) <= 4000;
})());

// ---------- welcome menu buttons ----------
echo "\nMenu buttons\n";
[$store, $sender, $ans, $proc] = freshSetup($catalog, $net, $cfg);
$store->saveSender('919000000001', 'Test Dealer', 'dealer', true, null, $now);
foreach (['menu_check', 'menu_multi', 'menu_support', 'something_old'] as $i => $id) {
    BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', "wamid.BT$i", $id, null, 'interactive'), $PHONE_ID, $now);
}
$proc->processInbound($now);
$proc->sendDue($now);
check('"Check Stock" asks for a model number', str_contains($sender->sent[0]['body'] ?? '', 'type the model number') && $sender->sent[0]['buttons'] === []);
check('"Multiple Models" asks for comma-separated models', str_contains($sender->sent[1]['body'] ?? '', 'separated by commas'));
check('"Contact Support" gives the support text', ($sender->sent[2]['body'] ?? '') === (new Replies())->get('support'));
check('unknown button shows the menu again', count($sender->sent[3]['buttons'] ?? []) === 3);
check('button taps never look up stock', $ans->stockCalls === 0);
check('button titles fit WhatsApp (20 characters, 3 buttons)', count(Replies::MENU_BUTTONS) <= 3
    && max(array_map(fn($b) => strlen(mb_convert_encoding($b['title'], 'UTF-16LE')) / 2, Replies::MENU_BUTTONS)) <= 20);
check('menu retried with its buttons', (function () use ($PHONE_ID, $now) {
    [$store, $sender, , $proc] = freshSetup(new Catalog([]), [], ['phone_number_id' => $PHONE_ID, 'bot_enabled' => true]);
    $store->saveSender('919000000001', 'T', 'dealer', true, null, $now);
    BotProcessor::acceptWebhook($store, payload($PHONE_ID, '919000000001', 'wamid.MR', 'hi'), $PHONE_ID, $now);
    $proc->processInbound($now);
    $sender->results[] = ['ok' => false, 'wamid' => '', 'retryable' => true, 'error' => '500'];
    $proc->sendDue($now);
    $proc->sendDue($now + 10);
    return count($sender->sent) === 2 && count($sender->sent[1]['buttons']) === 3;
})());
check('older bot file gains the buttons column', (function () {
    $file = tempnam(sys_get_temp_dir(), 'old') . '.sqlite';
    (new PDO('sqlite:' . $file))->exec('CREATE TABLE outbound (id INTEGER PRIMARY KEY AUTOINCREMENT, inbound_wamid TEXT, phone TEXT NOT NULL,
        kind TEXT, body TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0,
        next_attempt_at INTEGER NOT NULL, wamid TEXT, error TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
    $store = new BotStore($file);
    $store->queueOutbound(null, '919000000001', 'greeting', 'x', 1, Replies::MENU_BUTTONS);
    return count(json_decode($store->recentOutbound(1)[0]['buttons'], true)) === 3;
})());

// ---------- CSV import of registered numbers ----------
echo "\nCSV import\n";
$imp = SenderImport::parse("\xEF\xBB\xBFName,Mobile No,Type,City\nSharma Furniture,98765 43210,Dealer,Nagpur\nRahul (Sales),+91-9123456789,staff,\n"
    . "Bad Excel,9.87654E+09,dealer,\nTwo Nums,\"9876500001, 9876500002\",dealer,\nNo Type,9876500003,,\nDup,09876543210,dealer,\nShort,12345,dealer,\n");
check('CSV: headings found in any order, numbers normalised', array_column($imp['rows'], 'phone') === ['919876543210', '919123456789']
    && $imp['rows'][0]['kind'] === 'dealer' && $imp['rows'][0]['note'] === 'Nagpur' && $imp['rows'][1]['kind'] === 'employee');
check('CSV: Excel-shortened, double, typeless, duplicate and invalid numbers skipped with a reason',
    array_column($imp['problems'], 'line') === [4, 5, 6, 7, 8] && str_contains($imp['problems'][0]['reason'], 'Text'));
$imp = SenderImport::parse("9876500010;Patil Traders\n9876500011;Joshi & Sons\n", 'dealer');
check('CSV: no heading row, semicolons, type for the whole file', count($imp['rows']) === 2 && !$imp['problems'] && $imp['rows'][1]['name'] === 'Joshi & Sons');
check('CSV: heading without a mobile column refused', SenderImport::parse("Name,City\nA,B\n")['rows'] === []);

finish();
