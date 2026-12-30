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
- `mail_outbox`
- `three_way_match`
- `duplicate_invoice_check`
- `daily_backup`
- `restore_drill` (haftalık şifreli off-PC geri yükleme tatbikatı)
- `backup_files` (sanal kontrol: `crm/backup/proars_crm_*.sql` ve `proars_crm_files_*.zip` güncelliği)
- `live_scheduler`
- `live_mail_archive`
- `live_reminders`

Example on this deployment:

```bash
php "bin/run_job.php" email_sync
```

The wrapper prints the job output and exits with the job script's exit code. With no valid job key it prints usage and exits with code 1.

## Windows Task Scheduler example

For the automatic mail sync task used on this deployment:

| Setting | Value |
|---|---|
| Task name | Trigger | Program | Arguments | Start in | Run whether the user is signed in or not |
|---|---|---|---|---|---|
| `Proars CRM Email Sync` | Every 5 minutes | `<php>` | `"<repo-root>\bin\run_job.php" email_sync` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Mail Outbox` | Every 2 minutes | `<php>` | `"<repo-root>\bin\run_job.php" mail_outbox` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM SLA Escalations` | Every 15 minutes | `<php>` | `"<repo-root>\bin\run_job.php" sla_escalations` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Activity Reminders` | Every 15 minutes | `<php>` | `"<repo-root>\bin\run_job.php" activity_reminders` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Mail Fetch` | Every 10 minutes | `<php>` | `"<repo-root>\bin\run_job.php" mail_fetch` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Three-Way Match` | Every 30 minutes | `<php>` | `"<repo-root>\bin\run_job.php" three_way_match` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Duplicate Invoice Check` | Daily 03:00 | `<php>` | `"<repo-root>\bin\run_job.php" duplicate_invoice_check` | `<repo-root>` | Yes (S4U logon type, no stored password) |
| `Proars CRM Daily Backup` | Daily 02:30 | `<php>` | `"<repo-root>\bin\run_job.php" daily_backup` | `<repo-root>` | Yes (S4U logon type, no stored password) |

All tasks use an S4U principal so they run while the Windows user is signed out. S4U does not store a password; the tasks have access to local resources. The repository helper `Windows_Scheduler_Setup.bat` creates or updates **one** task at a time using the current `CRM_JOB_KEY` value. Run it once for each task you want to schedule. Use `--dry-run` to check paths and print the command without changing any task:

```cmd
Windows_Scheduler_Setup.bat
Windows_Scheduler_Setup.bat --dry-run
```

It accepts optional environment overrides: `CRM_PHP`, `CRM_DEPLOY_ROOT`, `CRM_TASK_NAME`, `CRM_JOB_KEY`, `CRM_SCHEDULE_MINUTES`, `CRM_SCHEDULE_TIME`, and `CRM_RUN_USER`.

Equivalent manual command (`/NP` sets the S4U logon type so all tasks also run while the user is signed out):

```cmd
schtasks /Create /TN "Proars CRM Email Sync" /SC MINUTE /MO 5 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" email_sync" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Mail Outbox" /SC MINUTE /MO 2 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" mail_outbox" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM SLA Escalations" /SC MINUTE /MO 15 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" sla_escalations" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Activity Reminders" /SC MINUTE /MO 15 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" activity_reminders" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Mail Fetch" /SC MINUTE /MO 10 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" mail_fetch" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Three-Way Match" /SC MINUTE /MO 30 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" three_way_match" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Duplicate Invoice Check" /SC DAILY /ST 03:00 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" duplicate_invoice_check" /RU "%USERNAME%" /NP /F
schtasks /Create /TN "Proars CRM Daily Backup" /SC DAILY /ST 02:30 /TR "\"<php>\" \"<repo-root>\bin\run_job.php\" daily_backup" /RU "%USERNAME%" /NP /F
```

Run them immediately:

```cmd
schtasks /Run /TN "Proars CRM Email Sync"
schtasks /Run /TN "Proars CRM Mail Outbox"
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

## Mail outbox job (`mail_outbox`)

Queued mail must still leave when nobody opens the CRM. The job runs
`crm/modules/email/outbox_worker.php` through the wrapper, so each run writes
`crm/storage/job_status/mail_outbox.json` and appears on the job health page.

| Setting | Value |
|---|---|
| Job key | `mail_outbox` |
| Task name | `Proars CRM Mail Outbox` |
| Schedule | Every 2 minutes |
| Run max age | 6 minutes (older runs show as delayed) |
| Timeout | 120 seconds |
| Script | `crm/modules/email/outbox_worker.php` |
| Exit code | `0` when all sends worked, `1` when at least one send failed |

The worker sends up to 100 queued mails per run (10 batches of 10). It stops
early when a batch finds nothing more to send.

Schedule it once with the helper:

```cmd
set CRM_JOB_KEY=mail_outbox
set CRM_TASK_NAME=Proars CRM Mail Outbox
set CRM_SCHEDULE_MINUTES=2
Windows_Scheduler_Setup.bat
```

Run it by hand:

```cmd
php "bin/run_job.php" mail_outbox
```

**Fallback:** opening the mail page still calls `emailProcessSendQueueOnPageLoad($pdo, 1, 5)`.
Keep this call. It sends mail between scheduled runs and covers installs where
the Task Scheduler entry is missing. Both paths claim each queue row with
`UPDATE mail_send_queue ... WHERE status = 'queued'`, so a mail is not sent twice
when the page and the job overlap.

The page path has three guards, so a slow or down SMTP server cannot hold the page:

| Guard | Value | Effect |
|---|---|---|
| Send cap | 1 mail per page load | A page never drains the queue. |
| Time budget | 5 seconds | The path stops before a new send when the budget is used, and one send is cut off by the remaining time. |
| Lock file | `proars_mail_send_queue.lock` in the temp folder | Two page loads do not send at the same time. A page that cannot take the lock skips sending. |

The SMTP connection timeout is `CRM_SMTP_TIMEOUT` (seconds, 3 to 60, default 10).
Set it in the environment of the web server and the scheduled task. Without it a
hung SMTP server can block a request for minutes.

`docs` note: if `mail_send_queue` keeps rows with `status = 'failed'`, look at
`error` in that table. The job status file shows only the counts of the last run.

## Linux cron equivalent

```cron
*/5 * * * * /usr/bin/php /path/to/deploy_root/bin/run_job.php email_sync
*/2 * * * * /usr/bin/php /path/to/deploy_root/bin/run_job.php mail_outbox
```

## Keeping the copy reproducible

- Edit and review the wrapper in the repository at `bin/run_job.php`.
- Copy it to `<deploy_root>/bin/run_job.php` during deploy.
- Compare the files after copying with `cmp -s` (Git Bash) or `Compare-Object` (PowerShell) to confirm they match.
- Job definitions and status storage stay in `crm/includes/job_status.php` and `crm/storage/job_status/` under both the repository and deploy roots.

---

## Telephony Worker (Task Scheduler)

The telephony worker listens to Asterisk AMI/ARI events and processes calls. It runs as a Windows Scheduled Task.

### Install

Run as Administrator:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File crm\bin\install_telephony_worker_task.ps1
```

### Uninstall

Run as Administrator:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File crm\bin\uninstall_telephony_worker_task.ps1
```

### Verify after install

```powershell
# Task state and logon type
Get-ScheduledTask -TaskName 'Proars CRM Telephony Worker' | Select-Object TaskName, State, @{n='LogonType';e={$_.Principal.LogonType}}

# Lock file (single process)
Get-Content '<repo-root>\crm\logs\telephony_worker.lock'

# Recent log lines
Get-Content '<repo-root>\crm\logs\telephony_worker.log' -Tail 10
```

Expected: State `Ready` or `Running`, LogonType `S4U`, lock file shows one PID, log shows start and loop lines.

### Parameters

| Parameter | Default | Description |
|---|---|---|
| `-TaskName` | `Proars CRM Telephony Worker` | Scheduled task name |
| `-PhpPath` | `$env:PROARS_PHP_EXE` or `php` from PATH | PHP binary path |
| `-CrmRoot` | `$env:PROARS_CRM_ROOT` or repository root | Deploy root |
| `-IntervalSeconds` | `3` | Poll interval (1-60) |
| `-UserId` | current user | S4U principal user |

### Notes

- The task starts 1 minute after boot (`AtStartup` with 1 min delay).
- It uses S4U logon (no stored password) and runs while the user is signed out.
- Only one instance runs at a time (`IgnoreNew`).
- On crash, it restarts after 1 minute (up to 999 times).
- Log output goes to `crm/logs/telephony_worker.log`. Repeated connection errors with the same text are logged once; a changed error text logs a new line.

### Stale Call Recovery

The worker closes stale open calls once their last start or update is older than 60 seconds. Each closed call gets a `recovered` event.

- **Asterisk calls:** recovery needs a successful AMI/ARI active-channel lookup (`listActive`). If the lookup fails, Asterisk calls stay open, because the worker cannot tell which channels are still active on the PBX.
- **Mock calls:** only calls that are still `ringing` are closed. Answered and held mock calls stay open.
- **Offline and mock mode:** recovery works without a PBX connection. `php crm/bin/telephony_worker.php --once --offline` closes stale ringing mock calls on a restored QA database. The `telephony_worker_stale_closes` regression test covers this.

### Health Check (`--health-check`)

Run the CLI health check to inspect the running worker, database and PBX connection:

```powershell
php "crm/bin/telephony_worker.php" --health-check
```

The command prints one `Uyarı: ...` line and one `Kod: <error_code>` line per issue: a free lock (worker not running), a missing or stale health record, an unreachable database, or failed AMI/ARI access. It exits `0` when healthy and `1` when any issue exists.

The worker writes its heartbeat to `crm/logs/telephony_worker_health.json` (PID, interval, database/telephony status, issues, `updated_at`). Use `--health-file=PATH` and `--lock-file=PATH` for test isolation.

**Database selection:** `--health-check` ignores an inherited `CRM_DB_NAME` and uses the live database name from `crm/config/local.php` (default `proars_crm`). `CRM_DB_HOST`, `CRM_DB_PORT`, `CRM_DB_USER`, and `CRM_DB_PASS` keep their normal environment-over-local.php precedence. QA tests override the health-check database name with `CRM_HEALTH_CHECK_DB_NAME` (for example `CRM_HEALTH_CHECK_DB_NAME=proars_crm_qa php crm/bin/telephony_worker.php --health-check`). This override applies only to the health-check database name.

**Firewall requirement:** The live server firewall still blocks ports `5038` (AMI), `8088` (ARI HTTP), and `8089` (WebSocket/WSS). Until those ports are opened or ARI and WebSocket are published through an allowed HTTPS reverse proxy on port `443`, the health check reports AMI/ARI connection failures. Port `443` is reachable, but it does not currently expose ARI or WebSocket paths.

### Scheduled Health Check

`tools/health/install_telephony_health_task.ps1` registers the `Proars CRM Santral Saglik Kontrolu` task. It runs `tools/health/telephony_health_check.ps1` every 15 minutes as SYSTEM.

The script runs `telephony_worker.php --health-check` with a load-aware timeout. The base timeout is 30 seconds; CPU and free-memory load scale it from 1x to 3x, capped at 3x by default. `PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC` changes the base, `PROARS_TELEPHONY_HEALTH_TIMEOUT_MAX_SEC` sets the upper limit, and `PROARS_TELEPHONY_HEALTH_LOAD_FACTOR` overrides the measured load factor. The script passes 5/6 of the effective timeout to the worker as `--outer-timeout`; the worker also applies the same load rule to its default outer timeout (25 seconds) when it is run directly without an explicit limit. Explicit `--outer-timeout=SN` or `PROARS_TELEPHONY_HEALTH_OUTER_TIMEOUT_SEC` values are not scaled. If the check hangs, the script stops the worker check and writes a timeout alert; the worker exits with code `124` and `Kod: health_timeout` when its own limit expires. On failure it logs to `$env:PROARS_LOG_DIR\telephony_health.log`, writes the detailed warning to `$env:PROARS_LOG_DIR\telephony_health_alert.txt`, and sends a desktop warning with `msg.exe` when desktop alerts are enabled. The alert file is removed when the check is healthy. When `PROARS_LOG_DIR` is not set, the default folder is `%USERPROFILE%\logs` on Windows or `$HOME/logs`. If the repository is under a user profile such as `C:\Users\<name>\Documents\Proars CRM`, the default stays in that visible profile's `logs` folder even when the task runs as `SYSTEM`; `PROARS_LOG_DIR` overrides it.

- Every failure, 24-hour reminder, and recovery alert calls `crm/bin/telephony_health_alert_mail.php`. It queues an email to active admin/manager users and `mail_admin_email` through `mail_outbox` (`context=telephony_health`). The SLA queue cron sends queued telephony emails. This email alert runs even when desktop alerts are disabled or `msg.exe` fails.
- The same failure does not send another alert or `FAIL` log line. Later checks update the log and the alert file with the current detail.
- When AMI/ARI connection failure is the only problem, the connection watcher sends the alert and recovery notice; the health check does not send a second alert.
- The failure signature is built from the structured `Kod:` error codes (sorted and unique), not from display text. Variable durations in timeout and age messages (for example `3012 milliseconds` or `12 sn`) therefore do not repeat the alert. Script-level failures use codes such as `php_missing`, `worker_missing`, `health_start_failed`, `health_timeout`, or `health_unclassified`.
- Alert suppression is owned by each caller (health-check state signature and 24-hour reminder, connection-watcher alerted flag, watchdog run). `crm/bin/telephony_health_alert_mail.php` always queues the alert it receives and does not keep its own dedup state.
- If the same failure lasts 24 hours since the last alert, one reminder is sent and the reminder time is reset, so repeats happen at most once every 24 hours.
- A changed failure signature sends a new warning, even during an AMI/ARI outage.
- A healthy check after a failure sends a `TOPARLANDI` message, removes the alert file, and logs the recovery.
- State is kept in `$env:PROARS_LOG_DIR\telephony_health_state.json` (failing flag, structured error-code signature, last check, last alert).
- Each run writes a heartbeat to `$env:PROARS_LOG_DIR\telephony_health_heartbeat.json` (last run time, status, exit code).
- Configuration and test overrides: `PROARS_PHP_EXE`, `PROARS_TELEPHONY_WORKER`, `PROARS_TELEPHONY_ALERT_MAILER`, `PROARS_LOG_DIR`, `PROARS_TELEPHONY_HEALTH_LOG`, `PROARS_TELEPHONY_HEALTH_ALERT`, `PROARS_TELEPHONY_HEALTH_STATE`, `PROARS_TELEPHONY_HEALTH_HEARTBEAT`, `PROARS_TELEPHONY_HEALTH_NO_MSG=1`, `PROARS_TELEPHONY_HEALTH_MSG_EXE`, and `PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC`.

The daily task watchdog (`task_watchdog.ps1`) checks the `Proars CRM Santral Saglik Kontrolu` task and the `Proars CRM Telephony Worker` task. It reports a problem when a task is missing, disabled, stopped (`Ready` worker or an unknown task state), has a non-zero result (health check), has not run within its limit, or does not point to its expected repository script (`tools/health/telephony_health_check.ps1` or `crm/bin/telephony_worker.php`). For the telephony health task it also acts as a dead-man check: it warns when the last health run is older than 45 minutes, when a scheduled next run is more than 15 minutes overdue, or when the heartbeat file is older than 45 minutes. It queues an email through `crm/bin/telephony_health_alert_mail.php` independently of the desktop, then tries the desktop message if enabled. If the queue call fails, it falls back to direct SMTP using the project SMTP setting names `smtp_host`, `smtp_port`, `smtp_username`, `smtp_password` (or `SMTP_PASSWORD`), `smtp_encryption`, `mail_from_email`, `mail_from_name`, and `mail_admin_email`. These values can be set as environment variables; missing values are read from the CRM mail settings, which also supply active admin/manager recipients when `mail_admin_email` is not set. The SMTP password resolves in the same order as the app: `SMTP_PASSWORD` env var, `crm/config/secrets.php`, then `settings.smtp_password`. If both channels fail, the watchdog logs a WARN line. `crm/bin/task_watchdog_mail_settings.php` reads the database settings for the fallback. The admin health page also shows the telephony health task as `Gecikmis` when its last run is older than 45 minutes.

The watchdog also checks the `Proars CRM Live Scheduler`, `Proars CRM Live Mail Archive`, and `Proars CRM Live Reminders` tasks (26 hour limit and non-zero result) and runs `crm/bin/job_health_alert.php`. That monitor sends one alert per incident to admin/manager recipients when a monitored live job has not run within its age limit or when the newest `crm/backup/proars_crm_*.sql` dump or `proars_crm_files_*.zip` archive is missing, empty, or older than 26 hours (`CRM_BACKUP_MAX_AGE_MINUTES` overrides the limit). It clears the alert marker after the job or backup recovers. Failures in `live_scheduler`, `live_mail_archive`, and `live_reminders` are recorded in job status and alerted on the first failed run.

Watchdog configuration and test overrides: `PROARS_PHP_EXE`, `PROARS_TELEPHONY_ALERT_MAILER`, `PROARS_LOG_DIR`, `PROARS_WATCHDOG_LOG`, `PROARS_WATCHDOG_ALERT`, `PROARS_WATCHDOG_TASKS_FILE`, `PROARS_WATCHDOG_NO_MSG=1`, `PROARS_TELEPHONY_HEALTH_HEARTBEAT`, and `PROARS_TELEPHONY_HEALTH_DEADMAN_MINUTES`.

The admin health page (`modules/admin/health.php`) shows the telephony chain: the worker heartbeat age and issues from `telephony_worker_health.json`, plus the Windows scheduled task state and last run result for both telephony tasks. Test overrides: `PROARS_HEALTH_WORKER_HEALTH_FILE` and `PROARS_HEALTH_TASK_STATE_JSON`.

### Read-Only Preflight (`telephony_preflight.php`)

`crm/bin/telephony_preflight.php` is a read-only CLI check for live PBX access. It reads the saved telephony settings and measures DNS, TCP/TLS, AMI login (only `Login` with `Events: off`), one ARI `GET` request, and WebSocket TCP/TLS reachability. It does not change any setting.

```powershell
php "crm/bin/telephony_preflight.php"
php "crm/bin/telephony_preflight.php" --json --timeout=3
php "crm/bin/telephony_preflight.php" --timeout=3 --outer-timeout=20
```

Exit code is `0` when all checks pass and `1` when any check fails. Secrets and URL user information are masked in the report. The whole command has an outer timeout (`--outer-timeout=SN` or `PROARS_TELEPHONY_PREFLIGHT_OUTER_TIMEOUT_SEC`; default is based on `--timeout`, about 34 seconds for `--timeout=3`). If it expires, the child process tree is stopped, the command writes a timeout message with `Kod: preflight_timeout`, and exits with code `124`.

### Trunk Check Script (`telephony_trunk_check.php`)

`crm/bin/telephony_trunk_check.php` is a CLI-only check for the Asterisk trunk. It reads the saved telephony settings, logs in to AMI over TCP, queries PJSIP endpoint/registration/contact data, and asks ARI for the PJSIP endpoint. Use it after the AMI/ARI access and telephony settings are ready.

Prerequisites in the CRM telephony settings:

- `provider` = `asterisk`
- `ami_host`, `ami_port`, `ami_user`, `ami_secret`
- `ari_url`, `ari_user`, `ari_secret`
- `trunk_name` (or pass `--trunk=...`)

Secrets are decrypted only for the connection. The script does not print them to the report. If a secret appears in a returned field, it is replaced with `[gizli]`.

#### Usage

```powershell
# Use trunk_name from the CRM settings
php "crm/bin/telephony_trunk_check.php"

# Override the trunk endpoint name
php "crm/bin/telephony_trunk_check.php" --trunk=proars-trunk

# Machine-readable report
php "crm/bin/telephony_trunk_check.php" --json

# Show usage
php "crm/bin/telephony_trunk_check.php" --help
```

From the repository root the path is `crm/bin/telephony_trunk_check.php`.

| Option | Description |
|---|---|
| `--trunk=ENDPOINT` | Overrides `trunk_name` from the telephony settings. The value is cleaned with `telephonyTrunkName()`. |
| `--json` | Prints the report as JSON instead of the text report. |
| `--help`, `-h` | Prints usage and exits with code 0. |

Exit code is `0` when AMI is connected, the PJSIP endpoint is found, and the ARI request succeeds. Otherwise it is `1`. Warnings can still appear when the endpoint is found but the trunk is not registered or has no contact yet.

#### Text report

The text report starts with `Proars CRM - Trunk Kontrol Raporu`. It shows the trunk name, AMI host and connection state, whether the PJSIP endpoint, outbound registration and contact were found, the ARI URL and HTTP result, and a final `Sonuç: tamam` or `Sonuç: eksik / hata` line. Registration and contact sections list any discovered names when the trunk itself is not found.

#### JSON report fields

| Field | Type | Description |
|---|---|---|
| `time` | string | Report time in ISO 8601 format. |
| `provider` | string | Telephony provider from settings (`asterisk` is required for a real check). |
| `trunk` | string | Cleaned trunk endpoint name used for the check. |
| `ami.host`, `ami.port` | string, int | AMI address used for the connection. |
| `ami.connected` | bool | `true` when AMI login succeeded. |
| `ami.error` | string or null | AMI connection or login error. |
| `ari.url` | string | ARI base URL. |
| `ari.ok` | bool | `true` when ARI returned HTTP 2xx. |
| `ari.code` | int | ARI HTTP status code, or `0` on a connection error. |
| `ari.error` | string or null | ARI request error. |
| `ari.endpoint.technology` | string | ARI endpoint technology, usually `PJSIP`. |
| `ari.endpoint.resource` | string | ARI endpoint resource (the trunk name). |
| `ari.endpoint.state` | string | ARI endpoint state, for example `online`. |
| `ari.endpoint.channel_ids` | array | Active channel IDs reported by ARI. |
| `pjsip_endpoint.found` | bool | `true` when the trunk endpoint was found. |
| `pjsip_endpoint.fields` | object | Safe endpoint fields, such as `objectname`, `devicestate`, `state`, `activechannels`, `aor`, `contacts`, `transport`, `context`, `allow`, `disallow`. |
| `pjsip_registration.found` | bool | `true` when an outbound registration matches the trunk. |
| `pjsip_registration.fields` | object | Safe registration fields, such as `objectname`, `endpoint`, `status`, `serveruri`, `expiration`, `nextreg`, `transport`. |
| `pjsip_registration.discovered` | array | Names of outbound registrations seen, including non-matching ones. |
| `pjsip_contact.found` | bool | `true` when a contact matches the trunk. |
| `pjsip_contact.fields` | array | Safe contact rows, such as `objectname`, `endpointname`, `uri`, `useragent`, `status`, `qualify`, `roundtripusec`, `viaaddr`, `viaport`. |
| `pjsip_contact.discovered` | array | Names of contacts seen, including non-matching ones. |
| `errors` | array | General check errors, for example wrong provider or an AMI action failure. |

AMI checks run these actions: `PJSIPShowEndpoints`, `PJSIPShowEndpoint`, `PJSIPShowRegistrationsOutbound`, and `PJSIPShowContacts`. ARI checks `GET /ari/endpoints/PJSIP/<trunk>` with Basic auth. Fields that look like secrets (`secret`, `password`, `token`, `authorization`) are not copied into the report.

Regression checks: `php crm/tests/run_regression.php telephony_trunk_check` uses a fake AMI TCP server and a fake ARI HTTP server. `telephony_trunk_check_failure` covers AMI/ARI authentication failures, timeouts, broken JSON, and secret masking. `telephony_health_contract` covers the health output contract, alert repeat reduction, recovery notice, task watchdog checks, and load-aware timeouts. Its `hcc_run` test runner scales per-command timeouts by machine load (1x to 3x, 5-second sample cache); set `PROARS_HCC_LOAD_FACTOR` to override it in a test. `telephony_worker_db_reconnect` kills the worker database connection and checks one reconnect and one log line.
