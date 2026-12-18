# Shows whether the WhatsApp bot is running. No administrator rights needed.
#   powershell -ExecutionPolicy Bypass -File services\status.ps1

$root = Split-Path $PSScriptRoot -Parent
$url = 'https://undivided-shingle-undermine.ngrok-free.dev'

function Show($ok, $text) { Write-Host ('  {0,-7} {1}' -f ($(if ($ok) { 'OK' } else { 'PROBLEM' })), $text) }

Write-Host 'WhatsApp bot'
try {
    $tasks = Get-ScheduledTask -TaskPath '\WhatsAppBot\' -ErrorAction Stop
    foreach ($t in $tasks) { Show ($t.State -eq 'Running') "task WhatsAppBot\$($t.TaskName): $($t.State)" }
} catch {
    Write-Host '  (scheduled tasks not visible without administrator rights, or not installed)'
}

$procs = Get-CimInstance Win32_Process
$web = $procs | Where-Object { $_.Name -eq 'php.exe' -and $_.CommandLine -like '*127.0.0.1:8096*' }
$wrk = $procs | Where-Object { $_.Name -eq 'php.exe' -and ($_.CommandLine -like '*bin\worker.php*' -or $_.CommandLine -like '*bin/worker.php*') }
$ngk = $procs | Where-Object { $_.Name -eq 'ngrok.exe' -and $_.CommandLine -like '*ngrok-bot.yml*' }
Show ([bool]$web) 'webhook server process'
Show ([bool]$wrk) 'worker process'
Show ([bool]$ngk) 'tunnel process'

try {
    $r = Invoke-WebRequest -Uri "$url/?hub.mode=subscribe&hub.verify_token=status-check&hub.challenge=1" -UseBasicParsing -TimeoutSec 15 -Headers @{ 'ngrok-skip-browser-warning' = '1' }
    Show $false "public address answered $($r.StatusCode) (expected 403)"
} catch {
    $code = $_.Exception.Response.StatusCode.value__
    Show ($code -eq 403) "public address $url reaches the bot (HTTP $code)"
}

foreach ($log in 'worker', 'webhook', 'tunnel') {
    $f = Join-Path $root "logs\$log.log"
    if (Test-Path $f) {
        Write-Host "`nLast lines of logs\$log.log:"
        Get-Content $f -Tail 4 | ForEach-Object { Write-Host "    $_" }
    }
}
