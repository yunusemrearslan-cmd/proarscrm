-- ============================================================
-- 016 — Stock audit triggers (simplified)
-- ============================================================
-- Idempotent: DROP TRIGGER IF EXISTS before CREATE.
-- Run with:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_016_stock_audit_triggers.sql
--   or: php crm/sql/run_migration.php crm/sql/migrate_016_stock_audit_triggers.sql
-- ------------------------------------------------------------
-- Simplified: Trigger now only fires when status changes to 'received'
-- and increases stock by the FULL PO item quantities (as before).
-- Per-partial-delivery stock updates are handled in receive.php
-- directly (see the $pdo-> queries that update stock_quantity and
-- stock_movements per line item). This trigger remains as a safety
-- net for full-PO receipts via the status change path.
-- ------------------------------------------------------------
DELIMITER //
DROP TRIGGER IF EXISTS tr_purchase_orders_after_update;
CREATE TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    -- Orijinal mantık: sadece status 'received' olduğunda ve
    -- previous status 'received' değilse stoku tam miktarla artır.
    -- Ek güvenlik: stock_movements tablosunda bu PO için zaten
    -- bir kayıt varsa (received -> confirmed -> received senaryosu
    -- dahil) tekrar stok ekleme ve hareket kaydı oluşturma.
    IF NEW.status = 'received' AND OLD.status <> 'received' AND NOT EXISTS (
        SELECT 1 FROM stock_movements
        WHERE reference_type = 'purchase_order'
          AND reference_id = NEW.id
        LIMIT 1
    ) THEN
        -- Stoku artır: tüm PO kalemlerinin miktarı
        UPDATE products p
        INNER JOIN (
            SELECT poi.product_id, SUM(poi.quantity) AS total_qty
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id
              AND poi.product_id IS NOT NULL
            GROUP BY poi.product_id
        ) sums ON p.id = sums.product_id
        SET p.stock_quantity = p.stock_quantity + COALESCE(sums.total_qty, 0),
            p.updated_at = CURRENT_TIMESTAMP;

        -- Stock hareket kaydı: tam PO alımı için
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        SELECT 'purchase', 'purchase_order', NEW.id, poi.product_id, poi.stock_code,
               poi.product_name, poi.quantity, poi.unit_price, poi.line_total, poi.currency,
               'Satınalma talebi alındaydı',
               CONCAT('PO #', NEW.po_no, ' - Ürün alımı')
        FROM purchase_order_items poi
        WHERE poi.po_id = NEW.id
          AND poi.product_id IS NOT NULL;
    END IF;
END//
-- ------------------------------------------------------------
-- Note: Per-partial-delivery stock increases are handled in
-- receive.php directly (incrementing received_quantity per line
-- and updating products.stock_quantity + stock_movements per line).
-- This trigger ensures full-PO receipts (status -> 'received') also
-- increase stock correctly via the status-change path.
-- ------------------------------------------------------------
DELIMITER ;