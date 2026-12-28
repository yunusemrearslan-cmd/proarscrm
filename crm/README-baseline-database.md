# Baseline Database Creation Process

## Overview
This document describes the process for creating and configuring the baseline database used by the regression test runner. The baseline ensures consistent test environments across all runs.

## Database Configuration

### Collation Settings
- **Default collation**: `utf8mb4_unicode_ci`
- **Set during database creation**: `CREATE DATABASE IF NOT EXISTS proars_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
- **Purpose**: Ensures consistent string sorting and comparison across all tables
- **Troubleshooting**: If tests exhibit character comparison issues, verify all tables use this collation

### Required SQL Modes
- **NO_AUTO_VALUE_ON_ZERO**: Prevents automatic assignment of 0 as auto-increment value
- **STRICT_TRANS_TABLES**: Enforces strict data validation on inserts/updates
- **SETTING**: Applied by the shell test runner when it creates the template QA database.
- **Troubleshooting**: If INSERT operations fail with "invalid default value", check SQL mode is enabled

## Setup Steps

### 1. Create QA Database
```sql
CREATE DATABASE IF NOT EXISTS proars_crm 
  CHARACTER SET utf8mb4 
  COLLATE utf8mb4_unicode_ci;

GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'localhost';
FLUSH PRIVILEGES;
```

### 2. Import Baseline Schema
```bash
mysql -h 127.0.0.1 -P 3307 -u root -proot proars_crm < crm/sql/proars_crm_baseline.sql
```

### 3. Run Migrations (not needed for the regression baseline)

The baseline dump (`crm/sql/proars_crm_baseline.sql`) already includes the migrated schema.
Run migrations only when you build a database from `crm/sql/proars_crm_schema_fresh.sql` instead.

### 4. Verify Database State
Run the verification query from `scripts/check_schema_counts.php`:
- Expected base tables: 106
- Expected views: 11
- Expected soft-delete columns: 4 (on customers, orders, tickets, calls)

## Troubleshooting Common Issues

### 1. "Access denied" errors
- **Cause**: Incorrect credentials in env vars
- **Solution**: Verify `CRM_DB_USER` and `CRM_DB_PASS` in `.env` or local.php
- **Check**: `crm/config/local.php` defines `DB_PASS` and `MYSQL_ROOT_PASS`

### 2. Schema import fails
- **Cause**: Missing `DEFINER` stripping or file corruption
- **Solution**: Ensure `proars_crm_schema_fresh.sql` is readable and not truncated
- **Solution**: Use `scripts/migrate_check.sh`; it strips DEFINER comments before importing the fresh schema

### 3. Migration errors
- **Cause**: Skipped migrations need manual resolution
- **Skipped migrations and reasons**:
  - `migrate_026_email_snooze.sql`: Requires specific mail configuration
- **Solution**: Remove `--skip=` flags if issues are resolved

### 4. "Table already exists" errors
- **Cause**: Running setup on database that already has data
- **Solution**: Use `DROP DATABASE IF EXISTS proars_crm; CREATE DATABASE proars_crm;` for fresh start
- **Solution**: Or let `run_regression.php` rebuild the QA database from the baseline before each test.

### 5. Character encoding issues
- **Cause**: Incorrect collation or character set mismatches
- **Solution**: Verify all tables use `utf8mb4_unicode_ci`
- **Solution**: Check `CREATE DATABASE` statement includes `CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`
- **Solution**: Ensure `proars_crm_schema_fresh.sql` does not set `SET NAMES` during import

### 6. Permission errors for proars_app
- **Cause**: Insufficient grants on the QA database
- **Solution**: Run `GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'localhost'; FLUSH PRIVILEGES;`
- **Solution**: Verify `CRM_DB_ADMIN_PASS` is set for provisioning step

## Environment Variables

| Variable | Required | Default | Description |
|----------|----------|---------|-------------|
| `CRM_DB_NAME` | Yes | `proars_crm_qa_<pid>` | QA database name (runner appends the shell PID) |
| `CRM_DB_HOST` | Yes | `127.0.0.1` | Database host |
| `CRM_DB_PORT` | Yes | `3307` | Database port |
| `CRM_DB_USER` | Yes | `proars_app` | Database user |
| `CRM_DB_PASS` | Yes | (empty) | Database password |
| `CRM_DB_ADMIN_USER` | Yes | `root` | Admin user for provisioning |
| `CRM_DB_ADMIN_PASS` | Yes | (empty) | Admin password |
| `CRM_TEST_BASE_URL` | No | (set by runner) | Set automatically by `run_regression.php`; do not pass it to the runner |

## Regression Runner Steps (internal)

The `run_regression.php` performs these steps automatically:

1. **Baseline**: Build the QA database from `crm/sql/proars_crm_baseline.sql`.
2. **Per-test reset**: Before each test, rebuild the QA database from the committed baseline.
3. **Run**: Execute the test PHP file against the QA database.
4. **Cleanup**: Drop the QA database on exit.

## Quick Start Commands

```bash
# Create and configure the database from scratch
mysql -h 127.0.0.1 -P 3307 -u root -proot -e "
  CREATE DATABASE IF NOT EXISTS proars_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'localhost';
  FLUSH PRIVILEGES;
"

# Import baseline schema
mysql -h 127.0.0.1 -P 3307 -u root -proot proars_crm < crm/sql/proars_crm_baseline.sql

# (Migrations are already applied in the baseline dump.)

# Run the regression suite
CRM_DB_NAME=proars_crm_qa \
CRM_DB_HOST=127.0.0.1 \
CRM_DB_PORT=3307 \
CRM_DB_USER=proars_app \
CRM_DB_PASS=<password> \
CRM_DB_ADMIN_USER=root \
CRM_DB_ADMIN_PASS=<admin_password> \
php crm/tests/run_regression.php
```

## Maintenance

### Adding New Tables
- Add table creation to `proars_crm_schema_fresh.sql`
- Ensure collation matches `utf8mb4_unicode_ci`
- Add migration if table requires changes after initial setup

### Updating Collation
- **Dangerous**: Changing collation on existing tables may cause data loss
- **Safe approach**: Create new database with new collation, migrate data, update all references
- **Never**: Use `ALTER TABLE ... COLLATE` on large tables without backup

## Related Files
- `crm/sql/proars_crm_schema_fresh.sql` - Fresh schema used by `scripts/migrate_check.sh` (106 base tables, 11 views after migrations)
- `crm/sql/proars_crm_baseline.sql` - Baseline dump imported before each regression test
- `scripts/regenerate_baseline.sh` - Rebuilds the baseline through the fresh schema + migration flow
- `crm/tests/run_regression.php` - PHP regression runner that resets the QA database before each test
- `crm/config/local.php` - Local development settings (DB_PASS, MYSQL_ROOT_PASS)