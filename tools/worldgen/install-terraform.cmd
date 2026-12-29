@echo off
setlocal
cd /d "%~dp0" || exit /b 1
set "PHPRC="
"bin\php\php.exe" terraform-setup\install.php
if errorlevel 1 (
	pause
	exit /b 1
)
echo Start the server with start.cmd.
pause
