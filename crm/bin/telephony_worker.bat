@echo off
REM Proars CRM - Santral olay iscisi (Windows Gorev Zamanlayici icin)
REM Elle calistirma: crm\bin\telephony_worker.bat
setlocal
cd /d "%~dp0..\.."
if not exist "crm\logs" mkdir "crm\logs"
php "crm\bin\telephony_worker.php" --interval=3 >> "crm\logs\telephony_worker.log" 2>&1
