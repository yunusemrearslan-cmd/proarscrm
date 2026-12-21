-- ============================================================
-- Rollback for migrate_127_portal_viewer_tickets_create.php
-- Reverts the portal_role_capabilities seed default change
-- ============================================================

-- Re-apply the old seed default (allowed = 1) for viewer.tickets.create
UPDATE portal_role_capabilities SET allowed = 1, updated_at = NOW()
WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create' AND allowed = 0;
