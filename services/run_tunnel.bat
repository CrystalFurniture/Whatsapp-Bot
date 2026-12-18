@echo off
rem WhatsApp bot: ngrok tunnel https://undivided-shingle-undermine.ngrok-free.dev -> http://127.0.0.1:8096
rem (defined in config\ngrok-bot.yml, the bot's own ngrok account).
rem Runs forever: if ngrok stops, it is started again after 5 seconds. Output goes to logs\tunnel.log.
rem Started at boot by the scheduled task created with services\install.ps1; can also be run by hand.
setlocal
cd /d "%~dp0.."
if not exist logs mkdir logs
set LOG=logs\tunnel.log
rem ngrok.exe travels with the bot folder (tools\ngrok), so the folder can be copied to another PC as it is.
set NGROK=%CD%\tools\ngrok\ngrok.exe
:loop
for %%F in ("%LOG%") do if exist "%%~F" if %%~zF GTR 10485760 move /y "%%~F" "%%~F.old" >nul
echo [%date% %time%] starting >> "%LOG%"
"%NGROK%" start --all --config "config\ngrok-bot.yml" --log stdout --log-level warn >> "%LOG%" 2>&1
echo [%date% %time%] stopped with exit code %errorlevel%, starting again in 5 seconds >> "%LOG%"
rem ping instead of timeout: timeout fails when there is no console (as in a scheduled task)
ping -n 6 127.0.0.1 >nul
goto loop
