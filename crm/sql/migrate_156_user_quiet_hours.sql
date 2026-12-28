-- Per-user quiet hours stored in notification_preferences (sentinel row event=__quiet_hours__).
ALTER TABLE notification_preferences
    ADD COLUMN quiet_hours_start TINYINT NULL DEFAULT NULL,
    ADD COLUMN quiet_hours_end TINYINT NULL DEFAULT NULL;
