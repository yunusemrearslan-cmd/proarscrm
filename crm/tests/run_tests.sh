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
CRM_MYSQLDUMP_BIN="${CRM_MYSQLDUMP_BIN:-}"
if [ -z "$CRM_MYSQLDUMP_BIN" ]; then
    case "$CRM_MYSQL_BIN" in
        *mysql.exe) CRM_MYSQLDUMP_BIN="${CRM_MYSQL_BIN%mysql.exe}mysqldump.exe" ;;
        *mysql) CRM_MYSQLDUMP_BIN="${CRM_MYSQL_BIN%mysql}mysqldump" ;;
    esac
    if [ -z "$CRM_MYSQLDUMP_BIN" ] || { [ ! -x "$CRM_MYSQLDUMP_BIN" ] && ! command -v "$CRM_MYSQLDUMP_BIN" >/dev/null 2>&1; }; then
        CRM_MYSQLDUMP_BIN="mysqldump"
    fi
fi
CRM_BASELINE_DUMP="${CRM_BASELINE_DUMP:-crm/sql/proars_crm_baseline.sql}"
TEMPLATE_DB="${CRM_DB_NAME}_tpl"

ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
TEST_DIR="$ROOT_DIR/crm/tests"
TEST_LIST_FILE="$TEST_DIR/test_list.txt"

[ -f "$TEST_LIST_FILE" ] || { echo "ERROR: test_list.txt not found." >&2; exit 1; }
mapfile -t ALL_TESTS < "$TEST_LIST_FILE"
CR=$'\r'
ALL_TESTS=("${ALL_TESTS[@]%$CR}")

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

# Parallel shards need their own port and database.
if [ "$SHARD_TOTAL" -gt 1 ]; then
    if [ "${CRM_TEST_PORT:-8099}" = "8099" ]; then
        CRM_TEST_PORT=$((8099 + SHARD_INDEX))
    fi
    CRM_DB_NAME="${CRM_DB_NAME}_s${SHARD_INDEX}"
    TEMPLATE_DB="${CRM_DB_NAME}_tpl"
fi

CRED_FILE=$(mktemp)
SERVER_PID=""
FAKE_IMAP_PID=""
PASSED=0; FAILED=0
TEST_OUTPUT="/tmp/test_output_$$.txt"
FAILED_NAMES=(); TEST_TIMES=(); TEST_MESSAGES=(); TEST_NAMES_RUN=()
declare -A FAILED_SET=()

write_junit() {
    local JUNIT_FILE="${CRM_JUNIT_FILE:-/tmp/proars_regression_junit.xml}"
    mkdir -p "$(dirname "$JUNIT_FILE")" 2>/dev/null || true
    local tmp="${JUNIT_FILE}.tmp.$$"
    {
        echo '<?xml version="1.0" encoding="UTF-8"?>'
        echo "<testsuites>"
        echo "  <testsuite name=\"regression\" tests=\"${#TEST_NAMES_RUN[@]}\" failures=\"$FAILED\" errors=\"0\" time=\"0\">"
        for ((i=0; i<${#TEST_NAMES_RUN[@]}; i++)); do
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
    } > "$tmp" 2>/dev/null && mv -f "$tmp" "$JUNIT_FILE" || rm -f "$tmp"
}

cleanup() {
    [ "${_CLEANUP_DONE:-0}" = "1" ] && return
    _CLEANUP_DONE=1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1 || true
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
    [ -n "${FAKE_IMAP_PID:-}" ] && kill "$FAKE_IMAP_PID" 2>/dev/null || true
    rm -f "${CRED_FILE:-}" "${TEST_OUTPUT:-}"
    write_junit
}

trap cleanup EXIT
trap 'cleanup; exit 130' INT
trap 'cleanup; exit 143' TERM

printf '[client]
host=%s
port=%s
user=%s
password=%s
'     "$CRM_DB_HOST" "$CRM_DB_PORT" "$CRM_DB_ADMIN_USER" "$CRM_DB_ADMIN_PASS" > "$CRED_FILE"

build_template() {
    [ -f "$ROOT_DIR/$CRM_BASELINE_DUMP" ] || { echo "ERROR: baseline dump not found: $CRM_BASELINE_DUMP" >&2; return 1; }
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1 || { echo "ERROR: template database create failed" >&2; return 1; }
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" --force "$TEMPLATE_DB" < "$ROOT_DIR/$CRM_BASELINE_DUMP" >/dev/null 2>&1 || { echo "ERROR: baseline dump import failed" >&2; return 1; }
}

ensure_template() {
    TT=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$TEMPLATE_DB'" 2>/dev/null)
    [ "$TT" = "1" ] || build_template
}

reset_db() {
    ensure_template
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; CREATE DATABASE \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1 || return 1
    "$CRM_MYSQLDUMP_BIN" --defaults-extra-file="$CRED_FILE" --single-transaction --routines --triggers --events "$TEMPLATE_DB" | "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$CRM_DB_NAME" >/dev/null 2>&1
    MISSING=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT GROUP_CONCAT(t.tname) FROM (SELECT 'users' AS tname UNION ALL SELECT 'customers' UNION ALL SELECT 'quotes' UNION ALL SELECT 'orders' UNION ALL SELECT 'products' UNION ALL SELECT 'activities' UNION ALL SELECT 'tickets' UNION ALL SELECT 'app_modules') t LEFT JOIN information_schema.tables i ON i.table_schema='$CRM_DB_NAME' AND i.table_name=t.tname WHERE i.table_name IS NULL" 2>/dev/null)
    if [ -n "$MISSING" ] && [ "$MISSING" != "NULL" ]; then
        echo "ERROR: core tables missing after reset: $MISSING" >&2
        return 1
    fi
}

SERVER_PORT="${CRM_TEST_PORT:-8099}"
SERVER_LOG="/tmp/proars_server_$$.log"
SERVER_PID=""
# Start our own server and confirm the child is the one that answered,
# so two shards can never share a port by accident.
start_server() {
    php -S "127.0.0.1:$1" -t "$ROOT_DIR" > "$SERVER_LOG" 2>&1 &
    SERVER_PID=$!
    for _ in $(seq 0 20); do
        kill -0 "$SERVER_PID" 2>/dev/null || return 1
        php -r "exit(@fsockopen('127.0.0.1', $1) ? 0 : 1);" 2>/dev/null && return 0
        sleep 0.1
    done
    return 1
}
for attempt in $(seq 0 10); do
    if start_server "$SERVER_PORT"; then break; fi
    SERVER_PORT=$((SERVER_PORT + 1))
done
CRM_TEST_BASE_URL="http://127.0.0.1:$SERVER_PORT/crm/"
export CRM_DB_NAME CRM_DB_HOST CRM_DB_PORT CRM_DB_USER CRM_DB_PASS CRM_TEST_BASE_URL

FAKE_IMAP_PORT="${CRM_FAKE_IMAP_PORT:-$((SERVER_PORT + 1000))}"
export CRM_FAKE_IMAP_PORT="$FAKE_IMAP_PORT"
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

build_template || exit 1

for name in "${SELECTED[@]}"; do
    script="$TEST_DIR/${name}_regression.php"
    [ -f "$script" ] || { echo "[SKIP] $name (script not found)"; continue; }

    if ! reset_db; then
        echo "[FAIL] $name (database reset failed)"
        FAILED=$((FAILED + 1))
        FAILED_NAMES+=("$name")
        FAILED_SET["$name"]=1
        TEST_MESSAGES+=("database reset failed")
        TEST_TIMES+=("0")
        TEST_NAMES_RUN+=("$name")
        continue
    fi

    TEST_START=$(date +%s%N)
    if php "$script" > "$TEST_OUTPUT" 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
    else
        echo "[RETRY] $name"
        if ! reset_db; then
            echo "[FAIL] $name (database reset failed)"
            FAILED=$((FAILED + 1))
            FAILED_NAMES+=("$name")
            FAILED_SET["$name"]=1
            TEST_MESSAGES+=("database reset failed")
            TEST_TIMES+=("0")
            TEST_NAMES_RUN+=("$name")
            continue
        fi
        if php "$script" > "$TEST_OUTPUT" 2>&1; then
            echo "[OK] $name (retry)"
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
        else
            echo "[FAIL] $name"
            tail -5 "$TEST_OUTPUT"
            FAILED=$((FAILED + 1))
            FAILED_NAMES+=("$name")
            FAILED_SET["$name"]=1
            TEST_MESSAGES+=("$(tail -20 "$TEST_OUTPUT" | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g')")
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
[ ${#FAILED_NAMES[@]} -gt 0 ] && echo "Failed tests: ${FAILED_NAMES[*]}"

[ "$FAILED" -gt 0 ] && exit 1
exit 0
