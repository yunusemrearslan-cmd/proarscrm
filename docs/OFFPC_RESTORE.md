# Off-PC Backup Restore

This document explains how to restore a database from the off-PC (OneDrive) encrypted backup.

## Overview

The daily backup (`bin/daily_backup.php`) creates an encrypted, compressed copy of the
database and stores it in the OneDrive folder (`Proars CRM Backups`). The
`bin/offpc_restore.php` script reverses this process: it locates the encrypted
backup, decrypts it, decompresses it, and restores it into a temporary (or named)
database.

## Prerequisites

- PHP CLI with the required extensions (PDO, openssl, zlib).
- MySQL/MariaDB client (`mysql`) on PATH or in a standard location.
- Access to the OneDrive folder containing the encrypted backups.
- The app encryption key in `crm/config/secrets.php`.

## Usage

### List available backups

```bash
php bin/offpc_restore.php --list
```

### Restore the newest backup into a temporary database (verify only)

```bash
php bin/offpc_restore.php
```

This creates a temporary database, restores the dump, checks that core tables
(`users`, `quotes`, `customers`) exist, and then drops the temporary database.
Use this to verify that a backup is valid.

### Restore a specific backup file

```bash
php bin/offpc_restore.php --file=proars_crm_2026-01-01_023001.sql.gz.enc
```

### Restore into a named target database

```bash
php bin/offpc_restore.php --target=proars_crm_restored
```

This drops the target database if it exists, recreates it, and restores the dump.
Use this when you need to recover data from a backup.

**Warning:** The `--target` option drops the existing database. Use with care.

## How it works

1. **Locate** — Finds `.sql.gz.enc` files in the OneDrive `Proars CRM Backups` folder.
2. **Select** — Uses the newest file (or the one specified with `--file`).
3. **Decrypt** — Reads the `PROARSBAK1` header, extracts the IV and tag, and
   decrypts the payload with AES-256-GCM using the SHA-256 hash of the app
   encryption key.
4. **Decompress** — Decompresses the gzip payload.
5. **Restore** — Writes the SQL to a temp file and runs `mysql` to restore it.
6. **Verify** — Checks that the restored database has tables and core tables.
7. **Cleanup** — Drops the temporary database (unless `--target` is used).

## Troubleshooting

- **"Off-PC backup folder not found"** — Check that OneDrive is synced and the
  folder `Proars CRM Backups` exists.
- **"Decryption failed"** — The encryption key in `config/secrets.php` may not
  match the key used to create the backup.
- **"mysql client binary was not found"** — Install MySQL/MariaDB client tools
  or set the binary path.
- **"Restore failed"** — The SQL dump may be corrupted. Try an older backup.