#!/usr/bin/env bash
set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-localhost}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
if [ -z "${CRM_DB_NAME:-}" ]; then CRM_DB_NAME="proars_crm_qa_$$"; fi
CRM_DB_USER="${CRM_DB_USER:-proars_app}"
CRM_DB_PASS="${CRM_DB_PASS:-}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-proars_app}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-CUpT_ibbGCoeOlcR5u-8oogsYNvyKTnh}"
CRM_MYSQL_BIN="${CRM_MYSQL_BIN:-}"
if [ -z "$CRM_MYSQL_BIN" ]; then
    for c in /c/xampp/mysql/bin/mysql.exe /c/tools/php83/mysql.exe mysql; do
        if [ -x "$c" ] || command -v "$c" >/dev/null 2>&1; then
            CRM_MYSQL_BIN="$c"; break
        fi
    done
fi

# Startup checks: required tools must be on PATH.
for tool in php python3; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "ERROR: required tool '$tool' not found on PATH." >&2
        exit 1
    fi
done
if [ -z "$CRM_MYSQL_BIN" ]; then
    echo "ERROR: mysql client not found. Set CRM_MYSQL_BIN." >&2
    exit 1
fi
CRM_BASELINE_DUMP="${CRM_BASELINE_DUMP:-crm/sql/proars_crm_baseline.sql}"
TEMPLATE_DB="${CRM_DB_NAME}_tpl"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
TEST_DIR="$ROOT_DIR/crm/tests"
TEST_LIST_FILE="$TEST_DIR/test_list.txt"

[ -f "$TEST_LIST_FILE" ] || { echo "ERROR: test_list.txt not found." >&2; exit 1; }
mapfile -t ALL_TESTS < <(grep -v "^[[:space:]]*$" "$TEST_LIST_FILE")

# Parse optional flags.
POSITIONAL=()
JUNIT_FLAG=""
CHANGED=0
SLOWEST=0
DRY_RUN=0
KEEP_DB=0
for arg in "$@"; do
    case "$arg" in
        --junit) JUNIT_FLAG="1" ;;
        --junit=*) JUNIT_FLAG="${arg#--junit=}" ;;
        --changed) CHANGED=1 ;;
        --show-slowest) SLOWEST=5 ;;
        --show-slowest=*) SLOWEST="${arg#--show-slowest=}" ;;
        --dry-run) DRY_RUN=1 ;;
        --keep-db) KEEP_DB=1 ;;
        *) POSITIONAL+=("$arg") ;;
    esac
done
if [ -n "$JUNIT_FLAG" ]; then
    if [ "$JUNIT_FLAG" = "1" ]; then
        CRM_JUNIT_FILE="${CRM_JUNIT_FILE:-/tmp/proars_regression_junit.xml}"
    else
        CRM_JUNIT_FILE="$JUNIT_FLAG"
    fi
    export CRM_JUNIT_FILE
fi

# Warn about orphaned test files not listed in test_list.txt.
for f in "$TEST_DIR"/*_regression.php; do
    [ -f "$f" ] || continue
    base=$(basename "$f" _regression.php)
    [ "$base" = "run" ] && continue
    if ! grep -qx "$base" "$TEST_LIST_FILE" 2>/dev/null; then
        echo "WARNING: $base not listed in test_list.txt" >&2
    fi
done

if [ "$CHANGED" = "1" ]; then
    CHANGED_TESTS=()
    while IFS= read -r f; do
        base=$(basename "$f" _regression.php)
        [ "$base" != "$(basename "$f")" ] && CHANGED_TESTS+=("$base")
    done < <(git -C "$ROOT_DIR" diff --name-only HEAD 2>/dev/null | grep '_regression.php$')
    if [ ${#CHANGED_TESTS[@]} -eq 0 ]; then
        echo "No changed regression tests."
        exit 0
    fi
    SELECTED=("${CHANGED_TESTS[@]}")
elif [ ${#POSITIONAL[@]} -gt 0 ]; then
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

CRED_FILE=$(mktemp)
SERVER_PID=""
FAKE_IMAP_PID=""
PASSED=0; FAILED=0
FAILED_NAMES=(); TEST_TIMES=(); TEST_MESSAGES=(); TEST_NAMES_RUN=()
declare -A FAILED_SET=()

cleanup() {
    if [ "${KEEP_DB:-0}" != "1" ]; then
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    fi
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

ensure_template() {
    TT=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$TEMPLATE_DB'")
    TC=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB' AND table_type='BASE TABLE'")
    if [ "${TC:-0}" -eq 0 ]; then
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;"
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$TEMPLATE_DB" < "$ROOT_DIR/$CRM_BASELINE_DUMP"
    fi
}

reset_db() {
    ensure_template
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
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; CREATE DATABASE \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" < "$SQL_FILE"
    RC=$?
    rm -f "$SQL_FILE"
    [ "$RC" -ne 0 ] && { echo "ERROR: reset failed (rc=$RC)" >&2; return 1; }

    return 0
}

SERVER_PORT="${CRM_TEST_PORT:-8099}"
SERVER_LOG="/tmp/proars_server_$$.log"
for _ in $(seq 1 20); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 0 : 1);" 2>/dev/null || break
    SERVER_PORT=$((SERVER_PORT + 1))
done
CRM_TEST_BASE_URL="http://127.0.0.1:$SERVER_PORT/crm/"
export CRM_DB_NAME CRM_DB_HOST CRM_DB_PORT CRM_DB_USER CRM_DB_PASS CRM_TEST_BASE_URL
php -S "127.0.0.1:$SERVER_PORT" -t "$ROOT_DIR" > "$SERVER_LOG" 2>&1 &
SERVER_PID=$!
for attempt in $(seq 0 10); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 0 : 1);" 2>/dev/null && break
    sleep 0.5
done

if ! kill -0 "$SERVER_PID" 2>/dev/null; then
    echo "ERROR: PHP dev server failed to start. See $SERVER_LOG" >&2
    cat "$SERVER_LOG" >&2 2>/dev/null || true
    exit 1
fi

FAKE_IMAP_PORT=9145
FAKE_IMAP_PID=""
CRM_PYTHON_BIN="${CRM_PYTHON_BIN:-python3}"
if [ -f "$TEST_DIR/fake_imap_server.py" ]; then
    "$CRM_PYTHON_BIN" "$TEST_DIR/fake_imap_server.py" "$FAKE_IMAP_PORT" >/tmp/fake_imap_$$.log 2>&1 &
    FAKE_IMAP_PID=$!
    for attempt in $(seq 0 10); do
        php -r "exit(@fsockopen('127.0.0.1', $FAKE_IMAP_PORT) ? 0 : 1);" 2>/dev/null && break
        sleep 0.5
    done
fi

if [ "$DRY_RUN" = "1" ]; then
    echo "Dry run - would run ${#SELECTED[@]} tests:"
    for name in "${SELECTED[@]:-}"; do echo "  $name"; done
    exit 0
fi

for name in "${SELECTED[@]:-}"; do
    script="$TEST_DIR/${name}_regression.php"
    [ -f "$script" ] || { echo "[SKIP] $name (script not found)"; continue; }

    reset_db || continue

    TEST_START=$(date +%s%N)
    if php "$script" > /tmp/test_output.txt 2>&1; then
        TEST_END=$(date +%s%N)
        ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $TEST_START) / 1000000000}")
        echo "[OK] $name (${ELAPSED}s)"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
    else
        TEST_END=$(date +%s%N)
        ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $TEST_START) / 1000000000}")
        echo "[RETRY] $name (${ELAPSED}s)"
        reset_db
        TEST_START=$(date +%s%N)
        if php "$script" > /tmp/test_output.txt 2>&1; then
            TEST_END=$(date +%s%N)
            ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $TEST_START) / 1000000000}")
            echo "[OK] $name (retry) (${ELAPSED}s)"
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
        else
            TEST_END=$(date +%s%N)
            ELAPSED=$(awk "BEGIN {printf \"%.3f\", ($TEST_END - $TEST_START) / 1000000000}")
            echo "[FAIL] $name (${ELAPSED}s)"
            tail -5 /tmp/test_output.txt
            FAILED=$((FAILED + 1))
            FAILED_NAMES+=("$name")
            FAILED_SET["$name"]=1
            TEST_MESSAGES+=("$(tail -20 /tmp/test_output.txt | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g')")
        fi
    fi
    TEST_TIMES+=("$ELAPSED")
    TEST_NAMES_RUN+=("$name")
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
[ ${#FAILED_NAMES[@]} -gt 0 ] && echo "Failed tests: ${FAILED_NAMES[*]:-}"

if [ "$SLOWEST" -gt 0 ] && [ ${#TEST_TIMES[@]} -gt 0 ]; then
    echo ""
    echo "Slowest tests:"
    for ((i=0; i<${#TEST_TIMES[@]}; i++)); do
        echo "${TEST_TIMES[$i]} ${TEST_NAMES_RUN[$i]}"
    done | sort -rn | head -n "$SLOWEST" | while read -r t n; do
        echo "  $n (${t}s)"
    done
fi

[ "$FAILED" -gt 0 ] && exit 1
exit 0
