<?php
declare(strict_types=1);

// Compares the bot's Net Available with the ERP's own ItemWiseStock.php calculation for every finished-goods model.
// The report side runs the report's query code (sections 0-3 of ItemWiseStock.php, SELECTs only) through the
// ERP's own database settings, in a READ ONLY session. Development use only.
// Run: C:\php83\php.exe tests\parity.php

require __DIR__ . '/lib.php';

const ERP_ROOT = 'C:/xampp/htdocs/ERP_Factory';
$botCfg = Db::loadConfig(DB_CONFIG_FILE);

// The report runs against the bot's database, using the ERP's own login for the same server (taken from an
// environment in the ERP's db_config.php with the same host). The ERP's files are only read, never changed.
$erpCfg = include ERP_ROOT . '/variables/db_config.php';
$erpEnv = null;
foreach ($erpCfg['environments'] ?? [] as $name => $env) {
    if (($env['host'] ?? '') === $botCfg['host']) {
        $erpEnv = $env;
        break;
    }
}
if ($erpEnv === null) {
    exit("Refusing: no ERP environment uses the bot's database server {$botCfg['host']}.\n");
}
define('DB_ENV', 'parity');
define('HOST_NAME', (string) $erpEnv['host']);
define('USER_NAME', (string) $erpEnv['user']);
define('PASSWORD', (string) $erpEnv['pass']);
define('DB_NAME', $botCfg['name']);
echo 'Database: ' . DB_NAME . ' on ' . HOST_NAME . "\n";

// ---- Report side: ItemWiseStock.php's own code, no date range ("As on today"). ----
$src = file_get_contents(ERP_ROOT . '/ItemWiseStock.php');
$start = strpos($src, '// ===================== 0) ALL ITEMS');
$end = strpos($src, '// ===================== 4) TOTALS');
if ($start === false || $end === false) {
    exit("ItemWiseStock.php has changed: section markers not found.\n");
}
$code = substr($src, $start, $end - $start);
if (preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|TRUNCATE|GRANT)\b/i', $code)) {
    exit("Refusing: the extracted report code contains a write statement.\n");
}
mysqli_report(MYSQLI_REPORT_OFF);   // the report code checks its own errors
$connect = mysqli_connect(HOST_NAME, USER_NAME, PASSWORD, DB_NAME);
if (!$connect) {
    exit("Cannot connect with the ERP settings.\n");
}
mysqli_set_charset($connect, 'utf8mb4');
mysqli_query($connect, 'SET SESSION TRANSACTION READ ONLY');
mysqli_query($connect, 'START TRANSACTION READ ONLY');
$fyStart = '2025-04-01';
$fyStartSql = $fyStart;
$useRange = false;
$fromSql = $openCutoffSql = '';
$toDate = date('Y-m-d');
$toSql = $toDate;
$t0 = microtime(true);
eval($code);   // defines $itemResult
mysqli_query($connect, 'ROLLBACK');
mysqli_close($connect);
printf("ItemWiseStock.php calculation: %d rows in %.1f s\n", count($itemResult), microtime(true) - $t0);

$report = [];
foreach ($itemResult as $row) {
    $report[Catalog::reportKey(trim($row['item']))][] = $row['tot_closing'] - $row['party_due'];
}

// ---- Bot side: the prototype's own classes, read-only account. ----
$t0 = microtime(true);
$db = Db::connect($botCfg);
$catalog = Catalog::load($db);
$keys = [];
foreach ($catalog->keys() as $k) {
    $keys[$k] = $catalog->item($k)['stockKey'];
}
$db2 = Db::connect($botCfg);
$net = (new StockReader($db, $db2))->netAvailable(array_values($keys));   // same two-connection path as the bot
$db2->close();
$db->close();
printf("Bot: %d models in %.1f s\n\n", count($keys), microtime(true) - $t0);

$diff = [];
$multi = 0;
$missing = 0;
$shownDiff = 0;
foreach ($keys as $k => $_) {
    if (!isset($report[$k])) {
        $missing++;
        continue;
    }
    if (count($report[$k]) > 1) {
        $multi++;
        continue;
    }
    if (abs($report[$k][0] - $net[$k]) > 0.001) {
        $diff[$k] = [$net[$k], $report[$k][0]];
    }
    if (Formatter::quantity($net[$k]) !== Formatter::quantity($report[$k][0])) {
        $shownDiff++;
    }
}
check('every bot model is in the report', $missing === 0, "$missing missing");
check('report has one row per model', $multi === 0, "$multi models with several rows");
check('Net Available identical for all ' . count($keys) . ' models', !$diff,
    count($diff) . " differ, e.g.\n       " . implode("\n       ", array_map(
        fn($k, $v) => "$k bot={$v[0]} report={$v[1]}", array_keys(array_slice($diff, 0, 10)), array_slice($diff, 0, 10))));
check('displayed quantity and status identical for all models', $shownDiff === 0, "$shownDiff differ");
check('report has no extra finished-goods models', count($report) === count($keys), count($report) . ' report keys vs ' . count($keys));
finish();
