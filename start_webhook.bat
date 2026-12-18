@echo off
rem WhatsApp webhook on http://127.0.0.1:8096 (only web\webhook is served). Expose this port, and nothing else,
rem through the HTTPS tunnel. Close the window to stop.
cd /d "%~dp0"
echo WhatsApp webhook: http://127.0.0.1:8096
"C:\php83\php.exe" -d extension=pdo_sqlite -S 127.0.0.1:8096 -t web\webhook
