-- ------------------------------------------------------------
-- migrate_026: Purchase receiving columns (goods_receipt_no)
-- ------------------------------------------------------------

-- Add goods_receipt_no column if it does not already exist
ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS goods_receipt_no VARCHAR(64) NULL AFTER approved_at;

-- Index for faster look‑ups on the receipt number
CREATE INDEX IF NOT EXISTS idx_purchase_orders_grn ON purchase_orders(goods_receipt_no);
