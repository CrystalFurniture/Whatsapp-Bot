@echo off
rem Local stock enquiry page: http://127.0.0.1:8095  (this computer only; close the window to stop)
cd /d "%~dp0"
call services\php.bat || (echo PHP 8.2 or newer not found - see services\php.bat & pause & exit /b 1)
echo Stock enquiry prototype: http://127.0.0.1:8095
"%PHP%" %PHPARGS% -S 127.0.0.1:8095 -t public
