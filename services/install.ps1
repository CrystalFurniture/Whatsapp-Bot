# Installs the WhatsApp bot as three scheduled tasks that start at boot (before anyone logs in) under the
# SYSTEM account and keep running: WhatsAppBot\Webhook, WhatsAppBot\Worker, WhatsAppBot\Tunnel.
# Each runs a services\run_*.bat that restarts its program if it stops. Safe to run again (replaces the tasks).
#   Right-click > Run with PowerShell, or:  powershell -ExecutionPolicy Bypass -File services\install.ps1
# Undo with services\uninstall.ps1.

$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Write-Host 'Asking Windows for administrator rights...'
    Start-Process powershell.exe -Verb RunAs -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-NoExit', '-File', "`"$PSCommandPath`"")
    exit
}

# Copies started by hand (start_*.bat windows, run_*.bat loops) would hold the port / lock: stop them first.
$mine = Get-CimInstance Win32_Process | Where-Object {
    ($_.Name -eq 'cmd.exe' -and $_.CommandLine -like '*services\run_*.bat*') -or
    ($_.Name -eq 'php.exe' -and ($_.CommandLine -like '*127.0.0.1:8096*' -or $_.CommandLine -like '*bin\worker.php*' -or $_.CommandLine -like '*bin/worker.php*')) -or
    ($_.Name -eq 'ngrok.exe' -and $_.CommandLine -like '*ngrok-bot.yml*')
}
foreach ($p in $mine) {
    Write-Host "Stopping running copy: $($p.Name) (process $($p.ProcessId))"
    Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue
}

$tasks = [ordered]@{
    'Webhook' = 'run_webhook.bat'
    'Tunnel'  = 'run_tunnel.bat'
    'Worker'  = 'run_worker.bat'
}
foreach ($name in $tasks.Keys) {
    $bat = Join-Path $PSScriptRoot $tasks[$name]
    $action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c `"$bat`"" -WorkingDirectory $root
    $trigger = New-ScheduledTaskTrigger -AtStartup
    $settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 `
        -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable -AllowStartIfOnBatteries `
        -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -Priority 4
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName $name -TaskPath '\WhatsAppBot\' -Action $action -Trigger $trigger `
        -Settings $settings -Principal $principal -Description "WhatsApp stock bot: $($tasks[$name])" -Force | Out-Null
    Start-ScheduledTask -TaskPath '\WhatsAppBot\' -TaskName $name
    Write-Host "Installed and started: WhatsAppBot\$name"
}

# The bot must stay reachable: no sleep or hibernate while on mains power (screen may still turn off).
powercfg /change standby-timeout-ac 0
powercfg /change hibernate-timeout-ac 0
Write-Host 'Sleep and hibernate on mains power: off'

Start-Sleep -Seconds 8
& (Join-Path $PSScriptRoot 'status.ps1')
