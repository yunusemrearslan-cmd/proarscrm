#!/usr/bin/env bash
set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm_qa}_$$"
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-root}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-}"
# Detect mysql binary (prefer MariaDB/XAMPP on Windows).
if [ -z "${CRM_MYSQL_BIN:-}" ]; then
    if [ -x "/c/xampp/mysql/bin/mysql.exe" ]; then
        CRM_MYSQL_BIN="/c/xampp/mysql/bin/mysql.exe"
    elif [ -x "/c/tools/php83/mysql.exe" ]; then
        CRM_MYSQL_BIN="/c/tools/php83/mysql.exe"
    else
        CRM_MYSQL_BIN="mysql"
    fi
fi
CRM_BASELINE_DUMP="${CRM_BASELINE_DUMP:-crm/sql/proars_crm_baseline.sql}"
TEMPLATE_DB="${CRM_DB_NAME}_tpl"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
TEST_DIR="$ROOT_DIR/crm/tests"
TEST_LIST_FILE="$TEST_DIR/test_list.txt"

if [ ! -f "$TEST_LIST_FILE" ]; then
    echo "ERROR: test_list.txt not found. It should be committed to the repo." >&2
    exit 1
fi

mapfile -t ALL_TESTS < "$TEST_LIST_FILE"

if [ $# -gt 0 ]; then
    SELECTED=("$@")
else
    SELECTED=("${ALL_TESTS[@]}")
fi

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

CRED_FILE=$(mktemp)
SERVER_PID=""
trap '"$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1 || true; [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true; [ -n "$FAKE_IMAP_PID" ] && kill "$FAKE_IMAP_PID" 2>/dev/null || true; rm -f "$CRED_FILE"' EXIT
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' \
    "$CRM_DB_HOST" "$CRM_DB_PORT" "$CRM_DB_ADMIN_USER" "$CRM_DB_ADMIN_PASS" > "$CRED_FILE"


TEMPLATE_DB="${CRM_DB_NAME}_tpl"

build_template() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" --force "$TEMPLATE_DB" < "$ROOT_DIR/$CRM_BASELINE_DUMP" >/dev/null 2>&1
}

ensure_template() {
    TT=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$TEMPLATE_DB'" 2>/dev/null)
    [ "$TT" = "1" ] || build_template
}

reset_db() {
    ensure_template
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE IF NOT EXISTS \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1
    TABLES=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB'" 2>/dev/null)
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "SET FOREIGN_KEY_CHECKS=0;" "$CRM_DB_NAME" >/dev/null 2>&1
    for t in $TABLES; do
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE TABLE IF NOT EXISTS \`$CRM_DB_NAME\`.\`$t\` LIKE \`$TEMPLATE_DB\`.\`$t\`; TRUNCATE TABLE \`$CRM_DB_NAME\`.\`$t\`;" >/dev/null 2>&1
    done
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "SET FOREIGN_KEY_CHECKS=1;" "$CRM_DB_NAME" >/dev/null 2>&1
    for t in $TABLES; do
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "INSERT INTO \`$CRM_DB_NAME\`.\`$t\` SELECT * FROM \`$TEMPLATE_DB\`.\`$t\`;" >/dev/null 2>&1
    done
    TABLE_COUNT=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$CRM_DB_NAME'" 2>/dev/null)
    if [ -z "$TABLE_COUNT" ] || [ "$TABLE_COUNT" -lt 10 ]; then
        echo "ERROR: reset failed ($TABLE_COUNT tables)" >&2
        return 1
    fi
}

PASSED=0
FAILED=0
FAILED_NAMES=()
TEST_TIMES=()
TEST_MESSAGES=()
TEST_NAMES_RUN=()

# Start PHP dev server.
SERVER_PORT="${CRM_TEST_PORT:-8099}"
SERVER_LOG="/tmp/proars_server_$$.log"
for attempt in $(seq 0 10); do
    if ! php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 1 : 0);" 2>/dev/null; then
        break
    fi
    SERVER_PORT=$((SERVER_PORT + 1))
done
export CRM_DB_NAME CRM_DB_HOST CRM_DB_PORT CRM_DB_USER CRM_DB_PASS CRM_TEST_BASE_URL
CRM_TEST_BASE_URL="http://127.0.0.1:$SERVER_PORT/crm/"
export CRM_TEST_BASE_URL
php -S "127.0.0.1:$SERVER_PORT" -t "$ROOT_DIR" > "$SERVER_LOG" 2>&1 &
SERVER_PID=$!
# Wait for server to be ready.
for attempt in $(seq 0 10); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 0 : 1);" 2>/dev/null && break
    sleep 0.5
done

# Start fake IMAP server (port 9145) for email sync tests.
FAKE_IMAP_PORT=9145
FAKE_IMAP_PID=""
# Detect python.
if [ -z "${CRM_PYTHON_BIN:-}" ]; then
    if command -v python3 >/dev/null 2>&1; then
        CRM_PYTHON_BIN="python3"
    elif command -v python >/dev/null 2>&1; then
        CRM_PYTHON_BIN="python"
    else
        CRM_PYTHON_BIN="python"
    fi
fi
if [ -f "$TEST_DIR/fake_imap_server.py" ]; then
    "$CRM_PYTHON_BIN" "$TEST_DIR/fake_imap_server.py" "$FAKE_IMAP_PORT" >/tmp/fake_imap_$$.log 2>&1 &
    FAKE_IMAP_PID=$!
    # Wait for it to be ready.
    for attempt in $(seq 0 10); do
        php -r "exit(@fsockopen('127.0.0.1', $FAKE_IMAP_PORT) ? 0 : 1);" 2>/dev/null && break
        sleep 0.5
    done
fi

# Build template once at startup (after all function definitions).
build_template

for name in "${SELECTED[@]}"; do
    script="$TEST_DIR/${name}_regression.php"
    if [ ! -f "$script" ]; then
        echo "[SKIP] $name (script not found)"
        continue
    fi

    reset_db

    TEST_START=$(date +%s%N)
    if php "$script" > /tmp/test_output.txt 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
    else
        echo "[RETRY] $name"
        reset_db
        if php "$script" > /tmp/test_output.txt 2>&1; then
            echo "[OK] $name (retry)"
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
        else
            echo "[FAIL] $name"
            tail -5 /tmp/test_output.txt
            FAILED=$((FAILED + 1))
            FAILED_NAMES+=("$name")
            TEST_MESSAGES+=("$(tail -20 /tmp/test_output.txt | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g')")
        fi
    fi
    TEST_END=$(date +%s%N)
    ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $TEST_START) / 1000000000}")
    TEST_TIMES+=("$ELAPSED")
    TEST_NAMES_RUN+=("$name")
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
if [ ${#FAILED_NAMES[@]} -gt 0 ]; then
    echo "Failed tests: ${FAILED_NAMES[*]}"
fi

JUNIT_FILE="${CRM_JUNIT_FILE:-/tmp/proars_regression_junit.xml}"
TOTAL_RUN=${#TEST_NAMES_RUN[@]}
{
    echo '<?xml version="1.0" encoding="UTF-8"?>'
    echo "<testsuites>"
    echo "  <testsuite name=\"regression\" tests=\"$TOTAL_RUN\" failures=\"$FAILED\" errors=\"0\" time=\"0\">"
    for ((i=0; i<TOTAL_RUN; i++)); do
        TNAME="${TEST_NAMES_RUN[$i]}"
        TTIME="${TEST_TIMES[$i]}"
        if ! printf '%s
' "${FAILED_NAMES[@]}" | grep -qx "$TNAME"; then
            echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\"/>"
        else
            echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\">"
            echo "      <failure message=\"Test failed\"><![CDATA[${TEST_MESSAGES[$i]}]]></failure>"
            echo "    </testcase>"
        fi
    done
    echo "  </testsuite>"
    echo "</testsuites>"
} > "$JUNIT_FILE"
echo "JUnit XML written to $JUNIT_FILE"

if [ "$FAILED" -gt 0 ]; then
    exit 1
fi
exit 0
