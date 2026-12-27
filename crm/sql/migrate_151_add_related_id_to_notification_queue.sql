-- ============================================================
-- Proars CRM - add related_id to notification_queue (151)
-- ============================================================
ALTER TABLE `notification_queue`
    ADD COLUMN `related_id` BIGINT UNSIGNED NULL AFTER `recipients_json`;

CREATE INDEX `idx_nq_related` ON `notification_queue` (`event`, `related_id`, `created_at`);