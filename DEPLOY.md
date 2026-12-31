# Proars CRM - deployment notes

This file tracks machine-specific setup steps for the current Windows machine.

## Daily backup off-PC folder

The daily backup job writes the encrypted off-PC copy of the database dump to one folder only: the off-PC folder. Web files are copied with robocopy to the staging folder under C:\Users\yunemar\backups\crm_daily\.work\<stamp>\files.

The folder is chosen in this order:

1. `PROARS_OFFSITE_DIR` in the task environment or the process environment
2. the first line of `C:\Users\yunemar\.proars\offsite.txt`

A path on drive `C:` is rejected (the job fails). When no path is set at all, the off-PC copy is skipped with a warning and the job continues.

This machine does not currently have an external drive or a network share. On this machine the task is:

- Task name: `Proars CRM Daily Backup`
- Action: `C:\tools\php83\php.exe` `"C:\Users\yunemar\Documents\Proars CRM\bin\daily_backup.php"`
- Working directory: `C:\Users\yunemar\Documents\Proars CRM`
- Schedule: daily at 02:30, identity `SYSTEM`

To enable the off-PC copy on a machine with a real target, set one of these:

- `PROARS_OFFSITE_DIR=D:\Proars Backups`
- `\\server\share\proars` in `C:\Users\yunemar\.proars\offsite.txt`

The daily job still completes without the off-PC copy. It only skips the off-PC copy and logs:

`WARN: Offsite path is not set ... off-PC copy skipped.`

## Local backup verification

The daily job also verifies the local copy, restores the dump into a scratch database, and checks the core tables.

- Local logs: `crm/backup/backup.log`
- Local folder: `crm/backup`
- Off-PC copies: in the off-PC folder; last 30 days

## Shared variables

- `PROARS_BACKUP_FILES`: folder to archive, default `C:\Users\yunemar\Documents\Proars CRM`
- `PROARS_OFFSITE_DIR`: off-PC folder, overrides `offsite.txt`
- `CRM_DB_NAME`, `CRM_DB_PORT`, `CRM_DB_USER`, `CRM_DB_PASS`: QA database for test runs

## Notes

Do not commit user-machine files. `offsite.txt` lives in `~/.proars` and is not part of the repository.
