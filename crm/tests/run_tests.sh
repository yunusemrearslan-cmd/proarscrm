#!/usr/bin/env bash
# Proars CRM regression runner.
# Imports the committed baseline dump into the QA database, then runs each
# test PHP file. Prints pass/fail summary and exits non-zero on failure.
#
# Usage:
#   ./crm/tests/run_tests.sh [test_name ...]
#   If no arguments are given, all tests run.
#
# Env vars:
#   CRM_DB_HOST, CRM_DB_PORT, CRM_DB_NAME, CRM_DB_USER, CRM_DB_PASS
#   CRM_DB_ADMIN_USER, CRM_DB_ADMIN_PASS
#   CRM_MYSQL_BIN, CRM_BASELINE_DUMP
#   CRM_SHARD_INDEX, CRM_SHARD_TOTAL (optional, for CI sharding)

set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm_qa}"
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-root}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-}"
CRM_MYSQL_BIN="${CRM_MYSQL_BIN:-mysql}"
CRM_BASELINE_DUMP="${CRM_BASELINE_DUMP:-crm/sql/proars_crm_baseline.sql}"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
TEST_DIR="$ROOT_DIR/crm/tests"

# Build the sorted list of test names from run_regression.php is gone;
# use a plain text file listing test names (one per line).
TEST_LIST_FILE="$TEST_DIR/test_list.txt"
if [ ! -f "$TEST_LIST_FILE" ]; then
    # Fallback: derive from *_regression.php filenames.
    find "$TEST_DIR" -maxdepth 1 -name '*_regression.php' -printf '%f\n' \
        | sed 's/_regression\.php$//' | sort > "$TEST_LIST_FILE"
fi

# Read test names into array.
mapfile -t ALL_TESTS < "$TEST_LIST_FILE"

# Filter by arguments if given.
if [ $# -gt 0 ]; then
    SELECTED=("$@")
else
    SELECTED=("${ALL_TESTS[@]}")
fi

# Apply shard filtering.
SHARD_INDEX="${CRM_SHARD_INDEX:-0}"
SHARD_TOTAL="${CRM_SHARD_TOTAL:-1}"
if [ "$SHARD_TOTAL" -gt 1 ]; then
    TOTAL=${#SELECTED[@]}
    CHUNK_SIZE=$(( (TOTAL + SHARD_TOTAL - 1) / SHARD_TOTAL ))
    START=$(( SHARD_INDEX * CHUNK_SIZE ))
    END=$(( START + CHUNK_SIZE ))
    if [ "$END" -gt "$TOTAL" ]; then
        END=$TOTAL
    fi
    SHARDED=()
    for ((i=START; i<END; i++)); do
        SHARDED+=("${SELECTED[$i]}")
    done
    SELECTED=("${SHARDED[@]}")
fi

# Create credentials file for mysql.
CRED_FILE=$(mktemp)
trap 'rm -f "$CRED_FILE"' EXIT
cat > "$CRED_FILE" <<EOF
[client]
host=$CRM_DB_HOST
port=$CRM_DB_PORT
user=$CRM_DB_ADMIN_USER
password=$CRM_DB_ADMIN_PASS
EOF

# Reset and import baseline dump.
reset_db() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e \
        "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; CREATE DATABASE \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
        2>/dev/null
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$CRM_DB_NAME" < "$ROOT_DIR/$CRM_BASELINE_DUMP" 2>/dev/null
}

PASSED=0
FAILED=0
FAILED_NAMES=()

for name in "${SELECTED[@]}"; do
    script="$TEST_DIR/${name}_regression.php"
    if [ ! -f "$script" ]; then
        echo "[SKIP] $name (script not found)"
        continue
    fi

    reset_db

    if php "$script" > /tmp/test_output.txt 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
    else
        echo "[FAIL] $name"
        cat /tmp/test_output.txt | tail -5
        FAILED=$((FAILED + 1))
        FAILED_NAMES+=("$name")
    fi
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
if [ ${#FAILED_NAMES[@]} -gt 0 ]; then
    echo "Failed tests: ${FAILED_NAMES[*]}"
    exit 1
fi
exit 0
PHP