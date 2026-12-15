-- ============================================================
-- 072 — Cost price update on PO receipt
-- ============================================================
-- Adds cost_price update to the existing stock trigger.
-- When a PO status changes to 'received', the trigger now also
-- updates products.cost_price using the weighted average of the
-- received PO item prices (within this receipt).
-- Manual override protection: only updates cost_price if it is
-- currently 0 or NULL (never overwrites a manually set value).
-- Preserves existing stock_quantity update and stock_movements insert.
-- ============================================================

DROP TRIGGER IF EXISTS tr_purchase_orders_after_update;

/*!50030 SET @OLD_SQL_LOG_BIN = @@SQL_LOG_BIN */;
/*!50003 SET @@SQL_LOG_BIN = 0 */;

DELIMITER //

CREATE TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
        -- Stoku artır (mevcut davranış korunur)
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

        -- Cost price güncelle (ağırlıklı ortalama, manuel ayar korumalı)
        -- Sadece cost_price = 0 veya NULL ise güncellenir (manuel ayar korunur)
        UPDATE products p
        INNER JOIN (
            SELECT poi.product_id,
                   SUM(poi.quantity * poi.unit_price) / SUM(poi.quantity) AS avg_price
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id
              AND poi.product_id IS NOT NULL
              AND poi.quantity > 0
            GROUP BY poi.product_id
        ) price_sums ON p.id = price_sums.product_id
        SET p.cost_price = CASE
                WHEN p.cost_price IS NULL OR p.cost_price = 0 THEN price_sums.avg_price
                ELSE p.cost_price
            END,
            p.updated_at = CURRENT_TIMESTAMP
        WHERE p.cost_price IS NULL OR p.cost_price = 0;

        -- Stock hareket kaydı (mevcut davranış korunur)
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
END //

DELIMITER ;
