<?php
declare(strict_types=1);

// Answers stored WhatsApp messages and sends the replies. Keep it running (start_worker.bat).
//   php -d extension=pdo_sqlite bin\worker.php          run until closed
//   php -d extension=pdo_sqlite bin\worker.php --once   handle what is waiting, then stop

require __DIR__ . '/../src/bootstrap.php';
if (function_exists('sapi_windows_cp_set')) {
    sapi_windows_cp_set(65001);
}

$once = in_array('--once', $argv, true);

$lockFile = APP_ROOT . '/data/worker.lock';
@mkdir(dirname($lockFile), 0700, true);
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Another worker is already running.\n");
}

$cfg = WhatsAppConfig::load(WA_CONFIG_FILE);
$processor = new BotProcessor(
    new BotStore(BOT_STORE_FILE),
    WhatsAppConfig::sender($cfg),
    new LiveStockAnswerer(DB_CONFIG_FILE),
    new MessageInterpreter(),
    new Replies($cfg['texts']),
    $cfg,
    function (string $line): void {
        echo date('H:i:s'), ' ', $line, "\n";
        fflush(STDOUT);                     // write each line now, also when the output goes to a log file
    },
);

printf("%s Worker started. Sending: %s. Bot: %s.\n", date('H:i:s'),
    $cfg['send_enabled'] ? 'LIVE to WhatsApp' : 'DRY RUN (nothing sent)', $cfg['bot_enabled'] ? 'on' : 'OFF');

// When a settings file is saved (new token, number, database...), stop so the service starts a fresh worker
// with the new settings (services\run_worker.bat restarts it within seconds).
$watched = [WA_CONFIG_FILE, DB_CONFIG_FILE];
$stamp = fn() => implode('|', array_map(fn($f) => (string) @filemtime($f) . ':' . (string) @filesize($f), $watched));
$startStamp = $stamp();
$lastCheck = time();

do {
    $did = $processor->processInbound(time()) + $processor->sendDue(time());
    if (!$did && !$once) {
        usleep(500000);
    }
    if (!$once && time() - $lastCheck >= 5) {
        $lastCheck = time();
        clearstatcache();
        if ($stamp() !== $startStamp) {
            printf("%s Settings changed: restarting to load them.\n", date('H:i:s'));
            exit(0);
        }
    }
} while (!$once || $did);
