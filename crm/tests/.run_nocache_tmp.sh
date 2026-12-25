#!/usr/bin/env bash
set -uo pipefail

ROOT_DIR="/c/Users/yunemar/Documents/Proars CRM"
TEST_DIR="$ROOT_DIR/crm/tests"
CRM_DB_HOST="${CRM_DB_HOST:-127.0.0.1}"
CRM_DB_PORT="${CRM_DB_PORT:-3307}"
CRM_DB_NAME="${CRM_DB_NAME:-proars_crm_qa}_nocache_$$"
CRM_DB_USER="${CRM_DB_USER:-root}"
CRM_DB_PASS="${CRM_DB_PASS:-}"
CRM_DB_ADMIN_USER="${CRM_DB_ADMIN_USER:-root}"
CRM_DB_ADMIN_PASS="${CRM_DB_ADMIN_PASS:-}"
CRM_MYSQL_BIN="/c/xampp/mysql/bin/mysql.exe"
BASELINE="$ROOT_DIR/crm/sql/proars_crm_baseline.sql"
RUNDIR="$(mktemp -d /tmp/qa_nocache_XXXXXX)"
OUTPUT_FILE="$RUNDIR/test_output.txt"
SERVER_PORT=8150
IMAP_A=9243
IMAP_B=9245
CRED_FILE="$RUNDIR/client.cnf"
SERVER_PID=""
IMAP_A_PID=""
IMAP_B_PID=""

printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' \
    "$CRM_DB_HOST" "$CRM_DB_PORT" "$CRM_DB_ADMIN_USER" "$CRM_DB_ADMIN_PASS" > "$CRED_FILE"

cleanup() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`;" >/dev/null 2>&1 || true
    [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true
    [ -n "$IMAP_A_PID" ] && kill "$IMAP_A_PID" 2>/dev/null || true
    [ -n "$IMAP_B_PID" ] && kill "$IMAP_B_PID" 2>/dev/null || true
    rm -rf "$RUNDIR"
}
trap cleanup EXIT

reset_db() {
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -e "DROP DATABASE IF EXISTS \`$CRM_DB_NAME\`; CREATE DATABASE \`$CRM_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1
    "$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" --force "$CRM_DB_NAME" < "$BASELINE" >/dev/null 2>&1
    local count
    count=$("$CRM_MYSQL_BIN" --defaults-extra-file="$CRED_FILE" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$CRM_DB_NAME'" 2>/dev/null)
    if [ -z "$count" ] || [ "$count" -lt 10 ] 2>/dev/null; then
        echo "ERROR: reset failed ($count tables)" >&2
        return 1
    fi
    return 0
}

mapfile -t ALL_TESTS < <(tr -d '\r' < "$TEST_DIR/test_list.txt")
if [ $# -gt 0 ]; then
    SELECTED=("$@")
else
    SELECTED=("${ALL_TESTS[@]}")
fi

rm -rf "$RUNDIR"/tmp && mkdir -p "$RUNDIR/tmp"
WINTMP="$(cygpath -w "$RUNDIR/tmp")"
export TMP="$WINTMP" TEMP="$WINTMP"
export CRM_DB_HOST CRM_DB_PORT CRM_DB_NAME CRM_DB_USER CRM_DB_PASS
export CRM_TEST_BASE_URL="http://127.0.0.1:$SERVER_PORT/crm/"

php -S "127.0.0.1:$SERVER_PORT" -t "$ROOT_DIR" > "$RUNDIR/server.log" 2>&1 &
SERVER_PID=$!
for i in $(seq 0 20); do
    php -r "exit(@fsockopen('127.0.0.1', $SERVER_PORT) ? 0 : 1);" 2>/dev/null && break
    sleep 0.25
done

PYBIN="$(command -v python3 || command -v python || echo python)"
"$PYBIN" "$TEST_DIR/fake_imap_server.py" "$IMAP_A" > "$RUNDIR/imap_a.log" 2>&1 &
IMAP_A_PID=$!
"$PYBIN" "$TEST_DIR/fake_imap_server.py" "$IMAP_B" > "$RUNDIR/imap_b.log" 2>&1 &
IMAP_B_PID=$!
for p in "$IMAP_A" "$IMAP_B"; do
    for i in $(seq 0 20); do
        php -r "exit(@fsockopen('127.0.0.1', $p) ? 0 : 1);" 2>/dev/null && break
        sleep 0.25
    done
done

PASSED=0
FAILED=0
FAILED_NAMES=()
echo "RUN_DB=$CRM_DB_NAME SERVER_PORT=$SERVER_PORT IMAP_A=$IMAP_A IMAP_B=$IMAP_B"
for name in "${SELECTED[@]}"; do
    script="$TEST_DIR/${name}_regression.php"
    if [ ! -f "$script" ]; then
        echo "[SKIP] $name (script not found)"
        continue
    fi
    reset_db || continue
    args=()
    case "$name" in
        email_imap_folder|email_imap_sync_read) args=("$IMAP_A") ;;
        email_sync_save_failure|email_sync_save_failure_repeat) args=("$IMAP_B") ;;
    esac
    start=$(date +%s)
    if php "$script" "${args[@]}" > "$OUTPUT_FILE" 2>&1; then
        echo "[OK] $name"
        PASSED=$((PASSED + 1))
    else
        echo "[FAIL] $name"
        tail -8 "$OUTPUT_FILE"
        FAILED=$((FAILED + 1))
        FAILED_NAMES+=("$name")
    fi
    end=$(date +%s)
    echo "  $name $((end - start))s"
done

echo ""
echo "=== SUMMARY ==="
echo "Passed: $PASSED"
echo "Failed: $FAILED"
echo "Total: $((PASSED + FAILED))"
if [ ${#FAILED_NAMES[@]} -gt 0 ]; then
    echo "Failed tests: ${FAILED_NAMES[*]}"
    exit 1
fi
exit 0
