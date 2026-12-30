ALTER TABLE mail_outbox ADD COLUMN delivered_at datetime DEFAULT NULL AFTER resent_at;
ALTER TABLE mail_outbox ADD COLUMN bounced_at datetime DEFAULT NULL AFTER delivered_at;
