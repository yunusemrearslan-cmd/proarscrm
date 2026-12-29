-- Add an explicit dedup key to notification tables.
ALTER TABLE notifications ADD COLUMN dedup_key VARCHAR(128) DEFAULT NULL AFTER related_id;
ALTER TABLE mail_outbox ADD COLUMN dedup_key VARCHAR(128) DEFAULT NULL AFTER related_id;
ALTER TABLE notification_queue ADD COLUMN dedup_key VARCHAR(128) DEFAULT NULL AFTER related_id;
CREATE INDEX idx_notifications_dedup ON notifications (dedup_key, created_at);
CREATE INDEX idx_mail_outbox_dedup ON mail_outbox (dedup_key, created_at);
CREATE INDEX idx_nq_dedup ON notification_queue (dedup_key, created_at);