-- ============================================================
-- Proars CRM - Migration 065: Dashboard refresh interval (purchasing)
-- ==========================================================--
-- Idempotent: INSERT IGNORE so running multiple times is safe.
-- Adds the dashboard_refresh_interval setting (seconds) for the
-- purchasing module. Default 300 (5 minutes).
-- ------------------------------------------------------------
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'purchasing');
-- ------------------------------------------------------------
