#!/usr/bin/env bash
# Apply schema + all migrations to an empty database (CI migrate-check).
set -euo pipefail

SCHEMA_CLEAN="$(mktemp)"
trap 'rm -f "$SCHEMA_CLEAN"' EXIT

# Detect mysql binary
CRM_MYSQL_BIN="${CRM_MYSQL_BIN:-}"
if [ -z "$CRM_MYSQL_BIN" ]; then
    for c in /c/xampp/mysql/bin/mysql.exe /c/tools/php83/mysql.exe mysql; do
        if [ -x "$c" ] || command -v "$c" >/dev/null 2>&1; then
            CRM_MYSQL_BIN="$c"; break
        fi
    done
fi

CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm}"
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-proars_app}"

php -r '
  $s = file_get_contents($argv[1]);
  $s = preg_replace("/\/\*!\d+\s+DEFINER=[^*]+\*\//i", "", $s);
  $s = preg_replace("/DEFINER\s*=\s*[^ ]+/i", "", $s);
  file_put_contents($argv[2], $s);
' crm/sql/proars_crm_schema_fresh.sql "$SCHEMA_CLEAN"

mysql_run() {
    MYSQL_PWD="$CRM_DB_PASS" "$CRM_MYSQL_BIN" -h "$CRM_DB_HOST" -P "$CRM_DB_PORT" -u "$CRM_DB_USER" "$@"
}

mysql_run "$CRM_DB_NAME" < "$SCHEMA_CLEAN"

php crm/sql/run_migration.php --all \
  --skip=migrate_026_email_snooze.sql \
  --skip=migrate_070_purchase_demo_seed.sql \
  --skip=migrate_local_001_missing_tables.sql

if [ -f crm/tests/receive_trigger.sql ]; then
  mysql_run "$CRM_DB_NAME" < crm/tests/receive_trigger.sql
fi

echo "migrate-check passed"
