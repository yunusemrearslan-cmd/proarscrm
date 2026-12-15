-- migrate_069: Seed dashboard_refresh_interval for purchasing group
-- AND remove four dead vendor settings that were introduced in migrate_014
-- but are now unused by the codebase.
--
-- Idempotent:
--   • INSERT ... ON DUPLICATE KEY UPDATE for the setting seed
--   • DELETE is safe on repeated runs (no rows = no error)
--
-- Note: A trigger tr_dashboard_refresh_min existed that enforced
--   a minimum of 30 seconds on dashboard_refresh_interval.  The
--   trigger definition could not be automatically recreated in this
--   environment (definer syntax issue).  If the 30s minimum rule is
--   required, recreate it manually after running this migration.
--
-- 1. Seed dashboard_refresh_interval = 300 seconds (5 min)
--    in the 'purchasing' group.  ON DUPLICATE KEY UPDATE so running
--    multiple times always sets the value to 300.
-- -----------------------------------------------------------
INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'purchasing')
ON DUPLICATE KEY UPDATE `setting_value` = '300';

-- -----------------------------------------------------------
-- 2. Remove four vendor settings that migrate_014 seeded
--    but are now unreferenced in the purchase module code:
--      high_risk_delay_pct , auto_archive_old_pos ,
--      vendor_retention_days , payment_reminder_days
--    (DELETE is safe on repeated runs — no rows = no error.)
-- -----------------------------------------------------------
DELETE FROM settings
WHERE setting_key IN (
    'high_risk_delay_pct',
    'auto_archive_old_pos',
    'vendor_retention_days',
    'payment_reminder_days'
);