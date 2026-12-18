@echo off
rem WhatsApp webhook on http://127.0.0.1:8096 (only web\webhook is served). Expose this port, and nothing else,
rem through the HTTPS tunnel. Close the window to stop.
cd /d "%~dp0"
call services\php.bat || (echo PHP 8.2 or newer not found - see services\php.bat & pause & exit /b 1)
echo WhatsApp webhook: http://127.0.0.1:8096
"%PHP%" %PHPARGS% -S 127.0.0.1:8096 -t web\webhook
