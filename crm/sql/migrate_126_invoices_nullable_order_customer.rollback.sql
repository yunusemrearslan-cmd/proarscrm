-- ============================================================
-- Rollback for migrate_126_invoices_nullable_order_customer.sql
-- Reverts order_id and customer_id columns to NOT NULL
-- ============================================================

-- Revert order_id to NOT NULL
SET @invoices_order_id_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoices'
      AND COLUMN_NAME = 'order_id'
);
SET @sql_invoices_order_id_modify := IF(
    @invoices_order_id_col_exists > 0,
    'ALTER TABLE `invoices` MODIFY COLUMN `order_id` int(10) unsigned NOT NULL DEFAULT 0',
    'DO 0'
);
PREPARE stmt_invoices_order_id_modify FROM @sql_invoices_order_id_modify;
EXECUTE stmt_invoices_order_id_modify;
DEALLOCATE PREPARE stmt_invoices_order_id_modify;

-- Revert customer_id to NOT NULL
SET @invoices_customer_id_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoices'
      AND COLUMN_NAME = 'customer_id'
);
SET @sql_invoices_customer_id_modify := IF(
    @invoices_customer_id_col_exists > 0,
    'ALTER TABLE `invoices` MODIFY COLUMN `customer_id` int(10) unsigned NOT NULL DEFAULT 0',
    'DO 0'
);
PREPARE stmt_invoices_customer_id_modify FROM @sql_invoices_customer_id_modify;
EXECUTE stmt_invoices_customer_id_modify;
DEALLOCATE PREPARE stmt_invoices_customer_id_modify;
