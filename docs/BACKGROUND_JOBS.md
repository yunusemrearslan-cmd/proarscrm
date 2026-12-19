# Background Jobs and `bin/run_job.php`

`bin/run_job.php` is the shared CLI wrapper for Proars CRM scheduled jobs. It lives in this repository and is not intended to be deploy-only.

## Repository and deploy layout

| Item | Path |
|---|---|
| Source of truth | `bin/run_job.php` in the repository root |
| Local deploy copy | `C:\xampp\htdocs\crm\bin\run_job.php` |
| Deploy CRM application | `C:\xampp\htdocs\crm\crm\` |

The deploy root must keep `bin/` and `crm/` as siblings:

```text
<deploy_root>/
  bin/
    run_job.php
  crm/
    config/app.php
    includes/job_status.php
    storage/job_status/
    tools/
```

The wrapper resolves `../crm/config/app.php` and `../crm/includes/job_status.php` relative to its own directory. Job scripts are resolved from `<deploy_root>` using the `script` values in `crm/includes/job_status.php` (for example `crm/tools/email_sync_cron.php` and `bin/daily_backup.php`).

## Deploying the wrapper

Create the deploy `bin/` directory if it does not exist and copy the repository file:

**Git Bash**

```bash
mkdir -p /c/xampp/htdocs/crm/bin
cp bin/run_job.php /c/xampp/htdocs/crm/bin/run_job.php
cmp -s bin/run_job.php /c/xampp/htdocs/crm/bin/run_job.php && echo "run_job.php in sync"
```

**PowerShell**

```powershell
New-Item -ItemType Directory -Force C:\xampp\htdocs\crm\bin | Out-Null
Copy-Item bin\run_job.php C:\xampp\htdocs\crm\bin\run_job.php -Force
```

Check the deployed file:

```bash
/c/xampp/php/php.exe -l /c/xampp/htdocs/crm/bin/run_job.php
```

The wrapper is CLI-only; web requests return HTTP 403. It records each run in `<deploy_root>/crm/storage/job_status/<job_key>.json` unless `CRM_JOB_STATUS_DIR` is set.

## Running a job

```bash
php <deploy_root>/bin/run_job.php <job_key>
```

Job keys are defined in `crm/includes/job_status.php`:

- `activity_reminders`
- `sla_escalations`
- `mail_fetch`
- `email_sync`
- `three_way_match`
- `duplicate_invoice_check`
- `daily_backup`

Example on the local XAMPP deploy:

```bash
C:\xampp\php\php.exe "C:\xampp\htdocs\crm\bin\run_job.php" email_sync
```

The wrapper prints the job output and exits with the job script's exit code. With no valid job key it prints usage and exits with code 1.

## Windows Task Scheduler example

For the automatic mail sync task used on the local XAMPP deploy:

| Setting | Value |
|---|---|
| Task name | `Proars CRM Email Sync` |
| Trigger | Every 5 minutes |
| Program | `C:\xampp\php\php.exe` |
| Arguments | `"C:\xampp\htdocs\crm\bin\run_job.php" email_sync` |
| Start in | `C:\xampp\htdocs\crm` |

The repository helper `Windows_Scheduler_Setup.bat` creates or updates this task with the default XAMPP paths. Run it from an elevated Command Prompt. Use `--dry-run` to check the paths and print the command without changing the task:

```cmd
Windows_Scheduler_Setup.bat
Windows_Scheduler_Setup.bat --dry-run
```

It accepts optional environment overrides: `CRM_PHP`, `CRM_DEPLOY_ROOT`, `CRM_TASK_NAME`, `CRM_JOB_KEY`, and `CRM_SCHEDULE_MINUTES`.

Equivalent manual command:

```cmd
schtasks /Create /TN "Proars CRM Email Sync" /SC MINUTE /MO 5 /TR "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\crm\bin\run_job.php\" email_sync" /F
```

Run it immediately:

```cmd
schtasks /Run /TN "Proars CRM Email Sync"
```

Verify the last run:

```powershell
Get-ScheduledTask -TaskName 'Proars CRM Email Sync'
Get-ScheduledTaskInfo -TaskName 'Proars CRM Email Sync'
```

Then check `<deploy_root>/crm/storage/job_status/email_sync.json` for `"status": "success"` and `"exit_code": 0`. The automatic sync only processes accounts whose `last_checked_at` is older than their `sync_interval_minutes`; manual sync from the mail client forces a check.

Related jobs from the same table (for example `Proars CRM SLA Escalations` with key `sla_escalations` and `Proars CRM Activity Reminders` with key `activity_reminders`) use the same wrapper and job key pattern.

## Linux cron equivalent

```cron
*/5 * * * * /usr/bin/php /path/to/deploy_root/bin/run_job.php email_sync
```

## Keeping the copy reproducible

- Edit and review the wrapper in the repository at `bin/run_job.php`.
- Copy it to `<deploy_root>/bin/run_job.php` during deploy.
- Compare the files after copying with `cmp -s` (Git Bash) or `Compare-Object` (PowerShell) to confirm they match.
- Job definitions and status storage stay in `crm/includes/job_status.php` and `crm/storage/job_status/` under both the repository and deploy roots.
