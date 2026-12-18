# Pre-flight check before installing the WhatsApp bot on a PC. Changes nothing. No administrator rights needed.
#   powershell -ExecutionPolicy Bypass -File services\check_pc.ps1

$root = Split-Path $PSScriptRoot -Parent
$php = 'C:\php83\php.exe'
$problems = 0
function Show($ok, $text, $fix = '') {
    Write-Host ('  {0,-7} {1}' -f ($(if ($ok) { 'OK' } else { 'PROBLEM' })), $text)
    if (-not $ok) {
        $script:problems++
        if ($fix) { Write-Host "          -> $fix" }
    }
}

Write-Host "Bot folder: $root`n"

# 1. PHP
$phpOk = Test-Path $php
Show $phpOk "PHP at $php" 'copy the whole C:\php83 folder from the old PC'
$checks = @{}
if ($phpOk) {
    Push-Location $root
    $out = & $php -d extension=pdo_sqlite tools\check_pc.php 2>&1
    $phpExit = $LASTEXITCODE
    Pop-Location
    foreach ($line in $out) { $p = "$line".Split('|', 2); if ($p.Count -eq 2) { $checks[$p[0]] = $p[1] } }
    if ($phpExit -ne 0 -or -not $checks.ContainsKey('php')) {
        Show $false 'PHP runs' 'install the Microsoft Visual C++ 2015-2022 Redistributable (x64), then check again'
    } else {
        Show $true "PHP runs (version $($checks['php']))"
        Show ($checks['ext'] -eq '') 'PHP extensions mysqli, curl, openssl, mbstring, pdo_sqlite' "missing: $($checks['ext']) (copy php.ini from the old PC's C:\php83)"
    }
}

# 2. Files that are not in git (copied by hand)
foreach ($f in 'config\db.php', 'config\whatsapp.php', 'config\ngrok-bot.yml', 'tools\ngrok\ngrok.exe', 'data\bot.sqlite') {
    Show (Test-Path (Join-Path $root $f)) $f 'copy it from the old PC (same place in the bot folder)'
}

# 3. Network address (the database login only accepts known addresses)
$ips = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
    Where-Object { $_.IPAddress -like '192.168.*' } | Select-Object -ExpandProperty IPAddress
Write-Host "  INFO    this PC's address: $($ips -join ', ')  (reserve it on the router so it never changes)"

# 4. Database (read-only login)
if ($checks.ContainsKey('db')) {
    $d = $checks['db'].Split('|', 2)
    if ($d[0] -eq 'OK') {
        Show $true "stock database reachable with the bot's read-only login ($($d[1]) item rows)"
    } else {
        $fix = if ($d[1] -like '*Access denied*') { "the login is not allowed from this PC's address yet: ask for SELECT access for $($ips -join ' / ')" } else { 'check the network connection to the database server' }
        Show $false "stock database: $($d[1])" $fix
    }
}

# 5. ngrok
$ngrok = Join-Path $root 'tools\ngrok\ngrok.exe'
if (Test-Path $ngrok) {
    $c = & $ngrok config check --config (Join-Path $root 'config\ngrok-bot.yml') 2>&1
    Show ($LASTEXITCODE -eq 0) 'ngrok settings valid' "$c"
}

# 6. Nothing else using the bot's port or running the bot
$busy = Get-NetTCPConnection -LocalPort 8096 -State Listen -ErrorAction SilentlyContinue
Show (-not $busy) 'port 8096 free' 'something already listens on 8096: stop it (or the bot is already running here)'

# 7. Meta
if ($phpOk) {
    Write-Host "`nMeta (WhatsApp) settings:"
    Push-Location $root
    & $php tools\check_meta.php 2>&1 | ForEach-Object { "  $_" }
    Pop-Location
}

Write-Host ''
if ($problems -eq 0) { Write-Host 'Ready: run services\install.ps1' } else { Write-Host "$problems problem(s) to fix first." }
