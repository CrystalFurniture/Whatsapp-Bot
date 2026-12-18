@echo off
rem Local stock enquiry page: http://127.0.0.1:8095  (this computer only; close the window to stop)
cd /d "%~dp0"
echo Stock enquiry prototype: http://127.0.0.1:8095
"C:\php83\php.exe" -S 127.0.0.1:8095 -t public
