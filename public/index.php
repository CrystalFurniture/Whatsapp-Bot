<?php
declare(strict_types=1);

// Local test page. Start with start_local.bat (serves on http://127.0.0.1:8095 only).

require __DIR__ . '/../src/bootstrap.php';

$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if ($remote !== '127.0.0.1' && $remote !== '::1') {
    http_response_code(403);
    exit('Local access only.');
}

$models = isset($_POST['models']) ? substr((string) $_POST['models'], 0, 2000) : '';
$reply = null;
$seconds = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $t0 = microtime(true);
    $reply = stock_enquiry_answer($models);
    $seconds = microtime(true) - $t0;
}
$h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Stock enquiry – local prototype</title>
<style>
  body { font: 15px/1.5 system-ui, sans-serif; max-width: 640px; margin: 40px auto; padding: 0 16px; color: #111; }
  input[type=text] { width: 100%; padding: 8px; font-size: 15px; box-sizing: border-box; }
  button { margin-top: 8px; padding: 7px 18px; font-size: 15px; }
  pre { background: #f4f6f8; padding: 14px; white-space: pre-wrap; border-radius: 6px; }
  .muted { color: #666; font-size: 13px; }
</style>
</head>
<body>
<h1>Stock enquiry</h1>
<form method="post">
  <label for="models">Model numbers, separated by commas</label>
  <input type="text" id="models" name="models" value="<?= $h($models) ?>" placeholder="CS-156 (ST-152), MD-211" autofocus>
  <button type="submit">Check stock</button>
</form>
<?php if ($reply !== null): ?>
  <pre><?= $h($reply) ?></pre>
  <p class="muted">Answered in <?= number_format($seconds, 2) ?> s · data from <?= $h('tally_io_demo_test') ?> (read-only)</p>
<?php endif; ?>
</body>
</html>
