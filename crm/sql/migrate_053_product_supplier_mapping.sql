-- ============================================================
-- Proars CRM - Migration 053: Product-Supplier Mapping
-- Adds preferred vendor, lead time and last purchase price to products
-- ============================================================

-- Preferred vendor (linked to vendors table via vendor_name from summary view)
ALTER TABLE products ADD COLUMN IF NOT EXISTS preferred_vendor_name VARCHAR(100) AFTER reorder_point;

-- Lead time in days - how long typically takes to receive after order
ALTER TABLE products ADD COLUMN IF NOT EXISTS lead_time_days INT UNSIGNED DEFAULT 0 AFTER preferred_vendor_name;

-- Last purchase price - the last paid unit price from a PO
ALTER TABLE products ADD COLUMN IF NOT EXISTS last_purchase_price DECIMAL(12,2) DEFAULT 0.00 AFTER lead_time_days;

-- Index for vendor lookups
CREATE INDEX IF NOT EXISTS idx_products_preferred_vendor ON products(preferred_vendor_name);

-- Update last_purchase_price from purchase_order_items when a PO is received
-- This trigger fires after PO items are inserted/received
DELIMITER //
CREATE TRIGGER tr_products_update_last_price
AFTER INSERT ON purchase_order_items
FOR EACH ROW
BEGIN
    -- Only update if the new unit_price is higher than current last_purchase_price
    UPDATE products p
    SET p.last_purchase_price = NEW.unit_price,
        p.updated_at = NOW()
    WHERE p.id = NEW.product_id
      AND (NEW.unit_price > p.last_purchase_price OR p.last_purchase_price = 0);
END//
DELIMITER ;

-- Also update when purchase orders status changes to received
DELIMITER //
CREATE TRIGGER tr_products_update_last_price_from_po
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    -- If status changed to 'received', update last purchase price from items
    IF OLD.status != 'received' AND NEW.status = 'received' THEN
        UPDATE products p
        SET p.last_purchase_price = (
            SELECT poi.unit_price
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id AND poi.product_id = p.id
            ORDER BY poi.id DESC LIMIT 1
        ),
            p.updated_at = NOW()
        WHERE p.preferred_vendor_name IS NOT NULL
          AND p.last_purchase_price = 0;
    END IF;
END//
DELIMITER ;
