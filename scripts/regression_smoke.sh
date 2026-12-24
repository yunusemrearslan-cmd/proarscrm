#!/usr/bin/env bash
# Smoke test: run the regression runner with one test and verify exit 0 + valid JUnit XML.
set -euo pipefail

JUNIT_FILE="regression_smoke_junit.xml"
export CRM_JUNIT_FILE="$JUNIT_FILE"
export CRM_TEST_PORT="${CRM_TEST_PORT:-8105}"

php crm/tests/run_regression.php secrets
rc=$?

if [ "$rc" -ne 0 ]; then
    echo "FAIL: runner exited $rc" >&2
    rm -f "$JUNIT_FILE"
    exit 1
fi

if ! php -r "libxml_use_internal_errors(true); \$d=simplexml_load_file('$JUNIT_FILE'); if(\$d===false){exit(1);} if(!isset(\$d->testsuite)){exit(1);} echo 'valid xml'.PHP_EOL;"; then
    echo "FAIL: JUnit XML invalid or missing testsuite" >&2
    rm -f "$JUNIT_FILE"
    exit 1
fi

rm -f "$JUNIT_FILE"
echo "OK: smoke test passed"
exit 0
