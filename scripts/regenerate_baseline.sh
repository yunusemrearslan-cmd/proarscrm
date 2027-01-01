#!/usr/bin/env bash
# Regenerate crm/sql/proars_crm_baseline.sql from schema + all migrations.
# Run from project root. Requires MySQL/MariaDB client tools.
set -euo pipefail

DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
DB_PORT="${CRM_DB_PORT:-3307}"
DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-proars_app}"
DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-CUpT_ibbGCoeOlcR5u-8oogsYNvyKTnh}"
BASELINE_DB="proars_crm_baseline_gen"
OUT="${CRM_BASELINE_OUT:-crm/sql/proars_crm_baseline.sql}"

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

# Preserve reference baseline for timestamp normalization.
OLD_BASELINE=""
OLD_BASELINE_TMP=""
RAW_OUT=""
if [ -f "crm/sql/proars_crm_baseline.sql" ]; then
    if [ "$OUT" = "crm/sql/proars_crm_baseline.sql" ]; then
        OLD_BASELINE_TMP="$(mktemp)"
        cp "crm/sql/proars_crm_baseline.sql" "$OLD_BASELINE_TMP"
        OLD_BASELINE="$OLD_BASELINE_TMP"
    else
        OLD_BASELINE="crm/sql/proars_crm_baseline.sql"
    fi
fi

cleanup() {
    rm -f "$RAW_OUT" 2>/dev/null || true
    if [ -n "$OLD_BASELINE_TMP" ]; then
        rm -f "$OLD_BASELINE_TMP" 2>/dev/null || true
    fi
}
trap cleanup EXIT

echo "Dropping temp database..."
$MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;"
$MYSQL -e "CREATE DATABASE \`$BASELINE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "Applying schema..."
$MYSQL "$BASELINE_DB" < crm/sql/proars_crm_schema_fresh.sql

echo "Applying migrations..."
CRM_DB_NAME="$BASELINE_DB" CRM_DB_HOST="$DB_HOST" CRM_DB_PORT="$DB_PORT" CRM_DB_USER="$DB_ADMIN_USER" CRM_DB_PASS="$DB_ADMIN_PASS" php crm/sql/run_migration.php --all --skip=migrate_local_001_missing_tables.sql

echo "Dumping baseline..."
RAW_OUT="$(mktemp)"
$MYSQLDUMP --single-transaction --skip-lock-tables --skip-add-locks --routines --triggers "$BASELINE_DB" > "$RAW_OUT"

# Normalize timestamps against the old baseline if available.
if [ -n "$OLD_BASELINE" ] && [ -f "$OLD_BASELINE" ]; then
    NORM_OUT="$(mktemp)"
    php scripts/normalize_baseline.php "$OLD_BASELINE" "$RAW_OUT" "$NORM_OUT"
    cp "$NORM_OUT" "$OUT"
    rm -f "$NORM_OUT"
else
    cp "$RAW_OUT" "$OUT"
fi

echo "Cleaning up..."
$MYSQL -e "DROP DATABASE IF EXISTS \`$BASELINE_DB\`;"

echo "Done: $OUT"
wc -l "$OUT"