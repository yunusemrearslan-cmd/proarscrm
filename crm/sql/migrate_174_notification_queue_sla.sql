ALTER TABLE notification_queue
  ADD COLUMN queued_at datetime DEFAULT NULL AFTER next_attempt_at,
  ADD COLUMN delivered_at datetime DEFAULT NULL AFTER queued_at;