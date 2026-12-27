-- Track whether an in-app notification was included in a daily digest email.
ALTER TABLE notifications ADD COLUMN digest_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER is_read;
CREATE INDEX idx_notifications_digest ON notifications (user_id, is_read, digest_sent);
