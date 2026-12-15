-- ============================================================
-- migrate_085: per-line delivered quantity tracking for orders
-- ============================================================
-- order_items.delivered_quantity is the cumulative quantity delivered
-- for that line. It starts at 0.00 and can never exceed quantity.
-- ============================================================

ALTER TABLE `order_items`
    ADD COLUMN IF NOT EXISTS `delivered_quantity` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `quantity`;

-- Existing delivered orders are fully delivered by definition.
UPDATE `order_items` oi
JOIN `orders` o ON o.id = oi.order_id
SET oi.delivered_quantity = oi.quantity
WHERE o.status = 'delivered'
  AND oi.delivered_quantity = 0.00;

CREATE INDEX IF NOT EXISTS `idx_order_items_delivered` ON `order_items` (`order_id`, `delivered_quantity`);
