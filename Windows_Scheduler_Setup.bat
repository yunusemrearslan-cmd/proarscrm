@echo off
setlocal EnableExtensions

:: Proars CRM - Windows Task Scheduler setup for scheduled jobs
:: Creates or updates a scheduled task using the local PHP and deploy paths.
:: The task uses the S4U logon type (no stored password),
:: so it also runs while the user is signed out. Run from an elevated Command Prompt.
::
:: Optional overrides (environment variables):
::   CRM_PHP, CRM_DEPLOY_ROOT, CRM_TASK_NAME, CRM_JOB_KEY, CRM_SCHEDULE_MINUTES, CRM_SCHEDULE_TIME, CRM_RUN_USER
::
:: Dry run (checks paths and prints the command without changing the task):
::   Windows_Scheduler_Setup.bat --dry-run
::
:: Details: docs\BACKGROUND_JOBS.md

if not defined CRM_PHP set "CRM_PHP=C:\tools\php83\php.exe"
if not defined CRM_DEPLOY_ROOT set "CRM_DEPLOY_ROOT=C:\Users\yunemar\Documents\Proars CRM"
if not defined CRM_TASK_NAME set "CRM_TASK_NAME=Proars CRM Email Sync"
if not defined CRM_JOB_KEY set "CRM_JOB_KEY=email_sync"
if not defined CRM_SCHEDULE_MINUTES set "CRM_SCHEDULE_MINUTES=5"
if not defined CRM_SCHEDULE_TIME set "CRM_SCHEDULE_TIME="
if not defined CRM_RUN_USER set "CRM_RUN_USER=%USERNAME%"

:: Determine if this is a daily task
set "IS_DAILY=0"
if /I "%CRM_JOB_KEY%"=="daily_backup" set "IS_DAILY=1"
if /I "%CRM_JOB_KEY%"=="duplicate_invoice_check" set "IS_DAILY=1"

:: Default daily schedule time per job key (overridable via CRM_SCHEDULE_TIME)
if "%IS_DAILY%"=="1" if "%CRM_SCHEDULE_TIME%"=="" if /I "%CRM_JOB_KEY%"=="daily_backup" set "CRM_SCHEDULE_TIME=02:30"
if "%IS_DAILY%"=="1" if "%CRM_SCHEDULE_TIME%"=="" if /I "%CRM_JOB_KEY%"=="duplicate_invoice_check" set "CRM_SCHEDULE_TIME=03:00"

set "CRM_WRAPPER=%CRM_DEPLOY_ROOT%\bin\run_job.php"
set "CRM_APP=%CRM_DEPLOY_ROOT%\crm\config\app.php"
set "CRM_STATUS=%CRM_DEPLOY_ROOT%\crm\storage\job_status\%CRM_JOB_KEY%.json"
set "DRY_RUN=0"
if /I "%~1"=="--dry-run" set "DRY_RUN=1"

echo Proars CRM Task Scheduler setup
echo.
echo Task:        %CRM_TASK_NAME%
if "%IS_DAILY%"=="1" (
    echo Schedule:    Daily at %CRM_SCHEDULE_TIME%
) else (
    echo Schedule:    Every %CRM_SCHEDULE_MINUTES% minutes
)
echo PHP:         %CRM_PHP%
echo Deploy root: %CRM_DEPLOY_ROOT%
echo Wrapper:     %CRM_WRAPPER%
echo Job key:     %CRM_JOB_KEY%
echo Run as:      %COMPUTERNAME%\%CRM_RUN_USER% (S4U, runs while signed out, no stored password)
echo.

if not exist "%CRM_PHP%" (
    echo [ERROR] PHP not found: %CRM_PHP%
    echo Set CRM_PHP to your PHP executable path.
    exit /b 1
)
if not exist "%CRM_WRAPPER%" (
    echo [ERROR] Job wrapper not found: %CRM_WRAPPER%
    echo Copy bin\run_job.php from the repository to %CRM_DEPLOY_ROOT%\bin\run_job.php
    exit /b 1
)
if not exist "%CRM_APP%" (
    echo [ERROR] CRM config not found: %CRM_APP%
    echo Set CRM_DEPLOY_ROOT to the deploy root that contains crm\ and bin\
    exit /b 1
)

:: Quotes inside /TR are escaped for schtasks.
set "TASK_CMD=\"%CRM_PHP%\" \"%CRM_WRAPPER%\" %CRM_JOB_KEY%"

echo Command:
echo   "%CRM_PHP%" "%CRM_WRAPPER%" %CRM_JOB_KEY%
echo.

if "%DRY_RUN%"=="1" (
    if "%IS_DAILY%"=="1" (
        echo [DRY RUN] schtasks /Create /TN "%CRM_TASK_NAME%" /SC DAILY /ST %CRM_SCHEDULE_TIME% /TR "%TASK_CMD%" /RU "%CRM_RUN_USER%" /NP /F
    ) else (
        echo [DRY RUN] schtasks /Create /TN "%CRM_TASK_NAME%" /SC MINUTE /MO %CRM_SCHEDULE_MINUTES% /TR "%TASK_CMD%" /RU "%CRM_RUN_USER%" /NP /F
    )
    echo [DRY RUN] No scheduled task was changed.
    exit /b 0
)

if "%IS_DAILY%"=="1" (
    schtasks /Create /TN "%CRM_TASK_NAME%" /SC DAILY /ST %CRM_SCHEDULE_TIME% /TR "%TASK_CMD%" /RU "%CRM_RUN_USER%" /NP /F
) else (
    schtasks /Create /TN "%CRM_TASK_NAME%" /SC MINUTE /MO %CRM_SCHEDULE_MINUTES% /TR "%TASK_CMD%" /RU "%CRM_RUN_USER%" /NP /F
)
if errorlevel 1 (
    echo.
    echo [ERROR] Task could not be created.
    exit /b 1
)

echo.
echo Task created/updated: %CRM_TASK_NAME%
echo Run whether user is signed in or not: Yes (S4U)
echo.
echo Manual run:
echo   schtasks /Run /TN "%CRM_TASK_NAME%"
echo Status file:
echo   %CRM_STATUS%
echo.
echo Verify:
echo   schtasks /Query /TN "%CRM_TASK_NAME%" /V /FO LIST
echo   powershell -NoProfile -Command "Get-ScheduledTaskInfo -TaskName '%CRM_TASK_NAME%'"
echo.
echo See docs\BACKGROUND_JOBS.md for details.
exit /b 0
