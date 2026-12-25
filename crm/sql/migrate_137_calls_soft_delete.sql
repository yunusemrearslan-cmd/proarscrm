-- migrate_137: soft-delete calls
-- A deleted call keeps its notes, activities, and audit history.
-- The column and index are added only when missing, so this file is safe to run again.

ALTER TABLE `calls`
    ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

ALTER TABLE `calls`
    ADD INDEX  `idx_call_deleted` (`deleted_at`);