# Backup on a New Machine

This guide sets up the backups and the restore drill on a new Windows machine.
Follow the steps in order.

The database users and their grants are in
[docs/backup-db-user-setup.md](backup-db-user-setup.md). This guide does not
repeat the grant statements. Read that document before step 3. Its
`proars_backup` part is legacy: only the removed `crm_backup.ps1` used that user.
The single daily backup job is `bin/daily_backup.php`.

## 1. What runs

| Job | File | When |
|---|---|---|
| Database dump and file archive, both with an off-PC copy | `bin/daily_backup.php` | Every day, 02:30 |
| Restore drill | `tools/backup/restore_drill_weekly.ps1` | Every Monday, 03:30 |

The daily job restores the dump into a temporary database and checks the core
tables. A failed check stops the job.

The same job archives the application files to
`crm/backup/proars_crm_files_<stamp>.zip` and writes an encrypted copy of that
archive next to the dump copy in the off-PC folder. The archive skips
`crm/backup`, `crm/logs`, `crm/tmp`, `crm/storage/tmp` and `.git`. Set
`PROARS_BACKUP_FILES` to archive a different folder; the default is the deployed
copy at `C:\Users\yunemar\Documents\Proars CRM`.

## 2. Before you start

- Windows with PowerShell 5.1 or later.
- MySQL or MariaDB on port 3307.
- PHP 8.3 at `C:\tools\php83\php.exe`. Change the path in the task if PHP is elsewhere.
- The repository in place, for example `C:\Users\yunemar\Documents\Proars CRM`.
- The `C:\Users\yunemar\.proars` folder for `crm-app.cnf` and `offsite.txt`.
- The `C:\Users\yunemar\logs` folder. The drill, health check and watchdog write
  logs there.

## 3. Database users

`proars_app` — the application user. `bin/daily_backup.php` and the drill use
it. The drill needs extra rights because it creates a temporary database.

Create the user with the steps in
[docs/backup-db-user-setup.md](backup-db-user-setup.md).

`crm_backup.ps1` was removed on 2026-12-26. The single daily backup
job is `bin/daily_backup.php`. The `proars_backup` user and the `db-backup.cnf`
file are no longer needed on a new machine. If they already exist here, keep them.

## 4. Application settings

Copy `crm/config/local.example.php` to `crm/config/local.php` and fill in the
database values:

```php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);
define('DB_NAME', 'proars_crm');
define('DB_USER', 'proars_app');
define('DB_PASS', 'your-password');
```

Do not commit this file. Git ignores it.

The daily job also needs the encryption key in `crm/config/secrets.php`.
Create it from `crm/config/secrets.example.php`.

## 5. Identity files

The drill and the health check read credentials from `.cnf` files. No password
is stored in the scripts.

### `crm-app.cnf`

This file belongs to `proars_app`. The helper reads the password from
`crm/config/local.php`:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools\common\make_db_cnf.ps1 -LocalPhp crm\config\local.php
```

The output is `C:\Users\yunemar\.proars\crm-app.cnf`. The helper sets the
permissions to your user and SYSTEM only.

### `db-backup.cnf` (legacy, optional)

Only the removed `crm_backup.ps1` read this file. The single daily backup job
is `bin/daily_backup.php`. Write it only if you still need the read-only user.

Write this file by hand at `C:\Users\yunemar\.proars\db-backup.cnf`:

```ini
[client]
host=127.0.0.1
port=3307
user=proars_backup
password=YOUR-BACKUP-PASSWORD
```

Quote the password if it contains `#`: `password="abc#123"`.
End the file with a new line. Keep it outside the repository.

Restrict the permissions:

```powershell
icacls 'C:\Users\yunemar\.proars\db-backup.cnf' /inheritance:r
icacls 'C:\Users\yunemar\.proars\db-backup.cnf' /grant 'SYSTEM:F' 'yunemar:R'
```

## 6. Second copy of the dump and the archive

The daily job writes an encrypted copy of the dump and of the file archive to
the OneDrive folder `Proars CRM Backups`. It checks the SHA-256 hash of each
copy and stops on a mismatch. It keeps 30 days of copies.

The folder is `%OneDrive%\Proars CRM Backups`. When `OneDrive` is not set, the
job uses `%USERPROFILE%\OneDrive\Proars CRM Backups`.

One variable changes a default path:

| Variable | Effect |
|---|---|
| `PROARS_BACKUP_FILES` | Folder to archive (default `C:\Users\yunemar\Documents\Proars CRM`) |
| `PROARS_OFFSITE_DIR` | Second copy folder; overrides `offsite.txt` |

If the first line of `C:\Users\yunemar\.proars\offsite.txt` holds a folder on
another disk or a network share, the job also copies both `.enc` files there and
checks their hashes. It stops if a copy fails. A path on drive C: is skipped with
a warning, because it does not survive a disk failure.

See [docs/BACKUP_OFFSITE_WARNING.md](BACKUP_OFFSITE_WARNING.md).

## 7. Check the connections

```powershell
& 'C:\xampp\mysql\bin\mysql.exe' --defaults-extra-file='C:\Users\yunemar\.proars\crm-app.cnf' -e 'SELECT COUNT(*) FROM proars_crm.users'
& 'C:\xampp\mysql\bin\mysql.exe' --defaults-extra-file='C:\Users\yunemar\.proars\db-backup.cnf' -e 'SELECT COUNT(*) FROM proars_crm.users'
```

Both commands must return a number. `Access denied` means a wrong password or a
missing grant. The second command needs the legacy `db-backup.cnf`.

## 8. Run each job once

Run the jobs by hand and read the log lines before you add the tasks.

```powershell
C:\tools\php83\php.exe bin\daily_backup.php
powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\restore_drill_weekly.ps1
```

A good run writes these lines:

- `[OK] geri yukleme testi gecti` in `C:\Users\yunemar\logs\restore_drill.log`, with table, view and row counts
- `File archive written` and `Off-PC file archive verified` in `crm/backup/backup.log`
- a status message with no error in the output of `bin/daily_backup.php`

## 9. Schedule the tasks

Run the installers from an administrator PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_task.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_watchdog_task.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File tools\health\install_telephony_health_task.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\install_drill_task.ps1
```

They set these schedules: health check at start-up, watchdog every day at 08:00,
telephony check every 15 minutes, drill every Monday at 03:30.

The daily backup has no installer. Register it once:

```powershell
$action  = New-ScheduledTaskAction -Execute 'C:\tools\php83\php.exe' `
           -Argument '"C:\Users\yunemar\Documents\Proars CRM\bin\daily_backup.php"' `
           -WorkingDirectory 'C:\Users\yunemar\Documents\Proars CRM'
$trigger = New-ScheduledTaskTrigger -Daily -At '02:30'
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName 'Proars CRM Daily Backup' -Action $action -Trigger $trigger `
    -Principal $principal -Description 'Proars CRM gunluk veritabani yedegi' -Force
```

## 10. Where to look

| Path | Content |
|---|---|
| `crm/backup/backup.log` | Log of the daily job |
| `crm/backup/` | Local dumps and file archives from the daily job, last 14 |
| `C:\Users\yunemar\logs\` | Logs for the drill, health check and watchdog |
| `OneDrive\Proars CRM Backups` | Encrypted daily copies (dump and file archive), last 30 |
| Folder in `offsite.txt` | The same encrypted copies, when the path is not on drive C: |

## 11. If a job fails

| Message | Cause | Fix |
|---|---|---|
| `mysqldump failed (exit ...)` | Wrong user, password or grant | Run the app test in step 7 |
| `Restore test failed: ...` | The dump cannot be restored | Read the message and check the tables |
| `File archive failed: ...` | The source folder is missing or locked | Check `PROARS_BACKUP_FILES` and rerun |
| `encryption_key is missing` | `crm/config/secrets.php` has no key | Create the file from the example |
| `Cannot create off-PC backup folder` | OneDrive is not set up | Start OneDrive, or set `OneDrive` |
| `Second copy failed: ...` | The disk or share is full, missing or read-only | Free space, plug the disk, or clear `offsite.txt` |

## 12. Related documents

- [docs/backup-db-user-setup.md](backup-db-user-setup.md) — database users and grants
- [docs/BACKUP_OFFSITE_WARNING.md](BACKUP_OFFSITE_WARNING.md) — open risk on the second copy
- [docs/BACKGROUND_JOBS.md](BACKGROUND_JOBS.md) — scheduled jobs and their status
