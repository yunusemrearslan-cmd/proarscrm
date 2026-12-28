#!/usr/bin/env bash
set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-localhost}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
if [ -z "${CRM_DB_NAME:-}" ]; then CRM_DB_NAME="proars_crm_qa_$$"; fi

assert_test_db_safe() {
    case "$1" in
        proars_crm_qa|proars_crm_qa_*|proars_crm_test|proars_crm_test_*|proars_crm_restore_test|proars_crm_restore_test_*) return 0 ;;
        *) echo "GÜVENLİK: Test veritabanı adı reddedildi: '$1' (proars_crm_qa... olmalı). Canlı proars_crm'ye dokunulmaz." >&2; return 1 ;;
    esac
}
assert_test_db_safe "$CRM_DB_NAME" || exit 2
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

# Startup check: PHP must be on PATH.
if ! command -v php >/dev/null 2>&1; then
    echo "ERROR: required tool 'php' not found on PATH." >&2
    exit 1
fi
if [ -z "$CRM_MYSQL_BIN" ]; then
    echo "ERROR: mysql client not found. Set CRM_MYSQL_BIN." >&2
    exit 1
fi
TEMPLATE_DB="${CRM_DB_NAME}_tpl"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
LOCK_FILE="/tmp/proars_regression_${CRM_DB_NAME}.lock"
if [ -f "$LOCK_FILE" ]; then
    OLD_PID=$(cat "$LOCK_FILE" 2>/dev/null)
    if [ -n "$OLD_PID" ] && kill -0 "$OLD_PID" 2>/dev/null; then
        echo "ERROR: another run is active (PID $OLD_PID)." >&2
        exit 1
    fi
fi
echo $$ > "$LOCK_FILE"
trap 'rm -f "$LOCK_FILE"' EXIT INT TERM
TEST_DIR="$ROOT_DIR/crm/tests"
TEST_LIST_FILE="$TEST_DIR/test_list.txt"

[ -f "$TEST_LIST_FILE" ] || { echo "ERROR: test_list.txt not found." >&2; exit 1; }
mapfile -t ALL_TESTS < <(grep -v "^[[:space:]]*$" "$TEST_LIST_FILE")

# Parse optional flags.
POSITIONAL=()
JUNIT_FLAG=""
DRY_RUN=0
KEEP_DB=0
TEST_TIMEOUT="${TEST_TIMEOUT:-120}"
for arg in "$@"; do
    case "$arg" in
        --junit) JUNIT_FLAG="1" ;;
        --junit=*) JUNIT_FLAG="${arg#--junit=}" ;;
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

RUN_START_NS=$(date +%s%N)
CRED_FILE=$(mktemp)
SERVER_PID=""
PASSED=0; FAILED=0; SKIPPED=0
FAILED_NAMES=(); TEST_TIMES=(); TEST_MESSAGES=(); TEST_NAMES_RUN=()
declare -A FAILED_SET=()
declare -a RETRY_NAMES=()
declare -a SKIPPED_NAMES=()

to_json_array() {
    local result="[" first=1
    for item in "$@"; do
        if [ $first -eq 1 ]; then first=0; else result+=", "; fi
        result+="\"$item\""
    done
    result+="]"
    printf '%s' "$result"
}

write_qa_history() {
    local duration_ms=$(( ($(date +%s%N) - RUN_START_NS) / 1000000 ))
    local timestamp
    timestamp=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    local failed_json skipped_json retried_json
    failed_json=$(to_json_array "${FAILED_NAMES[@]}")
    skipped_json=$(to_json_array "${SKIPPED_NAMES[@]}")
    retried_json=$(to_json_array "${RETRY_NAMES[@]}")
    local historyFile="${CRM_TEST_HISTORY_FILE:-/tmp/qa_test_history.json}"
    cat > "$historyFile" << EOF
[
    {
        "failed_tests": $failed_json,
        "skipped_tests": $skipped_json,
        "retried_tests": $retried_json,
        "duration_ms": $duration_ms,
        "passed": $PASSED,
        "failed": $FAILED,
        "timestamp": "$timestamp",
        "leak_count": null,
        "shard": ${SHARD_INDEX:-0},
        "shard_total": ${SHARD_TOTAL:-1}
    }
]
EOF
}

cleanup() {
    if [ "${KEEP_DB:-0}" != "1" ] && assert_test_db_safe "$CRM_DB_NAME" && assert_test_db_safe "$TEMPLATE_DB"; then
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    fi
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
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
                if [[ " ${RETRY_NAMES[*]} " == *" $TNAME "* ]]; then
                    echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\">"
                    echo "      <warning message=\"passed on retry\"/>"
                    echo "    </testcase>"
                else
                    echo "    <testcase name=\"$TNAME\" classname=\"regression.$TNAME\" time=\"$TTIME\"/>"
                fi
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

    write_qa_history
}
trap cleanup EXIT

mysql_option_value() {
    local value="$1"
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//$'\n'/\\n}"
    value="${value//$'\r'/\\r}"
    value="${value//$'\t'/\\t}"
    printf '"%s"' "$value"
}

printf '[client]
host=%s
port=%s
user=%s
password=%s
max_allowed_packet=64M
connect-timeout=30
'     "$(mysql_option_value "$CRM_DB_HOST")" "$CRM_DB_PORT" "$(mysql_option_value "$CRM_DB_ADMIN_USER")" "$(mysql_option_value "$CRM_DB_ADMIN_PASS")" > "$CRED_FILE"

ensure_template() {
    assert_test_db_safe "$CRM_DB_NAME" || return 1
    assert_test_db_safe "$TEMPLATE_DB" || return 1
    TT=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$TEMPLATE_DB'")
    TC=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB' AND table_type='BASE TABLE'")
    if [ "${TC:-0}" -eq 0 ]; then
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;"
        "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        local attempt
        for attempt in 1 2 3; do
            if "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$TEMPLATE_DB" < "$ROOT_DIR/crm/sql/proars_crm_baseline.sql"; then
                return 0
            fi
            sleep 1
            "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`; CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        done
        echo "ERROR: template baseline import failed" >&2
        return 1
    fi
    return 0
}

reset_db() {
    assert_test_db_safe "$CRM_DB_NAME" || return 1
    assert_test_db_safe "$TEMPLATE_DB" || return 1
    ensure_template || return 1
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
    assert_test_db_safe "$CRM_DB_NAME" || return 1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; CREATE DATABASE \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    local rc=1 attempt
    for attempt in 1 2 3; do
        if "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" < "$SQL_FILE"; then
            rc=0
            break
        fi
        sleep 1
    done
    rm -f "$SQL_FILE"
    if [ "$rc" -ne 0 ]; then
        echo "ERROR: reset failed (rc=$rc)" >&2
        return 1
    fi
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

if [ "$DRY_RUN" = "1" ]; then
    echo "Dry run - would run ${#SELECTED[@]} tests:"
    for name in "${SELECTED[@]:-}"; do echo "  $name"; done
    exit 0
fi

# Flaky test list: calls, calendar_delete, calendar_permission
# These are the only tests retried once on failure.
# To add/remove flaky tests: edit the FLAKY_TESTS array and FLAKY_TESTS.md manually.
FLAKY_TESTS=("calls" "calendar_delete" "calendar_permission")

# Run a single test with optional flaky retry.
run_test() {
    local name="$1" script="$2"
    TEST_START=$(date +%s%N)
    if ! reset_db; then
        echo "[FAIL] $name (DB reset failed)"
        FAILED=$((FAILED + 1))
        FAILED_NAMES+=("$name")
        FAILED_SET["$name"]=1
        TEST_MESSAGES+=("DB reset failed")
        record_time "$TEST_START"
        TEST_NAMES_RUN+=("$name")
        return 1
    fi
    if timeout "$TEST_TIMEOUT" php "$script" > /tmp/test_output.txt 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
        record_time "$TEST_START"
        TEST_NAMES_RUN+=("$name")
        return 0
    fi
    if [[ " ${FLAKY_TESTS[*]} " == *" $name "* ]]; then
        echo "[RETRY] $name"
        reset_db
        if timeout "$TEST_TIMEOUT" php "$script" > /tmp/test_output.txt 2>&1; then
            echo "[WARN] $name passed on retry"
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
            RETRY_NAMES+=("$name")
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
    [ -f "$script" ] || { echo "[SKIP] $name (script not found)"; SKIPPED=$((SKIPPED + 1)); SKIPPED_NAMES+=("$name"); continue; }

    run_test "$name" "$script" || true
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
echo "Skipped: $SKIPPED"
[ ${#FAILED_NAMES[@]} -gt 0 ] && echo "Failed tests: ${FAILED_NAMES[*]:-}"
[ ${#RETRY_NAMES[@]} -gt 0 ] && echo "Warning: ${RETRY_NAMES[*]}"

[ "$FAILED" -gt 0 ] && exit 1
[ ${#RETRY_NAMES[@]} -gt 0 ] && exit 1
exit 0
