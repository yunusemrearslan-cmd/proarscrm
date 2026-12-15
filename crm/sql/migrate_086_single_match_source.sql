-- ============================================================
-- 086 — Single source for invoice matching
-- ------------------------------------------------------------
-- The CLI engine (modules/purchase/workflow/three_way_match.php)
-- is authoritative for match_status, variances, reporting, and
-- payment release. The receive trigger must not apply a second,
-- exact-equality rule. It only copies the ordered PO values.
-- ============================================================

DROP TRIGGER IF EXISTS tr_purchase_orders_after_receive;

DELIMITER //

CREATE TRIGGER tr_purchase_orders_after_receive
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
        UPDATE invoice_items ii
        JOIN purchase_order_items poi ON ii.po_item_id = poi.id
        SET ii.ordered_quantity = poi.quantity,
            ii.ordered_unit_price = poi.unit_price,
            ii.ordered_currency = poi.currency,
            ii.ordered_line_total = poi.line_total,
            ii.updated_at = CURRENT_TIMESTAMP
        WHERE poi.po_id = NEW.id;
    END IF;
END//

DELIMITER ;
