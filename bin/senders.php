<?php
declare(strict_types=1);

// Registered WhatsApp numbers: only these get stock replies.
//   php -d extension=pdo_sqlite bin\senders.php list
//   php -d extension=pdo_sqlite bin\senders.php add 9876543210 "Sharma Furniture" dealer ["note"]
//   php -d extension=pdo_sqlite bin\senders.php add 9876543210 "Rahul (Sales)" employee
//   php -d extension=pdo_sqlite bin\senders.php disable 9876543210
//   php -d extension=pdo_sqlite bin\senders.php enable 9876543210
//   php -d extension=pdo_sqlite bin\senders.php import data\senders.csv [--type=dealer] [--apply]
//      Checks the CSV and shows what would change (first 50 / 20; --all for everything); saves only with --apply. Columns by heading:
//      mobile, name, type (dealer/employee; or --type for the whole file), note. Numbers already
//      registered get the new name/type/note and keep their enabled/disabled state.

require __DIR__ . '/../src/bootstrap.php';

$store = new BotStore(BOT_STORE_FILE);
$cmd = $argv[1] ?? 'list';
$now = time();

switch ($cmd) {
    case 'add':
        $phone = normalize_phone($argv[2] ?? '');
        $name = trim($argv[3] ?? '');
        $kind = strtolower($argv[4] ?? '');
        if ($phone === '' || $name === '' || !in_array($kind, ['dealer', 'employee'], true)) {
            exit("Usage: add <mobile> <name> <dealer|employee> [note]\n");
        }
        $store->saveSender($phone, $name, $kind, true, $argv[5] ?? null, $now);
        echo "Registered $phone ($name, $kind)\n";
        break;
    case 'disable':
    case 'enable':
        $phone = normalize_phone($argv[2] ?? '');
        echo $store->setSenderActive($phone, $cmd === 'enable', $now) ? ucfirst($cmd) . "d $phone\n" : "Not registered: $phone\n";
        break;
    case 'import':
        $file = $argv[2] ?? '';
        $opts = array_slice($argv, 3);
        $apply = in_array('--apply', $opts, true);
        $type = null;
        foreach ($opts as $o) {
            if (str_starts_with($o, '--type=')) {
                $type = strtolower(substr($o, 7));
                if (!in_array($type, ['dealer', 'employee'], true)) {
                    exit("--type must be dealer or employee\n");
                }
            }
        }
        if ($file === '' || !is_file($file)) {
            exit("Usage: import <file.csv> [--type=dealer|employee] [--apply]\n");
        }
        $res = SenderImport::parse((string) file_get_contents($file), $type);
        $new = $changed = $same = 0;
        $listed = 0;
        $all = in_array('--all', $opts, true);
        foreach ($res['rows'] as $r) {
            $old = $store->sender($r['phone']);
            if (!$old) {
                $new++;
                $what = 'NEW    ';
            } elseif ($old['name'] === $r['name'] && $old['kind'] === $r['kind'] && ($old['note'] ?? null) === $r['note']) {
                $same++;
                continue;
            } else {
                $changed++;
                $what = 'UPDATE ';
            }
            if ($all || ++$listed <= 50) printf("  %s %-13s %-9s %s%s\n", $what, $r['phone'], $r['kind'], $r['name'],
                $old ? "  (was: {$old['name']}, {$old['kind']}" . ($old['active'] ? '' : ', DISABLED - stays disabled') . ')' : '');
            if ($apply) {
                $store->saveSender($r['phone'], $r['name'], $r['kind'], $old ? (bool) $old['active'] : true, $r['note'], $now);
            }
        }
        if (!$all && $listed > 50) {
            echo '  ... and ' . ($listed - 50) . " more (add --all to list every one)\n";
        }
        $groups = [];
        foreach ($res['problems'] as $k => $p) {
            $g = SenderImport::reasonGroup($p['reason']);
            $groups[$g] = ($groups[$g] ?? 0) + 1;
            if ($all || $k < 20) {
                printf("  SKIP    line %-5d %s\n          %s\n", $p['line'], $p['reason'], mb_strimwidth($p['text'], 0, 90, '...'));
            }
        }
        if (!$all && count($res['problems']) > 20) {
            echo '  ... and ' . (count($res['problems']) - 20) . " more skipped rows (add --all to list every one)\n";
        }
        if ($groups) {
            echo "\nSkipped rows by reason:\n";
            arsort($groups);
            foreach ($groups as $g => $n) {
                printf("  %6d  %s\n", $n, $g);
            }
        }
        printf("\n%d new, %d updated, %d already registered as-is, %d skipped.\n", $new, $changed, $same, count($res['problems']));
        echo $apply ? "Saved.\n" : "Nothing saved yet. Check the list above, then run again with --apply.\n";
        break;
    case 'list':
        $rows = $store->senders();
        if (!$rows) {
            echo "No registered numbers.\n";
        }
        foreach ($rows as $r) {
            printf("%-15s %-9s %-8s %s%s\n", $r['phone'], $r['kind'], $r['active'] ? 'active' : 'DISABLED', $r['name'], $r['note'] ? "  ({$r['note']})" : '');
        }
        break;
    default:
        exit("Commands: list | add | enable | disable | import\n");
}
