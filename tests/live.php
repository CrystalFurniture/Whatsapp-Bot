<?php
declare(strict_types=1);

// Checks against the development database, as the read-only account in config/db.php.
// Run: C:\php83\php.exe tests\live.php

require __DIR__ . '/lib.php';

$cfg = Db::loadConfig(DB_CONFIG_FILE);
$db = Db::connect($cfg);
echo "Database: {$cfg['name']} as {$cfg['user']}\n\nAccess\n";

$grants = array_column($db->query('SHOW GRANTS FOR CURRENT_USER()')->fetch_all(), 0);
$selects = array_values(array_filter($grants, fn($g) => !str_starts_with($g, 'GRANT USAGE')));
$expected = ['balanceorderreport', 'itemmaster', 'stockreport'];
// Every grant must be SELECT on one of the three objects (the login may hold them in more than one database,
// e.g. tally_io and the tally_io_demo_test copy); the bot's own database must have all three.
$onlyThese = true;
$inBotDb = [];
foreach ($selects as $g) {
    if (!preg_match('/^GRANT SELECT ON `([^`]+)`\.`([^`]+)` TO /', $g, $m) || !in_array($m[2], $expected, true)) {
        $onlyThese = false;
    } elseif ($m[1] === $cfg['name']) {
        $inBotDb[] = $m[2];
    }
}
sort($inBotDb);
check('only SELECT on stockreport, balanceorderreport, itemmaster', $onlyThese && $inBotDb === $expected, implode("\n       ", $grants));

foreach ($expected as $obj) {
    $ok = true;
    try {
        $db->query("SELECT 1 FROM `$obj` LIMIT 1");
    } catch (mysqli_sql_exception $e) {
        $ok = false;
    }
    check("can read $obj", $ok);
}

$denied = function (string $sql) use ($db): bool {
    try {
        $db->query($sql);
        return false;
    } catch (mysqli_sql_exception $e) {
        return true;
    }
};
check('cannot read other ERP tables (tbl_finishedgoods)', $denied('SELECT 1 FROM tbl_finishedgoods LIMIT 1'));
check('cannot write (UPDATE ... WHERE 1=0 is refused)', $denied("UPDATE itemmaster SET ItemName = ItemName WHERE 1 = 0"));
check('session is read-only', (int) $db->query('SELECT @@session.tx_read_only')->fetch_row()[0] === 1);

echo "\nData\n";
$catalog = Catalog::load($db);
check('finished-goods catalogue loaded (' . $catalog->count() . ' models)', $catalog->count() > 7000);
$r = $catalog->resolve('CS-156');
check('"CS-156" lists 6 variants', $r['type'] === 'items' && count($r['keys']) === 6, var_export($r, true));
$r = $catalog->resolve('060-3001-128mm Handle Black');
check('raw material is not a finished-goods model (not found)', $r['type'] === 'notfound');

echo "\nSpeed\n";
$ten = 'CS-156 (ST-152), CS-156 (156.4P), CS-156 (DT-149), MD-211, SWDN-07, CSI-170, MT-08, Camry-C, HFTV04, CS-172 (172.2P)';
$t0 = microtime(true);
$reply = stock_enquiry_answer($ten);
$secs = microtime(true) - $t0;
// Each stock view takes ~1 s on tally_io; the two are read at once (StockReader with two connections).
check(sprintf('10-model enquiry answered in %.2f s (target under 3.5 s)', $secs), $secs < 3.5 && $reply !== Formatter::UNAVAILABLE, $reply);
echo "\n" . $reply . "\n";

$db->close();
finish();
