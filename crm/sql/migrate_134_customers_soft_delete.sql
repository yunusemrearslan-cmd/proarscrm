-- migrate_134: soft-delete customers
-- A deleted customer keeps its contacts, activities, and audit history.
-- The column and index are added only when missing, so this file is safe to run again.

ALTER TABLE `customers`
    ADD COLUMN IF NOT EXISTS `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

ALTER TABLE `customers`
    ADD INDEX IF NOT EXISTS `idx_customer_deleted` (`deleted_at`);
