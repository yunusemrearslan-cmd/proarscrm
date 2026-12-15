-- migration_063: enforce minimum dashboard_refresh_interval = 30 seconds
DROP TRIGGER IF EXISTS tr_dashboard_refresh_min;
DELIMITER //
CREATE TRIGGER tr_dashboard_refresh_min
BEFORE UPDATE ON `settings`
FOR EACH ROW
BEGIN
    IF NEW.setting_key = 'dashboard_refresh_interval' AND NEW.setting_value < 30 THEN
        SET NEW.setting_value = 30;
    END IF;
END;
//
DELIMITER ;
