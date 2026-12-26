#!/usr/bin/env bash
# Apply schema + all migrations to an empty database (CI migrate-check).
set -euo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm}"
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-proars_app}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-proars_app}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-CUpT_ibbGCoeOlcR5u-8oogsYNvyKTnh}"

php -r '
  $s = file_get_contents("crm/sql/proars_crm_schema_fresh.sql");
  $s = preg_replace("/\/\*!\d+\s+DEFINER=[^*]+\*\//i", "", $s);
  $s = preg_replace("/DEFINER\s*=\s*[^ ]+/i", "", $s);
  file_put_contents("/tmp/schema_clean.sql", $s);
'

mysql -h "$CRM_DB_HOST" -P "$CRM_DB_PORT" -u "$CRM_DB_USER" -p"$CRM_DB_PASS" "$CRM_DB_NAME" < /tmp/schema_clean.sql

php crm/sql/run_migration.php --all \
  --skip=migrate_026_email_snooze.sql \
  --skip=migrate_070_purchase_demo_seed.sql \
  --skip=migrate_local_001_missing_tables.sql

if [ -f crm/tests/receive_trigger.sql ]; then
  mysql -h "$CRM_DB_HOST" -P "$CRM_DB_PORT" -u "$CRM_DB_USER" -p"$CRM_DB_PASS" "$CRM_DB_NAME" < crm/tests/receive_trigger.sql
fi

echo "migrate-check passed"
