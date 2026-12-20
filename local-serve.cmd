@echo off
REM ============================================================
REM  Proars CRM - Yerel gelistirme sunucusu (PHP 8.2)
REM  XAMPP'in PHP 8.0 kurulumuna ve php.ini'sine dokunmaz.
REM  Kullanim:  local-serve.cmd [port]      (varsayilan 8001)
REM ============================================================
setlocal

set "ROOT=%~dp0"
set "PHP=%ROOT%.localphp\php82\php.exe"
set "PORT=%~1"
if "%PORT%"=="" set "PORT=8001"

if not exist "%PHP%" (
    echo [HATA] PHP 8.2 bulunamadi: %PHP%
    echo        Kurulum icin LOCAL_KURULUM.md "PHP 8.1+ yerel calisma" bolumune bakin.
    exit /b 1
)

echo PHP  : %PHP%
"%PHP%" -v | findstr /b "PHP"
echo Adres: http://127.0.0.1:%PORT%/crm/
echo Durdurmak icin Ctrl+C
echo.

"%PHP%" -c "%ROOT%.localphp\php82\php.ini" -S 127.0.0.1:%PORT% -t "%ROOT%"
