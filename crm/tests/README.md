# Regression Test Runner

Shell-based runner that rebuilds the QA database per test from a committed baseline dump or schema + migrations.

## Run locally

```bash
# All tests
CRM_DB_ADMIN_USER=proars_app CRM_DB_ADMIN_PASS='your-pass' bash crm/tests/run_tests.sh

# Specific tests
bash crm/tests/run_tests.sh dashboard calls

# Build the template from schema_fresh.sql + migrations instead of the baseline dump
bash crm/tests/run_tests.sh --fresh-template

# Same with an environment variable
CRM_TEMPLATE_SOURCE=fresh bash crm/tests/run_tests.sh

# With JUnit output
CRM_JUNIT_FILE=/tmp/junit.xml bash crm/tests/run_tests.sh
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
| `CRM_TEMPLATE_SOURCE` | baseline | Template source: `baseline` (dump) or `fresh` (schema_fresh.sql + migrations) |
| `CRM_MYSQL_BIN` | auto-detect | Path to mysql binary |
| `CRM_TEST_PORT` | 8099 | PHP dev server port |
| `CRM_JUNIT_FILE` | /tmp/proars_regression_junit.xml | JUnit XML output path |
| `CRM_SHARD_INDEX` | 0 | Shard index (0-based) |
| `CRM_SHARD_TOTAL` | 1 | Total shards |
| `CRM_PYTHON_BIN` | auto-detect | Python binary for fake IMAP server |

## Sharding

```bash
# Run shard 0 of 4
CRM_SHARD_INDEX=0 CRM_SHARD_TOTAL=4 bash crm/tests/run_tests.sh
```

## How it works

1. Builds a template database once at startup from `crm/sql/proars_crm_baseline.sql`, or from `crm/sql/proars_crm_schema_fresh.sql` + migrations with `--fresh-template` / `CRM_TEMPLATE_SOURCE=fresh`.
2. For each test: copies tables from template into a fresh QA database.
3. Runs the test PHP file. Retries once on failure.
4. Cleans up databases on exit.
