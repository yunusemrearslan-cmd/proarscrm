-- migrate_068: seed dashboard_refresh_interval setting (idempotent)
-- Default 300 seconds (5 minutes) for the purchasing module.
-- INSERT IGNORE so running multiple times is safe.
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'purchasing');