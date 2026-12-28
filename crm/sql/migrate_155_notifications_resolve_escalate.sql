-- Auto-resolve support for in-app notifications.
ALTER TABLE notifications
    ADD COLUMN resolved_at DATETIME NULL DEFAULT NULL AFTER is_read;
