-- ============================================================
-- 072 — Cost price update on PO receipt
-- ============================================================
-- Adds cost_price update to the existing stock trigger.
-- Manual override protection: only updates cost_price if it is
-- currently 0 or NULL (never overwrites a manually set value).
-- Stock quantity and stock_movements are handled by
-- tr_purchase_order_items_after_receive (no duplicates).
-- ============================================================

DROP TRIGGER IF EXISTS tr_purchase_orders_after_update;


DELIMITER //

CREATE TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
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
    END IF;
END //

DELIMITER ;
