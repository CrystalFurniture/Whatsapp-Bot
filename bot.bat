@echo off
rem Runs a bot command with PHP 8.2 or newer and the extensions the bot needs (found by services\php.bat).
rem Examples, from the bot folder:
rem   bot.bat bin\senders.php list
rem   bot.bat tools\check_meta.php
rem   bot.bat tests\whatsapp.php
setlocal
cd /d "%~dp0"
call services\php.bat
if errorlevel 1 (
    echo PHP 8.2 or newer not found. Put the full path of php.exe in config\php_path.txt - see services\php.bat.
    exit /b 1
)
"%PHP%" %PHPARGS% %*
exit /b %errorlevel%
