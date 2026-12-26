#!/usr/bin/env bash
# Regenerate crm/sql/proars_crm_baseline.sql from schema + all migrations.
# Run from project root. Requires MySQL/MariaDB client tools.
set -euo pipefail

DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
DB_PORT="${CRM_DB_PORT:-3307}"
DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-proars_app}"
DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-CUpT_ibbGCoeOlcR5u-8oogsYNvyKTnh}"
BASELINE_DB="proars_crm_baseline_gen"
OUT="crm/sql/proars_crm_baseline.sql"

# Detect mysql/mysqldump binaries (prefer MariaDB/XAMPP on Windows).
if [ -z "${CRM_MYSQL_BIN:-}" ]; then
    if [ -x "/c/xampp/mysql/bin/mysql.exe" ]; then
        CRM_MYSQL_BIN="/c/xampp/mysql/bin/mysql.exe"
    elif [ -x "/c/tools/php83/mysql.exe" ]; then
        CRM_MYSQL_BIN="/c/tools/php83/mysql.exe"
    else
        CRM_MYSQL_BIN="mysql"
    fi
fi
if [ -z "${CRM_MYSQLDUMP_BIN:-}" ]; then
    if [ -x "/c/xampp/mysql/bin/mysqldump.exe" ]; then
        CRM_MYSQLDUMP_BIN="/c/xampp/mysql/bin/mysqldump.exe"
    else
        CRM_MYSQLDUMP_BIN="mysqldump"
    fi
fi

MYSQL="$CRM_MYSQL_BIN -h$DB_HOST -P$DB_PORT -u$DB_ADMIN_USER -p$DB_ADMIN_PASS"
MYSQLDUMP="$CRM_MYSQLDUMP_BIN -h$DB_HOST -P$DB_PORT -u$DB_ADMIN_USER -p$DB_ADMIN_PASS"

echo "Dropping temp database..."
$MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;" >/dev/null
$MYSQL -e "CREATE DATABASE \`$BASELINE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null

echo "Applying schema..."
$MYSQL "$BASELINE_DB" < crm/sql/proars_crm_schema_fresh.sql

echo "Applying migrations..."
CRM_DB_NAME="$BASELINE_DB" CRM_DB_HOST="$DB_HOST" CRM_DB_PORT="$DB_PORT" CRM_DB_USER="$DB_ADMIN_USER" CRM_DB_PASS="$DB_ADMIN_PASS" php crm/sql/run_migration.php --all   --skip=migrate_026_email_snooze.sql   --skip=migrate_070_purchase_demo_seed.sql   --skip=migrate_local_001_missing_tables.sql

echo "Dumping baseline..."
$MYSQLDUMP --single-transaction --skip-lock-tables --routines --triggers "$BASELINE_DB" | sed "/^LOCK TABLES/d; /^UNLOCK TABLES;/d" > "$OUT"

echo "Cleaning up..."
$MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;" >/dev/null

echo "Done: $OUT"
wc -l "$OUT"