ALTER TABLE notification_queue ADD COLUMN scheduled_at datetime DEFAULT NULL AFTER next_attempt_at;
