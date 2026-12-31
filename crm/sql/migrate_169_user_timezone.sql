-- Add timezone column to notification_user_settings for timezone-aware quiet hours
ALTER TABLE notification_user_settings
  ADD COLUMN IF NOT EXISTS timezone varchar(50) DEFAULT NULL AFTER quiet_hours_end;
