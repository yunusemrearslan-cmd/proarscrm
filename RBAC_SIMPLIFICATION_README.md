# Portal RBAC Simplification

## Summary

This document describes the portal role-based access control (RBAC) simplification work.

## Changes Made

### 1. Removed Fallback Permissions

The `portalRolePermissions()` function previously had a fallback that returned
default permissions when no matching cells were found (`matchedCells === 0`).
This fallback (`portalFallbackRolePermissions`) was removed. Now, if no
permission cells match, the user gets no access.

### 2. Removed Hardcoded Viewer Rule

The `portalCan()` function previously had a hardcoded rule that allowed
`viewer` role to create tickets. This was removed. All permissions are now
managed through the role capability matrix in the database.

### 3. Session User Join Consistency

`portalSessionUser()` was changed from `LEFT JOIN` to `INNER JOIN` with a
`deleted_at IS NULL` filter, matching the logic in `portal/includes/auth.php`.
This ensures deleted users are not loaded as valid session users.

### 4. Order Module Capabilities

Added `approve`, `update`, and `manage` capabilities to the `orders` module:
- `admin`: approve=1, update=1, manage=1
- `editor`: approve=0, update=0, manage=0
- `viewer`: approve=0, update=0, manage=0

These are enforced in `portal/orders.php` and `portal/profile.php` via
`portalOrderActionCapability()` and `portalOrderActionButtons()`.

### 5. RBAC History and Revert

Added `portalRbacHistoryRevertUserRole()` and `portalRbacHistoryRevertCore()`
for viewing and reverting role permission changes and user role assignments.
The revert function validates:
- Target ownership (customer_id match)
- Event type (only `user_role` or `role_capability` allowed)
- Matrix shape (before_data must be a valid permissions matrix)
- Stale data detection (rejects if a newer active history entry exists)

### 6. Admin Verification

The `portal_roles.php` admin permission check now verifies against the
current database role, not the stale session role. This prevents a user
whose admin role was revoked from continuing to access the portal roles page.

## Files Changed

- `crm/includes/portal_rbac.php` - Core RBAC logic
- `crm/modules/settings/portal_roles.php` - Portal roles management page
- `crm/modules/customers/portal.php` - Customer portal account management
- `portal/includes/data.php` - Order capabilities, deleted_at filters
- `portal/includes/layout.php` - Mobile responsive CSS
- `portal/orders.php` - Order capability checks, action buttons
- `portal/profile.php` - Order capability checks, action buttons
- `portal/ticket_detail.php`, `portal/tickets.php` - XSS escaping, module permissions
- `crm/sql/migrate_116_portal_module_rbac.sql` - Seed data update

## Test Results

Full regression suite: 42/0 (all tests pass).
