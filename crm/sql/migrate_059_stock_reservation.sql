-- ============================================================
-- Proars CRM - Migration 059: Stock reservation for orders
-- Add reserved_quantity column to products table
-- This tracks stock allocated to confirmed orders but not yet shipped
-- ============================================================

-- Reserved quantity: stock allocated to confirmed orders
-- When an order is confirmed, this quantity is reserved (allocated)
-- When the order is shipped/delivered, the reserved quantity is subtracted from stock_quantity
-- When the order is cancelled, the reserved quantity is released back to available stock
ALTER TABLE products ADD COLUMN IF NOT EXISTS reserved_quantity INT UNSIGNED NOT NULL DEFAULT 0 AFTER stock_quantity;

-- Index for efficient queries on reserved stock
CREATE INDEX IF NOT EXISTS idx_product_reserved ON products(reserved_quantity);
