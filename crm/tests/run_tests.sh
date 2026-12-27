#!/usr/bin/env bash
set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-localhost}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm_qa}_$$"
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-root}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-}"
CRM_MYSQL_BIN="${CRM_MYSQL_BIN:-}"
if [ -z "$CRM_MYSQL_BIN" ]; then
    for c in /c/xampp/mysql/bin/mysql.exe /c/tools/php83/mysql.exe mysql; do
        if [ -x "$c" ] || command -v "$c" >/dev/null 2>&1; then
            CRM_MYSQL_BIN="$c"; break
        fi
    done
fi
CRM_BASELINE_DUMP="${CRM_BASELINE_DUMP:-crm/sql/proars_crm_baseline.sql}"
TEMPLATE_DB="${CRM_DB_NAME}_tpl"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
TEST_DIR="$ROOT_DIR/crm/tests"
TEST_LIST_FILE="$TEST_DIR/test_list.txt"

[ -f "$TEST_LIST_FILE" ] || { echo "ERROR: test_list.txt not found." >&2; exit 1; }
mapfile -t ALL_TESTS < "$TEST_LIST_FILE"

POSITIONAL=("$@")

if [ ${#POSITIONAL[@]} -gt 0 ]; then
    SELECTED=("${POSITIONAL[@]}")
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
    [ "$END" -gt "$TOTAL" ] && END=$TOTAL
    SHARDED=()
    for ((i=START; i<END; i++)); do SHARDED+=("${SELECTED[$i]}"); done
    SELECTED=("${SHARDED[@]}")
fi
WORKER_INDEX="${CRM_WORKER_INDEX:-0}"
WORKER_TOTAL="${CRM_WORKER_TOTAL:-1}"
if [ "$WORKER_TOTAL" -gt 1 ]; then
    TOTAL=${#SELECTED[@]}
    CHUNK_SIZE=$(( (TOTAL + WORKER_TOTAL - 1) / WORKER_TOTAL ))
    START=$(( WORKER_INDEX * CHUNK_SIZE ))
    END=$(( START + CHUNK_SIZE ))
    [ "$END" -gt "$TOTAL" ] && END=$TOTAL
    WORKERED=()
    for ((i=START; i<END; i++)); do WORKERED+=("${SELECTED[$i]}"); done
    SELECTED=("${WORKERED[@]}")
fi

CRED_FILE=$(mktemp)
SERVER_PID=""
FAKE_IMAP_PID=""
PASSED=0; FAILED=0; RETRY=0
FAILED_NAMES=(); TEST_TIMES=(); TEST_MESSAGES=(); TEST_NAMES_RUN=()
declare -A FAILED_SET=()

cleanup() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
    [ -n "${FAKE_IMAP_PID:-}" ] && kill "$FAKE_IMAP_PID" 2>/dev/null || true
    rm -f "$CRED_FILE"

    JUNIT_FILE="${CRM_JUNIT_FILE:-/tmp/proars_regression_junit.xml}"
    mkdir -p "$(dirname "$JUNIT_FILE")" 2>/dev/null || true
    TOTAL_RUN=${#TEST_NAMES_RUN[@]}
    {
        echo '<?xml version="1.0" encoding="UTF-8"?>'
        echo "<testsuites>"
        echo "  <testsuite name=\"regression\" tests=\"$TOTAL_RUN\" failures=\"$FAILED\" errors=\"0\" time=\"0\">"
        for ((i=0; i<TOTAL_RUN; i++)); do
            TNAME="${TEST_NAMES_RUN[$i]}"
            TTIME="${TEST_TIMES[$i]:-0}"
            if [ -z "${FAILED_SET[$TNAME]:-}" ]; then
                echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\"/>"
            else
                MSG="${TEST_MESSAGES[$i]:-}"
                echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\">"
                echo "      <failure message=\"Test failed\"><![CDATA[$MSG]]></failure>"
                echo "    </testcase>"
            fi
        done
        echo "  </testsuite>"
        echo "</testsuites>"
    } > "$JUNIT_FILE" 2>/dev/null || true
}
trap cleanup EXIT

printf '[client]
host=%s
port=%s
user=%s
password=%s
'     "$CRM_DB_HOST" "$CRM_DB_PORT" "$CRM_DB_ADMIN_USER" "$CRM_DB_ADMIN_PASS" > "$CRED_FILE"

build_template() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" --force "$TEMPLATE_DB" < "$ROOT_DIR/$CRM_BASELINE_DUMP" >/dev/null 2>&1
}

reset_db() {
    SQL_FILE=$(mktemp)
    {
        echo "SET FOREIGN_KEY_CHECKS=0;"
        TABLES=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB' AND table_type='BASE TABLE'")
        for t in $TABLES; do
            echo "CREATE TABLE IF NOT EXISTS \`$CRM_DB_NAME\`.\`$t\` LIKE \`$TEMPLATE_DB\`.\`$t\`;"
            echo "TRUNCATE TABLE \`$CRM_DB_NAME\`.\`$t\`;"
        done
        for t in $TABLES; do
            echo "INSERT INTO \`$CRM_DB_NAME\`.\`$t\` SELECT * FROM \`$TEMPLATE_DB\`.\`$t\`;"
        done
        echo "SET FOREIGN_KEY_CHECKS=1;"
    } > "$SQL_FILE"
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE IF NOT EXISTS \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" < "$SQL_FILE" >/dev/null 2>&1
    RC=$?
    rm -f "$SQL_FILE"
    [ "$RC" -ne 0 ] && { echo "ERROR: reset failed (rc=$RC)" >&2; return 1; }
    return 0
}

SERVER_PORT="${CRM_TEST_PORT:-8099}"
for attempt in $(seq 0 10); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 1 : 0);" 2>/dev/null && break
    SERVER_PORT=$((SERVER_PORT + 1))
done
CRM_TEST_BASE_URL="http://127.0.0.1:$SERVER_PORT/crm/"
export CRM_DB_NAME CRM_DB_HOST CRM_DB_PORT CRM_DB_USER CRM_DB_PASS CRM_TEST_BASE_URL
php -S "127.0.0.1:$SERVER_PORT" -t "$ROOT_DIR" >/dev/null 2>&1 &
SERVER_PID=$!
for attempt in $(seq 0 10); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 0 : 1);" 2>/dev/null && break
    sleep 0.5
done

FAKE_IMAP_PORT=9145
FAKE_IMAP_PID=""
# Only start fake IMAP server if email_sync_save_failure test is selected
NEEDS_IMAP=false
for name in "${SELECTED[@]}"; do
    [ "$name" = "email_sync_save_failure" ] && NEEDS_IMAP=true && break
done
if [ "$NEEDS_IMAP" = true ] && [ -f "$TEST_DIR/fake_imap_server.py" ]; then
    CRM_PYTHON_BIN="${CRM_PYTHON_BIN:-python3}"
    "$CRM_PYTHON_BIN" "$TEST_DIR/fake_imap_server.py" "$FAKE_IMAP_PORT" >/tmp/fake_imap_$$.log 2>&1 &
    FAKE_IMAP_PID=$!
    for attempt in $(seq 0 10); do
        php -r "exit(@fsockopen('127.0.0.1', $FAKE_IMAP_PORT) ? 0 : 1);" 2>/dev/null && break
        sleep 0.5
    done
fi

build_template

# Known flaky tests (documented in FLAKY_TESTS.md). Only these are retried once.
FLAKY_TESTS=("calls" "calendar_delete" "calendar_permission")

# Run a single test with optional flaky retry.
run_test() {
    local name="$1" script="$2"
    reset_db || return 1
    TEST_START=$(date +%s%N)
    if timeout 120 php "$script" > /tmp/test_output.txt 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
        record_time "$TEST_START"
        TEST_NAMES_RUN+=("$name")
        return 0
    fi
    if [[ " ${FLAKY_TESTS[*]} " == *" $name "* ]]; then
        echo "[RETRY] $name testi ilk calisma basarisiz, bir kez deneme yapiliyor..."
        reset_db
        if timeout 120 php "$script" > /tmp/test_output.txt 2>&1; then
            echo "[WARN] $name testi denemede gecti"
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
            RETRY=1
            record_time "$TEST_START"
            TEST_NAMES_RUN+=("$name")
            return 0
        fi
    fi
    echo "[FAIL] $name"
    tail -5 /tmp/test_output.txt
    FAILED=$((FAILED + 1))
    FAILED_NAMES+=("$name")
    FAILED_SET["$name"]=1
    TEST_MESSAGES+=("$(tail -20 /tmp/test_output.txt | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g')")
    record_time "$TEST_START"
    TEST_NAMES_RUN+=("$name")
    return 1
}

record_time() {
    local ts="$1"
    TEST_END=$(date +%s%N)
    ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $ts) / 1000000000}")
    TEST_TIMES+=("$ELAPSED")
}

for name in "${SELECTED[@]}"; do
    script="$TEST_DIR/${name}_regression.php"
    [ -f "$script" ] || { echo "[SKIP] $name (script not found)"; continue; }

    run_test "$name" "$script" || true
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
[ ${#FAILED_NAMES[@]} -gt 0 ] && echo "Failed tests: ${FAILED_NAMES[*]}"

if [ "$FAILED" -gt 0 ]; then
    exit 1
elif [ "$RETRY" -gt 0 ]; then
    exit 2
else
    exit 0
fi
