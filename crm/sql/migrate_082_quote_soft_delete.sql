-- migrate_082: soft-delete quotes
-- A deleted quote keeps its items and revisions for restore/history.
-- The column and index are added only when missing, so this file is safe to run again.

ALTER TABLE `quotes`
    ADD COLUMN IF NOT EXISTS `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

ALTER TABLE `quotes`
    ADD INDEX IF NOT EXISTS `idx_quote_deleted` (`deleted_at`);
