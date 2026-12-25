-- migrate_135: soft-delete orders
-- A deleted order keeps its items, payments, and audit history.
-- The column and index are added only when missing, so this file is safe to run again.

ALTER TABLE `orders`
    ADD COLUMN IF NOT EXISTS `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

ALTER TABLE `orders`
    ADD INDEX IF NOT EXISTS `idx_order_deleted` (`deleted_at`);
