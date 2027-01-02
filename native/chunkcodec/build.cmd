@echo off
setlocal
rem Run in an x64 Developer Command Prompt with clang-cl and lld-link on PATH.
rem Pass the absolute path to the PHP 8.5 TS x64 VS17 development pack.
if not exist "%~1\lib\php8ts.lib" exit /b 1
set "SDK=%~1"
clang-cl -fms-compatibility-version=19.44 -fuse-ld=lld /nologo /LD /O2 /MD /std:c11 ^
 /DENABLE_INTSAFE_SIGNED_FUNCTIONS /DZTS=1 /DZEND_DEBUG=0 /DPHP_WIN32 /DZEND_WIN32 ^
 /DWIN32 /DCOMPILE_DL_CHUNKCODEC /D_USE_MATH_DEFINES ^
 /I"%SDK%\include" /I"%SDK%\include\main" /I"%SDK%\include\Zend" /I"%SDK%\include\TSRM" ^
 "%~dp0chunkcodec.c" /link "%SDK%\lib\php8ts.lib" /OUT:php_chunkcodec.dll
exit /b %errorlevel%
