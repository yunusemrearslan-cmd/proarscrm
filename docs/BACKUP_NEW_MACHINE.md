# Backup on a New Machine

This guide sets up the backups and the restore drill on a new Windows machine.
Follow the steps in order.

The `proars_backup` user and its grants are in
[docs/backup-db-user-setup.md](backup-db-user-setup.md). This guide does not
repeat the grant statements. Read that document before step 3.

## 1. What runs

| Job | File | When |
|---|---|---|
| Database backup with an off-PC copy | `bin/daily_backup.php` | Every day, 02:30 |
| Database and file archive (zip) | `tools/backup/crm_backup.ps1` | Manually, or add a task |
| Restore drill | `tools/backup/restore_drill_weekly.ps1` | Every Monday, 03:30 |

The daily job restores the dump into a temporary database and checks the core
tables. A failed check stops the job.

## 2. Before you start

- Windows with PowerShell 5.1 or later.
- MySQL or MariaDB on port 3307.
- PHP 8.3 at `C:\tools\php83\php.exe`. Change the path in the task if PHP is elsewhere.
- The repository in place, for example `C:\Users\yunemar\Documents\Proars CRM`.
- An empty `C:\Users\yunemar\.proars` folder for the identity files.
- The `C:\Users\yunemar\logs` folder. The scripts write logs there.

## 3. Database users

Two users are needed:

1. `proars_app` — the application user. It runs the drill, because the drill
   creates a temporary database.
2. `proars_backup` — a read-only user for the zip backup.

Create both users with the steps in
[docs/backup-db-user-setup.md](backup-db-user-setup.md).
The backup user must never get write rights.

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

The scripts read credentials from `.cnf` files. No password is stored in the
scripts.

### `crm-app.cnf`

This file belongs to `proars_app`. The helper reads the password from
`crm/config/local.php`:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools\common\make_db_cnf.ps1 -LocalPhp crm\config\local.php
```

The output is `C:\Users\yunemar\.proars\crm-app.cnf`. The helper sets the
permissions to your user and SYSTEM only.

### `db-backup.cnf`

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

## 6. Second copy of the archive

The zip backup copies each archive to a second folder. Set the folder in the
first line of `C:\Users\yunemar\.proars\offsite.txt`.

The folder must not be on drive C:. The script stops if it is, because a copy
on the same disk does not survive a disk failure.

If no folder is set, the script logs a warning and keeps the local copy only.
See [docs/BACKUP_OFFSITE_WARNING.md](BACKUP_OFFSITE_WARNING.md).

These variables change the default paths:

| Variable | Effect |
|---|---|
| `PROARS_DB_CNF` | Path to the backup identity file |
| `PROARS_OFFSITE_DIR` | Second copy folder |

## 7. Check the connections

```powershell
& 'C:\xampp\mysql\bin\mysql.exe' --defaults-extra-file='C:\Users\yunemar\.proars\crm-app.cnf' -e 'SELECT COUNT(*) FROM proars_crm.users'
& 'C:\xampp\mysql\bin\mysql.exe' --defaults-extra-file='C:\Users\yunemar\.proars\db-backup.cnf' -e 'SELECT COUNT(*) FROM proars_crm.users'
```

Both commands must return a number. `Access denied` means a wrong password or a
missing grant.

## 8. Run each job once

Run the jobs by hand and read the log lines before you add the tasks.

```powershell
C:\tools\php83\php.exe bin\daily_backup.php
powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\crm_backup.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File tools\backup\restore_drill_weekly.ps1
```

A good run writes these lines:

- `[OK] Yedek alindi` and `[OK] Ikinci konuma kopyalandi` in `C:\Users\yunemar\logs\crm_backup.log`
- `[OK] geri yukleme testi gecti` in `C:\Users\yunemar\logs\restore_drill.log`, with table, view and row counts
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
| `C:\Users\yunemar\logs\` | Logs for the zip backup, drill, health check and watchdog |
| `crm/backup/` | Local database dumps from the daily job |
| `C:\Users\yunemar\backups\crm_daily` | Zip archives, last 14 |
| `OneDrive\Proars CRM Backups` | Encrypted daily copies, last 30 |

## 11. If a job fails

| Message | Cause | Fix |
|---|---|---|
| `Kimlik dosyasi bulunamadi: ...` | The `.cnf` file is missing | Write the file, see step 5 |
| `mysqldump hata verdi ...` | Wrong user, password or grant | Run the test in step 7 |
| `Dosya kopyasi basarisiz (robocopy kod ...)` | A locked file or a missing source | Check `C:\xampp\htdocs\crm` and rerun |
| `Ikinci konum tanimli degil` | `offsite.txt` is empty | Set the path, see step 6 |
| `Ikinci konum C: uzerinde` | The second copy is on drive C: | Use another disk or a network share |

## 12. Related documents

- [docs/backup-db-user-setup.md](backup-db-user-setup.md) — database users and grants
- [docs/BACKUP_OFFSITE_WARNING.md](BACKUP_OFFSITE_WARNING.md) — open risk on the second copy
- [docs/BACKGROUND_JOBS.md](BACKGROUND_JOBS.md) — scheduled jobs and their status
