<?php
declare(strict_types=1);

/**
 * Read-only connection to the ERP database.
 * The account itself only has SELECT on stockreport, balanceorderreport and itemmaster;
 * every session is additionally put in READ ONLY mode with a statement time limit.
 */
final class Db
{
    public static function loadConfig(string $file): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('Database config not found: ' . $file . ' (copy config/db.sample.php)');
        }
        $cfg = require $file;
        foreach (['host', 'user', 'pass', 'name'] as $k) {
            if (!isset($cfg[$k]) || !is_string($cfg[$k])) {
                throw new RuntimeException("Database config is missing '$k'");
            }
        }
        return $cfg;
    }

    public static function connect(array $cfg): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $db->real_connect($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
        $db->set_charset('utf8mb4');
        $db->query('SET SESSION max_statement_time = 20');   // seconds (MariaDB)
        $db->query('SET SESSION TRANSACTION READ ONLY');
        return $db;
    }
}
