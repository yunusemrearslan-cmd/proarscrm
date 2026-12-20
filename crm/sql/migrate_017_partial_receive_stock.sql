-- ============================================================
-- 017 — Partial receipt stock increase trigger
-- ------------------------------------------------------------
-- Fires after UPDATE on purchase_order_items when received_quantity
-- increases. Increases products.stock_quantity and records
-- stock_movements per line item, matching the design noted in
-- migrate_016: "Per-partial-delivery stock increases are handled
-- in receive.php directly (incrementing received_quantity per line
-- and updating products.stock_quantity + stock_movements per line)."
-- ------------------------------------------------------------
DROP TRIGGER IF EXISTS tr_purchase_order_items_after_receive;
DELIMITER //

CREATE TRIGGER tr_purchase_order_items_after_receive
AFTER UPDATE ON purchase_order_items
FOR EACH ROW
BEGIN
    -- Sadece received_quantity artmışsa tetikle (miktar değişmeden
    -- başka alan güncellendiğinde kayba kaçınmak için)
    IF NEW.received_quantity > OLD.received_quantity THEN
        -- Stoku artır: alınan miktar (= received_quantity artışı)
        UPDATE products p
        INNER JOIN (
            SELECT product_id, SUM(NEW.received_quantity - OLD.received_quantity) AS delta_qty
            FROM purchase_order_items
            WHERE po_id IS NOT NULL AND product_id IS NOT NULL
            GROUP BY product_id
        ) sums ON p.id = sums.product_id
        SET p.stock_quantity = p.stock_quantity + COALESCE(sums.delta_qty, 0),
            p.updated_at = CURRENT_TIMESTAMP;

        -- Stock hareket kaydı: giriş (receipt) için
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        SELECT 'purchase', 'purchase_order_item', NEW.id, NEW.product_id, NEW.stock_code,
               NEW.product_name, (NEW.received_quantity - OLD.received_quantity),
               NEW.unit_price, NEW.line_total, NEW.currency,
               'Satınalma teslim alımı (kısmi)',
               CONCAT('PO #', NEW.po_id, ' - Satır ', NEW.id, ' kısalmi teslim');
    END IF;
END//
DELIMITER ;