#!/usr/bin/env bash
set -uo pipefail

CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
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
TEMPLATE_SOURCE="${CRM_TEMPLATE_SOURCE:-baseline}"
TEMPLATE_BUILT_THIS_RUN=0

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
        --fresh-template) TEMPLATE_SOURCE="fresh" ;;
        *) POSITIONAL+=("$arg") ;;
    esac
done
case "$TEMPLATE_SOURCE" in
    fresh|baseline) ;;
    *) echo "ERROR: CRM_TEMPLATE_SOURCE must be 'baseline' or 'fresh'." >&2; exit 1 ;;
esac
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

CRED_FILE=$(mktemp)
SERVER_PID=""
PASSED=0; FAILED=0; SKIPPED=0; RETRY_NEEDED=0
FAILED_NAMES=(); TEST_TIMES=(); TEST_MESSAGES=(); TEST_NAMES_RUN=()
declare -A FAILED_SET=()

cleanup() {
    if [ "${KEEP_DB:-0}" != "1" ]; then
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

CRM_DB_ADMIN_PASS_ESC="${CRM_DB_ADMIN_PASS//\/\\}"
CRM_DB_ADMIN_PASS_ESC="${CRM_DB_ADMIN_PASS_ESC//\"/\\\"}"
printf '[client]
host=%s
port=%s
user=%s
password="%s"
'     "$CRM_DB_HOST" "$CRM_DB_PORT" "$CRM_DB_ADMIN_USER" "$CRM_DB_ADMIN_PASS_ESC" > "$CRED_FILE"

run_template_migration() {
    CRM_DB_NAME="$TEMPLATE_DB" CRM_DB_HOST="$CRM_DB_HOST" CRM_DB_PORT="$CRM_DB_PORT" \
    CRM_DB_USER="$CRM_DB_ADMIN_USER" CRM_DB_PASS="$CRM_DB_ADMIN_PASS" \
        php "$ROOT_DIR/crm/sql/run_migration.php" "$@"
}

grant_app_user() {
    local db="$1"
    [ "$CRM_DB_USER" = "$CRM_DB_ADMIN_USER" ] && return 0
    local sql_file
    sql_file=$(mktemp)
    {
        echo "CREATE USER IF NOT EXISTS '$CRM_DB_USER'@'localhost' IDENTIFIED BY '$CRM_DB_PASS';"
        echo "CREATE USER IF NOT EXISTS '$CRM_DB_USER'@'%' IDENTIFIED BY '$CRM_DB_PASS';"
        echo "GRANT ALL PRIVILEGES ON \`$db\`.* TO '$CRM_DB_USER'@'localhost';"
        echo "GRANT ALL PRIVILEGES ON \`$db\`.* TO '$CRM_DB_USER'@'%';"
        echo "FLUSH PRIVILEGES;"
    } > "$sql_file"
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" < "$sql_file" >/dev/null
    local rc=$?
    rm -f "$sql_file"
    return $rc
}

build_template_from_schema() {
    local schema_file="$ROOT_DIR/crm/sql/proars_crm_schema_fresh.sql"
    if [ ! -f "$schema_file" ]; then
        echo "ERROR: fresh schema not found: $schema_file" >&2
        return 1
    fi
    echo "Building template database '$TEMPLATE_DB' from schema_fresh.sql + migrations..."
    # DEFINER clauses fail for non-root QA users; strip them like migrate_check.sh does.
    if ! sed -E 's@/\*![0-9]+[[:space:]]+DEFINER=[^*]+\*/@@Ig; s@DEFINER[[:space:]]*=[[:space:]]*[^ ]+@@Ig' "$schema_file" \
        | "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$TEMPLATE_DB"; then
        echo "ERROR: failed to import fresh schema into $TEMPLATE_DB" >&2
        return 1
    fi
    # run_migration.php orders 026_email_snooze after 111/119 (mail_messages).
    # 070_purchase_demo_seed runs before 070_remove_demo_seed and leaves no demo data.
    if ! run_template_migration --all \
        --skip=migrate_local_001_missing_tables.sql; then
        echo "ERROR: migration run failed while building $TEMPLATE_DB" >&2
        return 1
    fi
}

build_template() {
    local table_count
    # Within a single run, reuse the already-built template.
    if [ "${TEMPLATE_BUILT_THIS_RUN:-0}" = "1" ]; then
        return 0
    fi
    # Fresh mode never reuses a template from a previous run.
    if [ "$TEMPLATE_SOURCE" != "fresh" ]; then
        table_count=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB' AND table_type='BASE TABLE'")
        if [ "${table_count:-0}" -gt 0 ]; then
            TEMPLATE_BUILT_THIS_RUN=1
            return 0
        fi
    fi
    if ! "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`; CREATE DATABASE \`$TEMPLATE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"; then
        echo "ERROR: failed to create template database $TEMPLATE_DB" >&2
        return 1
    fi
    grant_app_user "$TEMPLATE_DB" || { echo "ERROR: failed to grant app user on $TEMPLATE_DB" >&2; return 1; }
    if [ "$TEMPLATE_SOURCE" = "fresh" ]; then
        if ! build_template_from_schema; then
            "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
            return 1
        fi
    else
        echo "Building template database '$TEMPLATE_DB' from $CRM_BASELINE_DUMP..."
        if ! "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" "$TEMPLATE_DB" < "$ROOT_DIR/$CRM_BASELINE_DUMP"; then
            echo "ERROR: failed to import baseline into $TEMPLATE_DB" >&2
            "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$TEMPLATE_DB\`;" >/dev/null 2>&1
            return 1
        fi
    fi
    table_count=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEMPLATE_DB' AND table_type='BASE TABLE'")
    if [ "${table_count:-0}" -eq 0 ]; then
        echo "ERROR: template database $TEMPLATE_DB has no base tables" >&2
        return 1
    fi
    TEMPLATE_BUILT_THIS_RUN=1
    return 0
}

reset_db() {
    if ! build_template; then
        echo "ERROR: template build failed" >&2
        return 1
    fi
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
    grant_app_user "$CRM_DB_NAME" || { echo "ERROR: failed to grant app user on $CRM_DB_NAME" >&2; return 1; }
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

if [ "$DRY_RUN" = "1" ]; then
    echo "Dry run - would run ${#SELECTED[@]} tests:"
    for name in "${SELECTED[@]:-}"; do echo "  $name"; done
    exit 0
fi

if ! build_template; then
    exit 1
fi

# Flaky test list: calls, calendar_delete, calendar_permission
# These are the only tests retried once on failure.
# To add/remove flaky tests: edit the FLAKY_TESTS array and FLAKY_TESTS.md manually.
FLAKY_TESTS=("calls" "calendar_delete" "calendar_permission")

# Run a single test with optional flaky retry.
run_test() {
    local name="$1" script="$2"
    reset_db || return 1
    TEST_START=$(date +%s%N)
    if timeout "$TEST_TIMEOUT" php "$script" > /tmp/test_output.txt 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
        TEST_MESSAGES+=("")
        record_time "$TEST_START"
        TEST_NAMES_RUN+=("$name")
        return 0
    fi
    if [[ " ${FLAKY_TESTS[*]} " == *" $name "* ]]; then
        # Retry once for known flaky tests
        echo "[RETRY] $name testi ilk calisma basarisiz, bir kez deneme yapiliyor..."
        reset_db
        if timeout "$TEST_TIMEOUT" php "$script" > /tmp/test_output.txt 2>&1; then
            echo "[WARN] $name testi denemede gecti ama flakili gosterilmek icin build durduruluyor."
            PASSED=$((PASSED + 1))
            TEST_MESSAGES+=("")
            RETRY_NEEDED=1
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
    [ -f "$script" ] || { echo "[SKIP] $name (script not found)"; SKIPPED=$((SKIPPED + 1)); continue; }

    run_test "$name" "$script" || true
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
echo "Skipped: $SKIPPED"
[ ${#FAILED_NAMES[@]} -gt 0 ] && echo "Failed tests: ${FAILED_NAMES[*]:-}"

[ "$FAILED" -gt 0 ] || [ "$RETRY_NEEDED" -gt 0 ] && exit 1
exit 0
