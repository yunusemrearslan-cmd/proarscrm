# Off-PC backup decrypt helper

`bin/offpc_restore.php` decrypts the off-PC backup copies into plain files.
It does not connect to the database and does not replace the weekly restore
drill in `bin/restore_drill.php`.

## Supported formats

| Input | Format | Output |
|---|---|---|
| `proars_crm_<stamp>.sql.gz.enc` | `PROARSBAK1`: gzip + AES-256-GCM | `proars_crm_<stamp>.sql` |
| `proars_crm_files_<stamp>.zip.enc` | `PROARSBAK2`: chunked AES-256-GCM | `proars_crm_files_<stamp>.zip` |

The output name is derived from the input name. `.sql.gz.enc` becomes `.sql`,
and `.zip.enc` becomes `.zip`. By default the output is written next to the
input file. Use `--out-dir=DIR` to write to another folder.

## Usage

```powershell
# Use the newest copies in the off-PC folder
C:\tools\php83\php.exe bin\offpc_restore.php

# Decrypt specific copies into an output folder
C:\tools\php83\php.exe bin\offpc_restore.php --dump="D:\offsite\proars_crm_2026-12-30_023001.sql.gz.enc" --archive="D:\offsite\proars_crm_files_2026-12-30_023001.zip.enc" --out-dir="C:\temp\restore"

# Use an explicit key instead of ENCRYPTION_KEY or crm/config/secrets.php
C:\tools\php83\php.exe bin\offpc_restore.php --key="your-key" D:\offsite
```

Without file arguments, the script reads `PROARS_OFFSITE_DIR` or the first line
of `C:\Users\yunemar\.proars\offsite.txt`, then picks the newest encrypted dump
and file archive. `PROARS_RESTORE_DRILL_DUMP` and
`PROARS_RESTORE_DRILL_ARCHIVE` can override the input paths.

The encryption key comes from `--key`, then `ENCRYPTION_KEY`, then
`crm/config/secrets.php` through `appSecret('encryption_key', '')`.

## Errors and cleanup

- A missing input file, wrong output path, bad header, wrong key, damaged
  ciphertext, invalid gzip, or invalid archive returns a nonzero exit code and
  writes the reason to stderr.
- A partial output file is removed after a failure.
- The script refuses to write over its own input file.

The weekly job uses `bin/restore_drill.php` to decrypt, restore into a scratch
database and folder, verify the result, and remove the scratch targets. Use
this helper when you only need plain `.sql` and `.zip` files for manual checks.
