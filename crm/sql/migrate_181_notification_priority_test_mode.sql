-- ============================================================
-- Proars CRM - Notification delivery controls (181)
-- Adds notification_queue.priority for priority-based delivery
-- and a 'test' status to mail_outbox for notification test mode.
-- ============================================================
ALTER TABLE `notification_queue`
  ADD COLUMN `priority` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `related_id`,
  ADD KEY `idx_nq_priority` (`status`,`priority`,`next_attempt_at`);

ALTER TABLE `mail_outbox`
  MODIFY COLUMN `status` enum('sent','failed','skipped','queued','test') NOT NULL DEFAULT 'queued';
