@echo off
rem Answers WhatsApp messages stored by the webhook. Keep this window open. Close it to stop replying.
cd /d "%~dp0"
"C:\php83\php.exe" -d extension=pdo_sqlite bin\worker.php
