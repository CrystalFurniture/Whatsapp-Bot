<?php
declare(strict_types=1);

// PHP half of services\check_pc.ps1: PHP extensions and the stock database login. Prints "OK|..." or "ERR|..."
// lines, one per check. Changes nothing.
//   C:\php83\php.exe -d extension=pdo_sqlite tools\check_pc.php

$missing = array_filter(['mysqli', 'curl', 'openssl', 'mbstring', 'pdo_sqlite'], fn($e) => !extension_loaded($e));
echo 'php|', PHP_VERSION, "\n";
echo 'ext|', implode(',', $missing), "\n";
if ($missing) {
    exit;
}

require __DIR__ . '/../src/bootstrap.php';
try {
    $c = Db::connect(Db::loadConfig(DB_CONFIG_FILE));
    echo 'db|OK|', $c->query('SELECT COUNT(*) FROM itemmaster')->fetch_row()[0], "\n";
} catch (Throwable $e) {
    echo 'db|ERR|', preg_replace('/\s+/', ' ', $e->getMessage()), "\n";
}
