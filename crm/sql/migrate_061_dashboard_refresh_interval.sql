-- migration_061: seed dashboard_refresh_interval setting
-- idempotent: INSERT IGNORE so running multiple times is safe
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('dashboard_refresh_interval', '300', 'general');

-- ensure minimum refresh interval of 15 seconds
DROP TRIGGER IF EXISTS tr_dashboard_refresh_min;
DELIMITER //
CREATE TRIGGER tr_dashboard_refresh_min
BEFORE UPDATE ON `settings`
FOR EACH ROW
BEGIN
    IF NEW.setting_key = 'dashboard_refresh_interval' AND NEW.setting_value < 15 THEN
        SET NEW.setting_value = 15;
    END IF;
END;
//
DELIMITER ;
