@echo off
rem Public HTTPS address for the WhatsApp webhook (port 8096 only), using the bot's own ngrok account
rem (config\ngrok-bot.yml). Your other ngrok tunnels are not affected. Close the window to stop.
cd /d "%~dp0"
"%~dp0tools\ngrok\ngrok.exe" http 127.0.0.1:8096 --config "%~dp0config\ngrok-bot.yml"
