#!/usr/bin/env bash
# Smoke test: run the regression runner with one test and verify exit 0.
set -euo pipefail

export CRM_TEST_PORT="${CRM_TEST_PORT:-8105}"

php crm/tests/run_regression.php secrets
rc=$?

if [ "$rc" -ne 0 ]; then
    echo "FAIL: runner exited $rc" >&2
    exit 1
fi

echo "OK: smoke test passed"
exit 0