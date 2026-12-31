-- Add priority column to notification_queue for priority-based delivery
ALTER TABLE notification_queue
  ADD COLUMN IF NOT EXISTS priority tinyint(1) NOT NULL DEFAULT 0 AFTER related_id;

-- Add index for priority-based ordering
ALTER TABLE notification_queue
  ADD KEY IF NOT EXISTS idx_nq_priority (status, priority, next_attempt_at);
