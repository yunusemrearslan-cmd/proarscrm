-- proars_crm migrate_102: preserve quote dual-currency and rate snapshots on orders
-- Re-runnable MariaDB migration.

ALTER TABLE `orders`
    ADD COLUMN IF NOT EXISTS `second_currency` VARCHAR(5) NULL AFTER `total_currency`,
    ADD COLUMN IF NOT EXISTS `exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1.000000 AFTER `second_currency`,
    ADD COLUMN IF NOT EXISTS `rate_date` DATE NULL AFTER `exchange_rate`,
    ADD COLUMN IF NOT EXISTS `rate_source` VARCHAR(10) NOT NULL DEFAULT 'manual' AFTER `rate_date`,
    ADD COLUMN IF NOT EXISTS `show_dual` TINYINT(1) NOT NULL DEFAULT 0 AFTER `rate_source`,
    ADD COLUMN IF NOT EXISTS `subtotal_second` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `show_dual`,
    ADD COLUMN IF NOT EXISTS `total_amount_second` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `subtotal_second`,
    ADD COLUMN IF NOT EXISTS `total_vat_second` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount_second`,
    ADD COLUMN IF NOT EXISTS `grand_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_vat_second`,
    ADD COLUMN IF NOT EXISTS `grand_total_second` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `grand_total`;

ALTER TABLE `order_items`
    ADD COLUMN IF NOT EXISTS `exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1.000000 AFTER `unit_currency`,
    ADD COLUMN IF NOT EXISTS `unit_price_base` DECIMAL(14,4) NOT NULL DEFAULT 0.0000 AFTER `unit_price`;

-- Backfill existing orders from their linked quote when the quote has a snapshot.
UPDATE `orders` o
JOIN `quotes` q ON q.id = o.quote_id
SET
    o.`second_currency` = q.`second_currency`,
    o.`exchange_rate` = COALESCE(NULLIF(q.`exchange_rate`, 0), 1),
    o.`rate_date` = q.`rate_date`,
    o.`rate_source` = COALESCE(NULLIF(q.`rate_source`, ''), 'manual'),
    o.`show_dual` = CASE WHEN q.`second_currency` IS NOT NULL AND q.`second_currency` <> '' THEN COALESCE(q.`show_dual`, 1) ELSE 0 END,
    o.`subtotal_second` = COALESCE(q.`subtotal_second`, 0),
    o.`total_amount_second` = GREATEST(0, COALESCE(q.`subtotal_second`, 0) - ROUND(COALESCE(q.`total_discount`, 0) * COALESCE(NULLIF(q.`exchange_rate`, 0), 1), 2)),
    o.`total_vat_second` = COALESCE(q.`total_vat_second`, 0),
    o.`grand_total` = CASE WHEN COALESCE(q.`grand_total`, 0) > 0 THEN q.`grand_total` ELSE COALESCE(o.`total_amount`, 0) + COALESCE(o.`total_vat`, 0) END,
    o.`grand_total_second` = COALESCE(q.`grand_total_second`, 0)
WHERE o.`second_currency` IS NULL
  AND q.`second_currency` IS NOT NULL
  AND q.`second_currency` <> '';

UPDATE `order_items` oi
JOIN `quote_items` qi ON qi.id = oi.quote_item_id
SET
    oi.`exchange_rate` = COALESCE(NULLIF(qi.`exchange_rate`, 0), 1),
    oi.`unit_price_base` = COALESCE(NULLIF(qi.`unit_price_base`, 0), oi.`unit_price` * COALESCE(NULLIF(qi.`exchange_rate`, 0), 1))
WHERE oi.`quote_item_id` IS NOT NULL;
