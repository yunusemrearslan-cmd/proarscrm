#!/usr/bin/env bash
# Regenerate crm/sql/proars_crm_baseline.sql from fresh schema + all migrations.
# Uses the same fresh-template path as scripts/migrate_check.sh.
# Run from project root. Requires MySQL/MariaDB client tools and PHP.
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

cleanup() {
    $MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "Creating fresh template database..."
cleanup
$MYSQL -e "CREATE DATABASE \`$BASELINE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null

echo "Applying fresh schema and migrations..."
CRM_DB_NAME="$BASELINE_DB" CRM_DB_HOST="$DB_HOST" CRM_DB_PORT="$DB_PORT" \
CRM_DB_USER="$DB_ADMIN_USER" CRM_DB_PASS="$DB_ADMIN_PASS" \
    bash scripts/migrate_check.sh

echo "Dumping baseline..."
$MYSQLDUMP --single-transaction --routines --triggers "$BASELINE_DB" > "$OUT"

echo "Done: $OUT"
wc -l "$OUT"
