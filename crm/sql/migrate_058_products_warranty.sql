-- ============================================================
-- Proars CRM - Migration 058: Products warranty dates
-- Add warranty_start and warranty_end to products table
-- ============================================================

-- Warranty start date (when warranty begins)
ALTER TABLE products ADD COLUMN IF NOT EXISTS warranty_start DATE NULL AFTER stock_quantity;

-- Warranty end date (when warranty expires)
ALTER TABLE products ADD COLUMN IF NOT EXISTS warranty_end DATE NULL AFTER warranty_start;
