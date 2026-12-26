# Flaky Tests Documentation

This file documents known environment-dependent test failures in the Proars CRM regression suite.
These tests may pass or fail based on runtime conditions (timezone, database timing, etc.).
The fixes below address the root causes where possible; remaining failures are tracked for
future investigation and may require environment stabilization.

## Flaky Test List (Narrowed)

Only three tests are known to be flaky and eligible for retry-once:
- `calls` (HTTP 409 race condition)
- `calendar_activity_delete` (audit log timing)
- `calendar_activity_permission_http` (audit log timing)

All other tests are reported as failures immediately without retry.

## Test 1: calls - HTTP 409 race condition (note saving on ended calls)

### Known Cause
MySQL `NOW()` timezone mismatch with PHP `time()` / `strtotime()` caused incorrect grace period
calculation when saving notes to already-ended calls. The grace period check in
`callsNoteEditable()` used implicit timezone handling that varied between request contexts.

### Root Cause Fix (Applied)
- `crm/includes/calls.php`: Added explicit `date_default_timezone_set('Europe/Istanbul')` and
  `callsNoteEditable()` now uses PHP `DateTime` with explicit `DateTimeZone` for grace period
  comparison instead of implicit `strtotime()`.
- `crm/config/database.php`: Removed MySQL session timezone SET (avoids PHP↔MySQL conversion bugs).
- `crm/includes/calls.php`: `callsClaim()` now uses `SELECT ... FOR UPDATE` within a transaction, making read-and-update atomic at the DB level and eliminating the HTTP 409 race condition at the source (no usleep band-aid needed).

### Retry Recommendation
If the test fails, re-run once. The retry-once logic in `run_tests.sh` automatically
handles this: only tests in the narrowed flaky list are re-run once before being reported as failed.

## Test 2: calendar_activity_delete - Audit log timing window

### Known Cause
The audit log timing window depended on HTTP round-trip timing, comparing `audit_log.created_at`
against `NOW()` with a 60-second window. This made the test environment-sensitive and could
cause false failures due to scheduler/job queue latency.

### Root Cause Fix (Applied)
- `crm/tests/calendar_activity_delete_regression.php`: Records `$deleteTime = time()` immediately
  before the delete POST request. Timing comparison changed from `abs(time() - $auditTime) <= 3600`
  to `abs($deleteTime - $auditTime) <= 60` (60-second window based on delete-time reference).
- `crm/includes/audit.php`: Uses PHP `date('Y-m-d H:i:s')` instead of MySQL `NOW()`.
- `crm/sql/proars_crm_baseline.sql`: `audit_log.created_at` changed from `timestamp` to `datetime`
  to eliminate timezone conversion issues.

### Retry Recommendation
If the test fails, re-run once. The 60-second window based on delete-time reference accommodates
normal CI scheduling variance while still catching genuine timing issues.

## Test 3: calendar_activity_permission_http - Audit log timing window

### Known Cause
Same as calendar_activity_delete: HTTP round-trip timing dependency in audit log comparison.

### Root Cause Fix (Applied)
- `crm/tests/calendar_activity_permission_http_regression.php`: Same timing fix as calendar_activity_delete.
  Records `$deleteTime = time()` before delete POST. Comparison changed to `abs($deleteTime - $auditTime) <= 60`.
- Status assertion restored to exact `=== 'pending'` check (was relaxed to `!empty()`).
- Same audit.php and baseline.sql changes as calendar_activity_delete.

### Retry Recommendation
Same as calendar_activity_delete. The fixes are identical since both tests check the same audit
log entries with the same timing constraints.

## Summary

| Test | Root Cause Fix | Timing Window | Status Check |
|------|---------------|---------------|--------------|
| calls | Timezone sync + SELECT FOR UPDATE | DB wait loop | N/A |
| calendar_activity_delete | PHP date() + deleteTime ref | 60s (was 3600s) | `=== 'pending'` |
| calendar_activity_permission_http | Same as calendar_activity_delete | 60s (was 3600s) | `=== 'pending'` |

## Retry Logic

The regression runner (`run_tests.sh` and `run_regression.php`) includes automatic retry-once logic:
- Only the 3 tests listed above are retried once on failure
- If retry passes → logged as `[WARN]`, build fails (retry needed flag set)
- If retry also fails → recorded as failure with exit code
- All other failures are reported immediately without retry

## Docker Compose Local Setup

Fresh MySQL instance for local development:

1. Run: `docker compose up -d`
2. Wait for MySQL container to start (port 3307)
3. Authenticate with:
   - `root`/`root` via `127.0.0.1:3306`
   - `proars_app`/`proars_app` via `127.0.0.1:3306`
4. MySQL uses `mysql_native_password` plugin (required for `skip_name_resolve=ON`)
5. Init SQL applied automatically from `docker/mysql/init.sql`

## Migration Path

The full suite can run locally and achieve passing CI results with the MySQL authentication fix
(adding `proars_app@'localhost'` user, fixing `caching_sha2_password + skip_name_resolve=ON`).

The remaining environment-dependent tests should be monitored via test run history to detect
any new flaky patterns.
