# Regression Test Runner

Shell-based runner that rebuilds the QA database per test from a committed baseline dump.

## Run locally

```bash
# All tests
CRM_DB_ADMIN_USER=proars_app CRM_DB_ADMIN_PASS='your-pass' php crm/tests/run_regression.php

# Specific tests
php crm/tests/run_regression.php dashboard calls

# With JUnit output
CRM_JUNIT_FILE=/tmp/junit.xml php crm/tests/run_regression.php
```

## Environment variables

| Variable | Default | Description |
|---|---|---|
| `CRM_DB_HOST` | 127.0.0.1 | Database host |
| `CRM_DB_PORT` | 3307 | Database port |
| `CRM_DB_NAME` | proars_crm_qa | QA database name (PID suffix added automatically) |
| `CRM_DB_USER` | proars_app | App database user |
| `CRM_DB_PASS` | (empty) | App database password |
| `CRM_DB_ADMIN_USER` | root | Admin user for DB creation |
| `CRM_DB_ADMIN_PASS` | (empty) | Admin password |
| `CRM_MYSQL_BIN` | auto-detect | Path to mysql binary |
| `CRM_TEST_PORT` | 8099 | PHP dev server port |
| `CRM_JUNIT_FILE` | /tmp/proars_regression_junit.xml | JUnit XML output path |
| `CRM_SHARD_INDEX` | 0 | Shard index (0-based) |
| `CRM_SHARD_TOTAL` | 1 | Total shards |
| `CRM_PYTHON_BIN` | auto-detect | Python binary for fake IMAP server |

## CLI flags

| Flag | Description |
|---|---|
| `--force` | Run quarantined tests as well. Without this flag, quarantined tests are skipped. |
| `--unquarantine=<name>` | Remove a test from the quarantine list and exit. The test name is removed from `quarantine.json`. |
| `--quarantine-list` | List all test names currently in the quarantine file and exit. |
| `--changed` | Run only tests whose source files changed since the last git commit. Useful for fast CI runs after editing files. |

### Usage examples

```bash
# List quarantined tests
php crm/tests/run_regression.php --quarantine-list

# Remove a test from quarantine
php crm/tests/run_regression.php --unquarantine=calls

# Run quarantined tests too
php crm/tests/run_regression.php --force

# Run only changed tests
php crm/tests/run_regression.php --changed
```

## Sharding

```bash
# Run shard 0 of 4
CRM_SHARD_INDEX=0 CRM_SHARD_TOTAL=4 bash crm/tests/run_regression.php
```

## How it works

1. Builds a template database from `crm/sql/proars_crm_baseline.sql` once at startup.
2. For each test: copies tables from template into a fresh QA database.
3. Runs the test PHP file. Retries once on failure.
4. Cleans up databases on exit.
