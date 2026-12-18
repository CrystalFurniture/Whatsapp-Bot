<?php
declare(strict_types=1);

// Usage:  C:\php83\php.exe enquiry.php "CS-156 (ST-152), MD-211"
//         (no argument: reads the models from standard input)

require __DIR__ . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
if (function_exists('sapi_windows_cp_set')) {
    sapi_windows_cp_set(65001);   // UTF-8 console for ✅ / ❌ / –
}

$text = $argc > 1 ? implode(' ', array_slice($argv, 1)) : (string) stream_get_contents(STDIN);
$t0 = microtime(true);
echo stock_enquiry_answer($text), "\n";
fwrite(STDERR, sprintf("(%.2f s)\n", microtime(true) - $t0));
