# Background Jobs and `bin/run_job.php`

`bin/run_job.php` is the shared CLI wrapper for Proars CRM scheduled jobs. It lives in this repository and is not intended to be deploy-only.

## Repository and deploy layout

| Item | Path |
|---|---|
| Source of truth | `bin/run_job.php` in the repository root |
| Local deploy copy | `<deploy_root>\bin\run_job.php` |
| Deploy CRM application | `<deploy_root>\crm\` |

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
mkdir -p <deploy_root>/bin
cp bin/run_job.php <deploy_root>/bin/run_job.php
cmp -s bin/run_job.php <deploy_root>/bin/run_job.php && echo "run_job.php in sync"
```

**PowerShell**

```powershell
New-Item -ItemType Directory -Force <deploy_root>\bin | Out-Null
Copy-Item bin\run_job.php <deploy_root>\bin\run_job.php -Force
```

Check the deployed file:

```bash
<php_path> -l <deploy_root>/bin/run_job.php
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

Example on this deployment:

```bash
C:\tools\php83\php.exe "C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" email_sync
```

The wrapper prints the job output and exits with the job script's exit code. With no valid job key it prints usage and exits with code 1.

## Windows Task Scheduler example

For the automatic mail sync task used on this deployment:

| Setting | Value |
|---|---|
| Task name | Trigger | Program | Arguments | Start in | Run whether the user is signed in or not |
|---|---|---|---|---|---|
| `Proars CRM Email Sync` | Every 5 minutes | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" email_sync` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM SLA Escalations` | Every 15 minutes | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" sla_escalations` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM Activity Reminders` | Every 15 minutes | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" activity_reminders` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM Mail Fetch` | Every 10 minutes | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" mail_fetch` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM Three-Way Match` | Every 30 minutes | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" three_way_match` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM Duplicate Invoice Check` | Daily 03:00 | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" duplicate_invoice_check` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |
| `Proars CRM Daily Backup` | Daily 02:30 | `C:\tools\php83\php.exe` | `"C:\Users\yunemar\Documents\Proars CRM\bin\run_job.php" daily_backup` | `C:\Users\yunemar\Documents\Proars CRM` | Yes (S4U logon type, no stored password) |

All tasks use an S4U principal so they run while the Windows user is signed out. S4U does not store a password; the tasks have access to local resources. The repository helper `Windows_Scheduler_Setup.bat` creates or updates **one** task at a time using the current `CRM_JOB_KEY` value. Run it once for each task you want to schedule. Use `--dry-run` to check paths and print the command without changing any task:

```cmd
Windows_Scheduler_Setup.bat
Windows_Scheduler_Setup.bat --dry-run
```

It accepts optional environment overrides: `CRM_PHP`, `CRM_DEPLOY_ROOT`, `CRM_TASK_NAME`, `CRM_JOB_KEY`, `CRM_SCHEDULE_MINUTES`, `CRM_SCHEDULE_TIME`, and `CRM_RUN_USER`.

Equivalent manual command (`/NP` sets the S4U logon type so all tasks also run while the user is signed out):

```cmd
schtasks /Create /TN "Proars CRM Email Sync" /SC MINUTE /MO 5 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" email_sync" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM SLA Escalations" /SC MINUTE /MO 15 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" sla_escalations" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Activity Reminders" /SC MINUTE /MO 15 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" activity_reminders" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Mail Fetch" /SC MINUTE /MO 10 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" mail_fetch" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Three-Way Match" /SC MINUTE /MO 30 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" three_way_match" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Duplicate Invoice Check" /SC DAILY /ST 03:00 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" duplicate_invoice_check" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Daily Backup" /SC DAILY /ST 02:30 /TR "\"C:\\tools\\php83\\php.exe\" \"C:\\Users\\yunemar\\Documents\\Proars CRM\\bin\\run_job.php\" daily_backup" /RU "%USERNAME%" /NP /F
```

Run them immediately:

```cmd
schtasks /Run /TN "Proars CRM Email Sync"
schtasks /Run /TN "Proars CRM SLA Escalations"
schtasks /Run /TN "Proars CRM Activity Reminders"
schtasks /Run /TN "Proars CRM Mail Fetch"
schtasks /Run /TN "Proars CRM Three-Way Match"
schtasks /Run /TN "Proars CRM Duplicate Invoice Check"
schtasks /Run /TN "Proars CRM Daily Backup"
```

Verify the last run for any task:

```powershell
Get-ScheduledTask -TaskName 'Proars CRM Email Sync' | Select-Object TaskName, State, @{n='LogonType';e={$_.Principal.LogonType}}, @{n='UserId';e={$_.Principal.UserId}}
Get-ScheduledTaskInfo -TaskName 'Proars CRM Email Sync'
```

`LogonType` must show `S4U`. That means the task runs while the user is signed out.

Then check `<deploy_root>/crm/storage/job_status/<job_key>.json` for `"status": "success"` and `"exit_code": 0`.

For example, to check the email sync:

```powershell
Get-Content "<deploy_root>\crm\storage\job_status\email_sync.json"
```

The email sync only processes accounts whose `last_checked_at` is older than their `sync_interval_minutes`; manual sync from the mail client forces a check.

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
