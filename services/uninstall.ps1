# Removes the WhatsApp bot's scheduled tasks and stops the bot (webhook server, worker, tunnel).
# Messages arriving while it is stopped are not answered. Install again with services\install.ps1.
#   powershell -ExecutionPolicy Bypass -File services\uninstall.ps1

$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Start-Process powershell.exe -Verb RunAs -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-NoExit', '-File', "`"$PSCommandPath`"")
    exit
}

foreach ($name in 'Worker', 'Tunnel', 'Webhook') {
    Stop-ScheduledTask -TaskPath '\WhatsAppBot\' -TaskName $name -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskPath '\WhatsAppBot\' -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Write-Host "Removed task WhatsAppBot\$name"
}
# The task's cmd.exe loop and its program: stop both.
Get-CimInstance Win32_Process | Where-Object {
    ($_.Name -eq 'cmd.exe' -and $_.CommandLine -like '*services\run_*.bat*') -or
    ($_.Name -eq 'php.exe' -and ($_.CommandLine -like '*127.0.0.1:8096*' -or $_.CommandLine -like '*bin\worker.php*')) -or
    ($_.Name -eq 'ngrok.exe' -and $_.CommandLine -like '*ngrok-bot.yml*')
} | ForEach-Object {
    Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
    Write-Host "Stopped $($_.Name) (process $($_.ProcessId))"
}
Write-Host 'Bot stopped. (Sleep settings were left as they are.)'
