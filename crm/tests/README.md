# Regression Test Runner

`run_regression.php` creates a temporary QA database, imports `crm/sql/proars_crm_baseline.sql`, and rebuilds the database before each test. `run_tests.sh` is the legacy shell runner that copies a template database built from the same baseline.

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
| `CRM_SHARD_INDEX` | 0 | Shard index (0-based) |
| `CRM_SHARD_TOTAL` | 1 | Total shards |
| `CRM_TEST_COVERAGE_MIN` | 0 | Minimum pass coverage percentage |
| `CRM_TEST_HISTORY_FILE` | /tmp/qa_test_history.json | Run history output path |

## CLI flags

| Flag | Description |
|---|---|
| `--list` | List the selected tests without running them. |
| `--changed` | Run only tests whose source files changed since the last git commit. |
| `--timeout=N` | Per-test timeout in seconds. Default 120. A hung test is killed and marked failed. |
| `--junit=PATH` | Write JUnit XML to `PATH`. |

### Usage examples

```bash
# Run only changed tests
php crm/tests/run_regression.php --changed
```

## Sharding

```bash
# Run shard 0 of 4
CRM_SHARD_INDEX=0 CRM_SHARD_TOTAL=4 php crm/tests/run_regression.php
```

Legacy shell runner:

```bash
CRM_SHARD_INDEX=0 CRM_SHARD_TOTAL=4 bash crm/tests/run_tests.sh

# Build the template from the fresh schema + migrations instead of the baseline
bash crm/tests/run_tests.sh --fresh-template migration_rollback_exclusion run_migration_ledger
```

## How it works

1. Creates a per-run QA database and imports `crm/sql/proars_crm_baseline.sql`.
2. Rebuilds the QA database from the baseline before each test.
3. Runs the test PHP file. Known flaky tests are retried once.
4. Drops the QA database, writes run history, and writes JUnit XML on exit.
