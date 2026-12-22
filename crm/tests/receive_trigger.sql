DROP TRIGGER IF EXISTS tr_purchase_order_items_after_receive;
DELIMITER //
CREATE TRIGGER tr_purchase_order_items_after_receive
AFTER UPDATE ON purchase_order_items
FOR EACH ROW
BEGIN
    IF NEW.received_quantity > OLD.received_quantity THEN
        UPDATE products
        SET stock_quantity = stock_quantity + (NEW.received_quantity - OLD.received_quantity),
            updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.product_id;
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        VALUES ('purchase', 'purchase_order', NEW.po_id, NEW.product_id, NEW.stock_code,
               NEW.product_name, (NEW.received_quantity - OLD.received_quantity),
               NEW.unit_price, NEW.line_total, NEW.currency,
               'Satınalma teslim alımı (kısmi)',
               CONCAT('PO #', NEW.po_id, ' - Satır ', NEW.id, ' kısalmi teslim'));
    END IF;
END//
DELIMITER ;
