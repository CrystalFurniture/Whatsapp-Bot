@echo off
rem WhatsApp bot: worker (answers stored messages and sends the replies).
rem Runs forever: if the worker stops - including on purpose after config\whatsapp.php or config\db.php
rem is saved - it is started again after 5 seconds. Output goes to logs\worker.log.
rem Started at boot by the scheduled task created with services\install.ps1; can also be run by hand.
setlocal
cd /d "%~dp0.."
if not exist logs mkdir logs
set LOG=logs\worker.log
:loop
for %%F in ("%LOG%") do if exist "%%~F" if %%~zF GTR 10485760 move /y "%%~F" "%%~F.old" >nul
call "%~dp0php.bat"
if errorlevel 1 goto nophp
echo [%date% %time%] starting with %PHP% >> "%LOG%"
"%PHP%" %PHPARGS% bin\worker.php >> "%LOG%" 2>&1
echo [%date% %time%] stopped with exit code %errorlevel%, starting again in 5 seconds >> "%LOG%"
rem ping instead of timeout: timeout fails when there is no console (as in a scheduled task)
ping -n 6 127.0.0.1 >nul
goto loop
:nophp
echo [%date% %time%] PHP 8.2 or newer not found - see services\php.bat. Trying again in 1 minute. >> "%LOG%"
ping -n 61 127.0.0.1 >nul
goto loop
