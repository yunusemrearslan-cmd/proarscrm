# Regression Test Runner

`run_regression.php` creates a temporary QA database, imports `crm/sql/proars_crm_baseline.sql`, and rebuilds the database before each test.

## Run locally

```bash
# All tests
CRM_DB_ADMIN_USER=proars_app CRM_DB_ADMIN_PASS='your-pass' php crm/tests/run_regression.php

# Specific tests
php crm/tests/run_regression.php dashboard calls

# With JUnit output
php crm/tests/run_regression.php --junit=/tmp/junit.xml
```

## Environment variables

| Variable | Default | Description |
|---|---|---|
| `CRM_DB_HOST` | 127.0.0.1 | Database host |
| `CRM_DB_PORT` | 3307 | Database port |
| `CRM_DB_NAME` | proars_crm_qa | QA database name (PID suffix added automatically) |
| `CRM_DB_USER` | proars_app | App database user |
| `CRM_DB_PASS` | (empty) | App database password |
| `CRM_DB_ADMIN_USER` | proars_app | Admin user for DB creation |
| `CRM_DB_ADMIN_PASS` | (empty) | Admin password |
| `CRM_MYSQL_BIN` | auto-detect | Path to mysql binary |
| `CRM_TEST_PORT` | 8099 | PHP dev server port |
| `CRM_JUNIT_FILE` | /tmp/proars_regression_junit.xml | JUnit XML output path |
| `CRM_TEST_COVERAGE_MIN` | 0 | Minimum pass coverage percentage |

## CLI flags

| Flag | Description |
|---|---|
| `--list` | List the selected tests without running them. |
| `--changed` | Run only tests whose source files changed since the last git commit. |
| `--timeout=N` | Per-test timeout in seconds. Default 120. A hung test is killed and marked failed. |
| `--junit=PATH` | Write JUnit XML to `PATH`. |

### Per-test timeouts

Some tests define their own timeout that overrides the default `--timeout` value.
The per-test timeout takes precedence over the default when it is larger.

| Test | Per-test timeout |
|---|---|
| `telephony_health_contract` | 600 seconds |
| `daily_backup_offsite_copy` | 420 seconds |
| `check_offsite_path` | 60 seconds |

### Usage examples

```bash
# Run only changed tests
php crm/tests/run_regression.php --changed
```

## How it works

1. Creates a per-run QA database and imports `crm/sql/proars_crm_baseline.sql`.
2. Rebuilds the QA database from the baseline before each test.
3. Runs the test PHP file.
4. Drops the QA database and writes JUnit XML on exit.
