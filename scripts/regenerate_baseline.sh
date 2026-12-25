#!/usr/bin/env bash
# Regenerate crm/sql/proars_crm_baseline.sql from schema + all migrations.
# Run from project root. Requires MySQL/MariaDB client tools.
set -euo pipefail

DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
DB_PORT="${CRM_DB_PORT:-3307}"
DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-root}"
DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-XyZ9!mP2@qW4#eR7$kL5%v8^uI1&o0}"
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
    elif command -v mysqldump >/dev/null 2>&1; then
        CRM_MYSQLDUMP_BIN="mysqldump"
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
for f in $(ls crm/sql/migrate_*.sql | sort); do
  echo "  $f"
  $MYSQL "$BASELINE_DB" < "$f" 2>/dev/null || true
done

echo "Dumping baseline..."
$MYSQLDUMP --single-transaction --routines --triggers "$BASELINE_DB" > "$OUT"

echo "Cleaning up..."
$MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;" >/dev/null

echo "Done: $OUT"
wc -l "$OUT"