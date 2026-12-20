-- ============================================================
-- 126 - Purchase invoices without sales order or customer
-- ------------------------------------------------------------
-- Supplier invoices are created for a purchase order. They have no
-- sales order and no customer. Keep both foreign keys, but allow NULL.
-- Idempotent: MODIFY COLUMN is safe when the columns are already NULL.
-- ============================================================

SET @invoices_order_id_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoices'
      AND COLUMN_NAME = 'order_id'
);
SET @sql_invoices_order_id_modify := IF(
    @invoices_order_id_col_exists > 0,
    'ALTER TABLE `invoices` MODIFY COLUMN `order_id` int(10) unsigned NULL DEFAULT NULL',
    'DO 0'
);
PREPARE stmt_invoices_order_id_modify FROM @sql_invoices_order_id_modify;
EXECUTE stmt_invoices_order_id_modify;
DEALLOCATE PREPARE stmt_invoices_order_id_modify;

SET @invoices_customer_id_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoices'
      AND COLUMN_NAME = 'customer_id'
);
SET @sql_invoices_customer_id_modify := IF(
    @invoices_customer_id_col_exists > 0,
    'ALTER TABLE `invoices` MODIFY COLUMN `customer_id` int(10) unsigned NULL DEFAULT NULL',
    'DO 0'
);
PREPARE stmt_invoices_customer_id_modify FROM @sql_invoices_customer_id_modify;
EXECUTE stmt_invoices_customer_id_modify;
DEALLOCATE PREPARE stmt_invoices_customer_id_modify;
