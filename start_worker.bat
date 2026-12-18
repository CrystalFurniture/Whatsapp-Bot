@echo off
rem Answers WhatsApp messages stored by the webhook. Keep this window open. Close it to stop replying.
cd /d "%~dp0"
call services\php.bat || (echo PHP 8.2 or newer not found - see services\php.bat & pause & exit /b 1)
"%PHP%" %PHPARGS% bin\worker.php
