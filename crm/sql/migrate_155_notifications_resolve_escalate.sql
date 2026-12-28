-- Auto-resolve / escalation support for in-app notifications.
ALTER TABLE notifications
    ADD COLUMN resolved_at DATETIME NULL DEFAULT NULL AFTER is_read,
    ADD COLUMN escalated_at DATETIME NULL DEFAULT NULL AFTER resolved_at;
CREATE INDEX idx_notifications_unresolved_critical ON notifications (is_read, resolved_at, escalated_at, created_at);