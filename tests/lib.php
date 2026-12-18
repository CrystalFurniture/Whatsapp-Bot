<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
if (function_exists('sapi_windows_cp_set')) {
    sapi_windows_cp_set(65001);
}

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    $ok ? $GLOBALS['__pass']++ : $GLOBALS['__fail']++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "\n       " . $detail) . "\n";
}

function same($expected, $actual): array
{
    return [$expected === $actual, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)];
}

function finish(): void
{
    printf("\n%d passed, %d failed\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
    exit($GLOBALS['__fail'] ? 1 : 0);
}
