ALTER TABLE notification_preferences ADD COLUMN timezone varchar(64) DEFAULT NULL AFTER quiet_hours_end;
