<?php
declare(strict_types=1);

/**
 * Net Available from the ERP's own views, exactly as ItemWiseStock.php shows it:
 *   (MahalgaonClosing + FactoryClosing from stockreport) - (PartyDue from balanceorderreport)
 * Nothing is recalculated here; the views hold the ERP logic.
 */
interface StockSource
{
    /**
     * @param string[] $stockKeys item names without spaces (itemmaster.NewItem form)
     * @return array<string, float> Net Available by report key (Catalog::reportKey)
     */
    public function netAvailable(array $stockKeys): array;
}

final class StockReader implements StockSource
{
    private const SQL_CLOSING = 'SELECT fg_productName AS k, IFNULL(MahalgaonClosing, 0) + IFNULL(FactoryClosing, 0) AS v
               FROM stockreport WHERE fg_productName IN (%s)';
    private const SQL_DUE = 'SELECT product_name AS k, IFNULL(PartyDue, 0) AS v
               FROM balanceorderreport WHERE product_name IN (%s)';
    private const PARALLEL_TIMEOUT = 30;   // seconds; each session also has max_statement_time (Db::connect)

    /**
     * With a second connection the two views are read at the same time: each view rebuilds its whole result
     * on every query (about 1 s each on tally_io), so this roughly halves the wait.
     */
    public function __construct(private mysqli $db, private ?mysqli $db2 = null)
    {
    }

    public function netAvailable(array $stockKeys): array
    {
        $stockKeys = array_values(array_unique($stockKeys));
        if (!$stockKeys) {
            return [];
        }
        $list = implode(',', array_map(fn(string $k) => "'" . $this->db->real_escape_string($k) . "'", $stockKeys));
        if ($this->db2 !== null) {
            [$closingRows, $dueRows] = $this->bothAtOnce(sprintf(self::SQL_CLOSING, $list), sprintf(self::SQL_DUE, $list));
        } else {
            $closingRows = $this->db->query(sprintf(self::SQL_CLOSING, $list))->fetch_all(MYSQLI_ASSOC);
            $dueRows = $this->db->query(sprintf(self::SQL_DUE, $list))->fetch_all(MYSQLI_ASSOC);
        }
        $closing = self::sumByKey($closingRows);
        $due = self::sumByKey($dueRows);
        $net = [];
        foreach ($stockKeys as $sk) {
            $k = Catalog::reportKey($sk);
            $net[$k] = ($closing[$k] ?? 0.0) - ($due[$k] ?? 0.0);
        }
        return $net;
    }

    /**
     * Runs the two queries on the two connections at once. Any failure throws (never a partial result).
     * @return array{0: array<int, array>, 1: array<int, array>}
     */
    private function bothAtOnce(string $sql1, string $sql2): array
    {
        $conns = [$this->db, $this->db2];
        $conns[0]->query($sql1, MYSQLI_ASYNC);
        $conns[1]->query($sql2, MYSQLI_ASYNC);
        $results = [];
        $error = null;
        $deadline = microtime(true) + self::PARALLEL_TIMEOUT;
        while (count($results) < 2) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Stock query timed out after ' . self::PARALLEL_TIMEOUT . ' s');
            }
            $read = $errors = $reject = [];
            foreach ($conns as $i => $c) {
                if (!array_key_exists($i, $results)) {
                    $read[] = $errors[] = $reject[] = $c;
                }
            }
            if (mysqli_poll($read, $errors, $reject, 1) === false) {
                throw new RuntimeException('Waiting for the stock queries failed');
            }
            foreach ($read as $c) {
                $i = $c === $conns[0] ? 0 : 1;
                try {
                    $res = $c->reap_async_query();
                    $results[$i] = $res instanceof mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : [];
                } catch (Throwable $e) {
                    $results[$i] = [];
                    $error ??= $e;           // reap the other query too, then report the first failure
                }
            }
            foreach (array_merge($errors, $reject) as $c) {
                $i = $c === $conns[0] ? 0 : 1;
                $results[$i] = [];
                $error ??= new RuntimeException('Stock query failed on connection ' . ($i + 1));
            }
        }
        if ($error !== null) {
            throw $error;
        }
        return [$results[0], $results[1]];
    }

    /**
     * Not a server-side prepared statement on purpose: the server's table_definition_cache (400) is smaller than
     * its table count (~3,000), so prepared statements over these views fail with error 1615 ("needs to be
     * re-prepared"), and changing server settings is out of scope. The values are itemmaster names chosen by
     * Catalog (never raw user text) and are escaped for the connection's character set (set_charset utf8mb4).
     * @return array<string, float>
     */
    private static function sumByKey(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $k = Catalog::reportKey((string) $row['k']);
            $out[$k] = ($out[$k] ?? 0.0) + (float) $row['v'];
        }
        return $out;
    }
}
