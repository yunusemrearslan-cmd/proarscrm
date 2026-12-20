-- ============================================================
-- 126 - Purchase invoices without sales order or customer
-- ------------------------------------------------------------
-- Supplier invoices are created for a purchase order. They have no
-- sales order and no customer. Keep both foreign keys, but allow NULL.
-- Idempotent: MODIFY COLUMN is safe when the columns are already NULL.
-- ============================================================

ALTER TABLE `invoices`
    MODIFY COLUMN `order_id` int(10) unsigned NULL DEFAULT NULL,
    MODIFY COLUMN `customer_id` int(10) unsigned NULL DEFAULT NULL;
