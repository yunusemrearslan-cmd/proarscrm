-- ============================================================
-- 016 — Stock audit triggers (simplified)
-- ============================================================
-- Idempotent: DROP TRIGGER IF EXISTS before CREATE.
-- Run with:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_016_stock_audit_triggers.sql
--   or: php crm/sql/run_migration.php crm/sql/migrate_016_stock_audit_triggers.sql
-- ------------------------------------------------------------
-- Stock quantity and stock_movements are handled by
-- tr_purchase_order_items_after_receive when received_quantity changes.
-- This trigger no longer creates stock movements to avoid duplicates.
-- ------------------------------------------------------------
DELIMITER //
DROP TRIGGER IF EXISTS tr_purchase_orders_after_update;
CREATE TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    -- Stock movements are handled by tr_purchase_order_items_after_receive.
    -- This trigger is now a no-op for stock to avoid duplicate stock_movements.
END//
-- ------------------------------------------------------------
-- Note: Per-partial-delivery stock increases are handled in
-- receive.php directly (incrementing received_quantity per line
-- and updating products.stock_quantity + stock_movements per line).
-- ------------------------------------------------------------
DELIMITER ;
