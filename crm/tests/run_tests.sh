#!/usr/bin/env bash
# Compatibility entry point for the regression suite.
# Retry-only passes are warnings in run_regression.php and fail the run.
set -uo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
exec php "$ROOT_DIR/crm/tests/run_regression.php" "$@"
