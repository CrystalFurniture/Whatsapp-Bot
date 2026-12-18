@echo off
rem Finds PHP 8.2 or newer for the bot. Sets PHP (full path of php.exe) and PHPARGS (extra options to pass to it),
rem or returns errorlevel 1 when there is none. Used by run_*.bat, start_*.bat and bot.bat; call it from the bot folder.
rem
rem Takes the first PHP 8.2 or newer of:
rem   1. config\php_path.txt  - optional: one line, the full path of php.exe (for a PHP installed somewhere else)
rem   2. C:\php83, C:\php82, C:\php, C:\xampp\php
rem   3. php.exe on the PATH
rem The bot needs mysqli, curl, openssl, mbstring and pdo_sqlite. Those this PHP does not already load are loaded
rem with -d options for the bot only: no php.ini is ever changed.
set "PHP="
set "PHPARGS="
set "PHPWANT="
if exist "config\php_path.txt" set /p PHPWANT=<"config\php_path.txt"
if defined PHPWANT set "PHPWANT=%PHPWANT:"=%"
if defined PHPWANT call :try "%PHPWANT%"
call :try "C:\php83\php.exe"
call :try "C:\php82\php.exe"
call :try "C:\php\php.exe"
call :try "C:\xampp\php\php.exe"
if not defined PHP for /f "delims=" %%P in ('where php.exe 2^>nul') do call :try "%%P"
if not defined PHP exit /b 1

set "PHPMODS=%TEMP%\wa-bot-php-missing-%RANDOM%.txt"
set "PHPMISS="
"%PHP%" -r "foreach (['mysqli', 'curl', 'openssl', 'mbstring', 'pdo_sqlite'] as $e) { if (!extension_loaded($e)) { echo $e, ' '; } } echo '.';" > "%PHPMODS%" 2>nul
set /p PHPMISS=<"%PHPMODS%"
del "%PHPMODS%" >nul 2>&1
if defined PHPMISS set "PHPMISS=%PHPMISS:.=%"
if defined PHPMISS for %%E in (%PHPMISS%) do call set "PHPARGS=%%PHPARGS%% -d extension=%%E"
if defined PHPARGS for %%D in ("%PHP%") do set "PHPARGS=-d "extension_dir=%%~dpDext"%PHPARGS%"
exit /b 0

:try
if defined PHP exit /b 0
if not exist "%~1" exit /b 0
"%~1" -n -r "exit(PHP_VERSION_ID >= 80200 ? 0 : 1);" >nul 2>&1 && set "PHP=%~1"
exit /b 0
