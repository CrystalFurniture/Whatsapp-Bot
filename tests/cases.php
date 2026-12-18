<?php
declare(strict_types=1);

// Offline tests: matching rules, quantity rules, reply format and failure handling. No database needed.
// Run: C:\php83\php.exe tests\cases.php

require __DIR__ . '/lib.php';

$catalog = Catalog::fromRows([
    ['ItemName' => 'CS-156 (156.3P)'],
    ['ItemName' => 'CS-156 (156.4P)'],
    ['ItemName' => 'CS-156 (ST-152)', 'itemAlias_key' => 'fn2243926'],
    ['ItemName' => 'CS-1560'],
    ['ItemName' => 'CS-15'],
    ['ItemName' => 'CT-01'],
    ['ItemName' => 'CT01'],
    ['ItemName' => 'MD-211 (211.6 HDS)'],
    ['ItemName' => 'SWDN-07 (A) SABI'],
    ['ItemName' => 'MT-01'],
    ['ItemName' => 'mt-01'],          // same report key as MT-01: grouped, first row's name kept
]);

$names = fn(array $r) => $r['type'] === 'items' ? array_map(fn($k) => $catalog->item($k)['name'], $r['keys']) : [];

echo "Matching\n";
$cases = [
    // typed                    expected names                                                   family?
    ['cs-156 (st-152)',         ['CS-156 (ST-152)'],                                            false, 'exact, case ignored'],
    ['CS-156(ST-152)',          ['CS-156 (ST-152)'],                                            false, 'exact, spaces ignored'],
    ['CS156 ST152',             ['CS-156 (ST-152)'],                                            false, 'punctuation ignored'],
    ['FN2243926',               ['CS-156 (ST-152)'],                                            false, 'alias'],
    ['CS-156',                  ['CS-156 (156.3P)', 'CS-156 (156.4P)', 'CS-156 (ST-152)'],     true,  'family lists every variant'],
    ['cs 156',                  ['CS-156 (156.3P)', 'CS-156 (156.4P)', 'CS-156 (ST-152)'],     true,  'family, typed loosely'],
    ['CS-15',                   ['CS-15'],                                                      false, 'exact wins over family'],
    ['CT01',                    ['CT-01', 'CT01'],                                              true,  'exact name also lists its same-letters twin'],
    ['ct-01',                   ['CT-01', 'CT01'],                                              true,  'twin listed whichever spelling is typed'],
    ['C-T-0-1',                 ['CT-01', 'CT01'],                                              true,  'same letters/digits: both listed'],
    ['SWDN-07',                 ['SWDN-07 (A) SABI'],                                           false, 'family with one member is a single answer'],
    ['MT-01',                   ['MT-01'],                                                      false, 'duplicate names grouped like the report'],
    ['md-211',                  ['MD-211 (211.6 HDS)'],                                         false, 'family prefix'],
];
foreach ($cases as [$typed, $expect, $family, $label]) {
    $r = $catalog->resolve($typed);
    [$ok, $d] = same($expect, $names($r));
    check("$label: \"$typed\"", $ok && $r['family'] === $family, $d . ' family=' . var_export($r['family'] ?? null, true));
}

$r = $catalog->resolve('CS-1');
check('no match at an unnatural break: "CS-1"', $r['type'] === 'notfound');
$r = $catalog->resolve('CS-156');
check('"CS-156" does not list CS-1560', !in_array('CS-1560', $names($r), true));
$r = $catalog->resolve('CS-156 (ST-153)');
check('typo gives a suggestion', $r['type'] === 'notfound' && in_array('CS-156 (ST-152)', $r['suggestions'], true), var_export($r, true));
$r = $catalog->resolve('---');
check('punctuation only: not found, no suggestion', $r['type'] === 'notfound' && $r['suggestions'] === []);

$numeric = Catalog::fromRows([['ItemName' => '40041677'], ['ItemName' => '40041630'], ['ItemName' => '4004-1']]);
$ok = true;
try {
    foreach (['40041677', '4004', '40041630'] as $q) {
        $r = $numeric->resolve($q);
        foreach ($r['keys'] ?? [] as $k) {
            $numeric->item($k);
        }
    }
    foreach ($numeric->keys() as $k) {
        $numeric->item($k);
    }
} catch (TypeError $e) {
    $ok = false;
}
check('numeric model names (e.g. 40041677) work', $ok && $numeric->resolve('4004')['keys'] === ['4004-1']);

echo "\nQuantities\n";
foreach ([[61.0, [61, true]], [0.5, [1, true]], [0.4, [0, false]], [0.0, [0, false]], [-3.0, [0, false]], [-0.4, [0, false]]] as [$in, $exp]) {
    [$ok, $d] = same($exp, Formatter::quantity($in));
    check("net $in", $ok, $d);
}
check('in-stock line', Formatter::itemLine('A', 61) === '✅ A — *61*');
check('out-of-stock line (negative shown as 0)', Formatter::itemLine('A', -5) === '❌ A — *0*');
check('singular and plural', Formatter::plural(1, 'variant', 'variants') === '1 variant' && Formatter::plural(6, 'variant', 'variants') === '6 variants');

echo "\nReplies\n";
final class FakeStock implements StockSource
{
    public array $calls = [];
    public function __construct(private array $net, private bool $fail = false) {}
    public function netAvailable(array $stockKeys): array
    {
        $this->calls[] = $stockKeys;
        if ($this->fail) {
            throw new RuntimeException('simulated database failure');
        }
        // Same contract as StockReader: every requested key is returned; no stock row means 0.
        $out = [];
        foreach ($stockKeys as $k) {
            $rk = Catalog::reportKey($k);
            $out[$rk] = $this->net[$rk] ?? 0.0;
        }
        return $out;
    }
}
$stock = new FakeStock(['cs-156(156.3p)' => 25.0, 'cs-156(156.4p)' => 5.0, 'cs-156(st-152)' => 61.0, 'md-211(211.6hds)' => -2.0]);
$enq = new StockEnquiry($catalog, $stock);
$at = new DateTimeImmutable('2026-12-10 14:32');
$reply = $enq->answer('CS-156 (ST-152), MD-211, CS-156, XYZ-99, CS-156 (ST-153)', $at);
$expected = <<<TXT
*CRYSTAL FURNITECH*
_Live Stock Availability_
━━━━━━━━━━━━━━━━━━━━

✅ CS-156 (ST-152) — *61*
❌ MD-211 (211.6 HDS) — *0*

*Model: CS-156*
3 variants found

✅ CS-156 (156.3P) — *25*
✅ CS-156 (156.4P) — *5*
✅ CS-156 (ST-152) — *61*

⚠️ *XYZ-99* — not found
⚠️ *CS-156 (ST-153)* — not found
_Did you mean: CS-156 (ST-152)?_

━━━━━━━━━━━━━━━━━━━━
🟢 3 Available · 🔴 1 Out of stock
Updated: 10 Dec 2026 | 02:32 PM
TXT;
check('branded reply format (several models, family, not found)', $reply === $expected, "got:\n$reply");
check('all models read in one call', count($stock->calls) === 1);
$one = $enq->answer('cs-156 (st-152)', $at);
check('single model: one line, 1 available', str_contains($one, "━━━━━━━━━━━━━━━━━━━━\n\n✅ CS-156 (ST-152) — *61*\n\n━━━━━━━━━━━━━━━━━━━━\n🟢 1 Available · 🔴 0 Out of stock") && !str_contains($one, 'Model:'), $one);
$lower = $enq->answer('cs-156', $at);
check('family heading uses the catalogue spelling', str_contains($lower, '*Model: CS-156*'), $lower);
$none = $enq->answer('XYZ-99', $at);
check('nothing found: no availability line, still timestamped', !str_contains($none, 'Available') && str_contains($none, '⚠️ *XYZ-99* — not found') && str_contains($none, 'Updated: '), $none);
check('time shown in IST whatever the input zone', str_contains($enq->answer('MD-211', new DateTimeImmutable('2026-12-11 05:17', new DateTimeZone('UTC'))), 'Updated: 11 Dec 2026 | 10:47 AM'));

check('commas, semicolons and new lines split models', StockEnquiry::parse(" a , b;\n c ,, ") === ['a', 'b', 'c']);
check('empty input', $enq->answer(' , ') === Formatter::EMPTY_INPUT);
$many = implode(',', array_fill(0, 12, 'CS-15'));
check('more than 10 models: note added', str_contains($enq->answer($many, $at), 'Only the first 10 models were checked'));

$big = [];
for ($i = 1; $i <= 25; $i++) {
    $big[] = ['ItemName' => "AB-1 ($i)"];
}
$bigReply = (new StockEnquiry(Catalog::fromRows($big), new FakeStock([])))->answer('AB-1', $at);
check('family over 20: first 20 shown + ask to be specific',
    str_contains($bigReply, "*Model: AB-1*\n25 variants found · showing first 20") && substr_count($bigReply, '❌') === 20
    && str_contains($bigReply, '_Send a more specific model number to see the rest._'), $bigReply);
check('item with no stock row is 0 / Out of stock', str_contains($bigReply, '❌ AB-1 (1) — *0*'));
check('counts cover only the variants shown', str_contains($bigReply, '🟢 0 Available · 🔴 20 Out of stock'));

echo "\nFailures are never shown as 0\n";
$threw = false;
try {
    (new StockEnquiry($catalog, new FakeStock([], true)))->answer('CS-156 (ST-152)', $at);
} catch (RuntimeException $e) {
    $threw = true;
}
check('database failure raises an error (no stock figures produced)', $threw);

final class ShortStock implements StockSource
{
    public function netAvailable(array $stockKeys): array { return []; }
}
$threw = false;
try {
    (new StockEnquiry($catalog, new ShortStock()))->answer('CS-156 (ST-152)', $at);
} catch (RuntimeException $e) {
    $threw = true;
}
check('missing stock result raises an error instead of showing 0', $threw);

$badCfg = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($badCfg, "<?php return ['host' => '127.0.0.1', 'user' => 'nobody', 'pass' => 'x', 'name' => 'none'];");
check('unreachable database: "temporarily unavailable" reply',
    stock_enquiry_answer('CS-156 (ST-152)', $badCfg) === Formatter::UNAVAILABLE);
unlink($badCfg);
check('missing config: "temporarily unavailable" reply',
    stock_enquiry_answer('CS-156 (ST-152)', APP_ROOT . '/config/does-not-exist.php') === Formatter::UNAVAILABLE);

finish();
