-- ============================================================
-- 092 — login_attempts username index
-- ------------------------------------------------------------
-- Failed logins are now also counted per account name.
-- This index keeps that lookup fast during an attack.
-- ============================================================

ALTER TABLE `login_attempts`
    ADD INDEX  `idx_login_username_created` (`username`, `created_at`);
