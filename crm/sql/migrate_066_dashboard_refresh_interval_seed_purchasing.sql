-- ============================================================
-- Proars CRM - Migration 066: Dashboard refresh interval (purchasing)
-- ==========================================================--
-- Idempotent: INSERT IGNORE so running multiple times is safe.
-- Seeds the default dashboard_refresh_interval setting (seconds) for
-- the purchasing module. Default 300 (5 minutes).
-- ------------------------------------------------------------
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'purchasing');
-- ------------------------------------------------------------