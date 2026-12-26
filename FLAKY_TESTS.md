# Flaky Tests Documentation

This file documents known environment-dependent test failures in the Proars CRM regression suite.
These tests may pass or fail based on runtime conditions (timezone, database timing, etc.).
The fixes below address the root causes where possible; remaining failures are tracked for
future investigation and may require environment stabilization.

## Flaky Test List (Narrowed)

Only three tests are known to be flaky and eligible for retry-once:
- `calls` (HTTP 409 race condition)
- `calendar_delete` (audit log timing)
- `calendar_permission` (audit log timing)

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
- `crm/tests/calls_regression.php`: Added `usleep(100000)` to fix HTTP 409 race condition.

### Retry Recommendation
If the test fails, re-run once. The retry-once logic in `run_tests.sh` automatically
handles this: only tests in the narrowed flaky list are re-run once before being reported as failed.

## Test 2: calendar_delete - Audit log timing window

### Known Cause
The audit log timing window depended on HTTP round-trip timing, comparing `audit_log.created_at`
against `NOW()` with a wide 3600-second window. This made the test environment-sensitive.

### Root Cause Fix (Applied)
- `crm/tests/calendar_activity_delete_regression.php`: Records `$deleteTime = time()` immediately
  before the delete POST request. Timing comparison changed from `abs(time() - $auditTime) <= 3600`
  to `abs($deleteTime - $auditTime) <= 5` (5-second window based on delete-time reference).
- `crm/includes/audit.php`: Uses PHP `date('Y-m-d H:i:s')` instead of MySQL `NOW()`.
- `crm/sql/proars_crm_baseline.sql`: `audit_log.created_at` changed from `timestamp` to `datetime`
  to eliminate timezone conversion issues.

### Retry Recommendation
If the test fails, re-run once. The 5-second window based on delete-time reference eliminates
HTTP round-trip timing dependency.

## Test 3: calendar_permission - Audit log timing window

### Known Cause
Same as calendar_delete: HTTP round-trip timing dependency in audit log comparison.

### Root Cause Fix (Applied)
- `crm/tests/calendar_activity_permission_http_regression.php`: Same timing fix as calendar_delete.
  Records `$deleteTime = time()` before delete POST. Comparison changed to `abs($deleteTime - $auditTime) <= 5`.
- Status assertion restored to exact `=== 'pending'` check (was relaxed to `!empty()`).
- Same audit.php and baseline.sql changes as calendar_delete.

### Retry Recommendation
Same as calendar_delete. The fixes are identical since both tests check the same audit
log entries with the same timing constraints.

## Summary

| Test | Root Cause Fix | Timing Window | Status Check |
|------|---------------|---------------|--------------|
| calls | Timezone sync + usleep(100ms) | DB wait loop | N/A |
| calendar_delete | PHP date() + deleteTime ref | 5s (was 3600s) | `=== 'pending'` |
| calendar_permission | Same as calendar_delete | 5s (was 3600s) | `=== 'pending'` |

## Retry Logic

The regression runner (`run_tests.sh` and `run_regression.php`) includes automatic retry-once logic:
- Only the 3 tests listed above are retried once on failure
- If retry passes → logged as `[WARN]`, build fails (retry needed flag set)
- If retry also fails → recorded as failure with exit code
- All other failures are reported immediately without retry

## Migration Path

The full suite can run locally and achieve passing CI results with the MySQL authentication fix
(adding `proars_app@'localhost'` user, fixing `caching_sha2_password + skip_name_resolve=ON`).

The remaining environment-dependent tests should be monitored via test run history to detect
any new flaky patterns.
