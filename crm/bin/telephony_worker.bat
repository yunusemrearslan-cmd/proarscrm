@echo off
REM Proars CRM - Santral olay iscisi (Windows Gorev Zamanlayici icin)
REM Elle calistirma: crm\bin\telephony_worker.bat
setlocal
set "CRM_DB_NAME=proars_crm"
cd /d "%~dp0..\.."
if not exist "crm\logs" mkdir "crm\logs"
set "PHP_EXE=C:\xampp\php\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php"
"%PHP_EXE%" "crm\bin\telephony_worker.php" --interval=3 >> "crm\logs\telephony_worker.log" 2>&1
