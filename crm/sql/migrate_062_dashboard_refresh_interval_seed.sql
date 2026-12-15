-- migration_062: seed dashboard_refresh_interval = 300 seconds
-- idempotent, so running multiple times is safe
INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'general')
ON DUPLICATE KEY UPDATE `setting_value` = '300';
