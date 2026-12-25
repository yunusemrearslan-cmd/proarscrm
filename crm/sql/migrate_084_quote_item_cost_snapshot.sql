-- ============================================================
-- migrate_084: quote_items.cost_price cost snapshot
-- ============================================================
-- The cost is stored in the quote's base currency at save time.
-- Existing rows stay NULL; the application falls back to the current
-- product cost only when no snapshot exists.
-- ============================================================

ALTER TABLE `quote_items`
    ADD COLUMN IF NOT EXISTS `cost_price` DECIMAL(12,2) NULL AFTER `unit_price_base`;
