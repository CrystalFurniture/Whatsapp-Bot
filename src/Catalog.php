<?php
declare(strict_types=1);

/**
 * Finished-goods models from itemmaster, and the rules for matching what a user typed to them.
 *
 * Items are grouped exactly like ItemWiseStock.php: one entry per LOWER(REPLACE(TRIM(ItemName),' ','')),
 * named after the row with the lowest ItemId.
 */
final class Catalog
{
    /** @var array<string, array{name:string, stockKey:string, alnum:string, bounds:array<int,bool>}> by report key */
    private array $items = [];
    /** @var array<string, string[]> alphanumeric key => report keys */
    private array $byAlnum = [];
    /** @var array<string, string[]> itemAlias_key => report keys */
    private array $byAlias = [];

    public static function load(mysqli $db): self
    {
        $res = $db->query(
            "SELECT ItemId, ItemName, NewItem, itemAlias_key
               FROM itemmaster
              WHERE ItemGroup = 'Finished Goods' AND deleted = '0' AND TRIM(ItemName) <> ''
              ORDER BY ItemId"
        );
        return self::fromRows($res->fetch_all(MYSQLI_ASSOC));
    }

    /** @param array<int, array{ItemName:string, NewItem?:?string, itemAlias_key?:?string}> $rows, lowest ItemId first */
    public static function fromRows(array $rows): self
    {
        $c = new self();
        foreach ($rows as $r) {
            $name = trim((string) $r['ItemName']);
            $key = self::reportKey($name);
            if ($key === '') {
                continue;
            }
            if (!isset($c->items[$key])) {
                [$alnum, $bounds] = self::alnumWithBoundaries($name);
                $c->items[$key] = [
                    'name' => preg_replace('/\s+/', ' ', $name),
                    'stockKey' => str_replace(' ', '', $name),
                    'alnum' => $alnum,
                    'bounds' => $bounds,
                ];
                if ($alnum !== '') {
                    $c->byAlnum[$alnum][] = $key;
                }
            }
            $alias = (string) ($r['itemAlias_key'] ?? '');
            if ($alias !== '' && !in_array($key, $c->byAlias[$alias] ?? [], true)) {
                $c->byAlias[$alias][] = $key;
            }
        }
        return $c;
    }

    /** The key the ERP stock report groups by: lower case, spaces removed. */
    public static function reportKey(string $s): string
    {
        return strtolower(str_replace(' ', '', $s));
    }

    /** Lower case letters and digits only: "CS 156", "cs-156" and "CS156" all become "cs156". */
    public static function alnum(string $s): string
    {
        return (string) preg_replace('/[^0-9a-z]+/', '', strtolower($s));
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return string[] every report key */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->items));
    }

    /** @return array{name:string, stockKey:string} */
    public function item(string $key): array
    {
        return $this->items[$key];
    }

    /**
     * Match one typed model.
     * Returns ['type' => 'items', 'keys' => report keys, 'family' => bool] or ['type' => 'notfound', 'suggestions' => names].
     */
    public function resolve(string $query): array
    {
        $query = trim($query);
        $key = self::reportKey($query);
        if (isset($this->items[$key])) {                       // 1. exact (case and spaces ignored),
            // plus any item with the same letters and digits (the same product entered twice, e.g. CT01 / CT-01)
            $same = $this->byAlnum[$this->items[$key]['alnum']] ?? [$key];
            return ['type' => 'items', 'keys' => $this->sorted($same), 'family' => count($same) > 1];
        }
        $a = self::alnum($query);
        if ($a === '') {
            return ['type' => 'notfound', 'suggestions' => []];
        }
        if (isset($this->byAlnum[$a])) {                       // 2. same letters and digits
            return ['type' => 'items', 'keys' => $this->sorted($this->byAlnum[$a]), 'family' => count($this->byAlnum[$a]) > 1];
        }
        if (isset($this->byAlias[$a])) {                       // 3. alias (itemAlias_key)
            return ['type' => 'items', 'keys' => $this->sorted($this->byAlias[$a]), 'family' => count($this->byAlias[$a]) > 1];
        }
        $family = $this->family($a);                           // 4. model family, e.g. CS-156 -> CS-156 (...)
        if ($family) {
            return ['type' => 'items', 'keys' => $family, 'family' => count($family) > 1];
        }
        return ['type' => 'notfound', 'suggestions' => $this->suggest($a)];
    }

    /**
     * Items whose name continues the typed model at a natural break, so "CS-156" finds "CS-156 (ST-152)"
     * but not "CS-1560", and "CS-15" does not find "CS-156 (...)".
     */
    private function family(string $a): array
    {
        if (strlen($a) < 2) {
            return [];
        }
        $len = strlen($a);
        $keys = [];
        foreach ($this->items as $key => $it) {
            if (strlen($it['alnum']) > $len && isset($it['bounds'][$len]) && strncmp($it['alnum'], $a, $len) === 0) {
                $keys[] = (string) $key;   // PHP turns numeric keys such as "40041677" into integers
            }
        }
        return $this->sorted($keys);
    }

    /** Up to 3 names at most 2 letters/digits away from what was typed. */
    private function suggest(string $a): array
    {
        if (strlen($a) < 3) {
            return [];
        }
        $found = [];
        foreach ($this->items as $it) {
            $b = $it['alnum'];
            if ($b === '' || abs(strlen($b) - strlen($a)) > 2) {
                continue;
            }
            $d = levenshtein($a, $b);
            if ($d <= 2) {
                $found[] = [$d, $it['name']];
            }
        }
        usort($found, fn($x, $y) => $x[0] <=> $y[0] ?: strnatcasecmp($x[1], $y[1]));
        return array_slice(array_values(array_unique(array_column($found, 1))), 0, 3);
    }

    private function sorted(array $keys): array
    {
        usort($keys, fn($x, $y) => strnatcasecmp($this->items[$x]['name'], $this->items[$y]['name']));
        return $keys;
    }

    /**
     * Letters and digits of the name, plus the positions in that string where the name has a natural break:
     * a space or punctuation, or a change between letters and digits ("CS-156 (ST-152)" -> breaks after cs, 156, st).
     * @return array{0:string, 1:array<int,bool>}
     */
    private static function alnumWithBoundaries(string $name): array
    {
        $s = strtolower($name);
        $out = '';
        $bounds = [];
        $sep = false;
        $prevType = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $ch = $s[$i];
            $type = ($ch >= '0' && $ch <= '9') ? 'd' : (($ch >= 'a' && $ch <= 'z') ? 'l' : '');
            if ($type === '') {
                $sep = true;
                continue;
            }
            if ($out !== '' && ($sep || $type !== $prevType)) {
                $bounds[strlen($out)] = true;
            }
            $out .= $ch;
            $prevType = $type;
            $sep = false;
        }
        return [$out, $bounds];
    }
}
