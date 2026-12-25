-- migrate_136: soft-delete tickets
-- A deleted ticket keeps its notes, activities, and audit history.
-- The column and index are added only when missing, so this file is safe to run again.

ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

ALTER TABLE `tickets`
    ADD INDEX IF NOT EXISTS `idx_ticket_deleted` (`deleted_at`);
