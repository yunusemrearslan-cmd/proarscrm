-- ============================================================
-- migrate_025: Purchase receiving columns & audit trigger
-- ============================================================

-- Add goods_receipt_no column if it does not already exist
ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS goods_receipt_no VARCHAR(64) NULL AFTER notes;

-- ADD INDEX IF NOT EXISTS for faster look‑ups on the receipt number
CREATE INDEX IF NOT EXISTS idx_purchase_orders_grn ON purchase_orders(goods_receipt_no);

-- The stock‑audit trigger tr_purchase_orders_after_update already exists
-- (migrate_016). No new trigger is needed here; the column is simply
-- written by the receive handler and the existing trigger will update
-- stock_quantity and insert a row into stock_movements when the PO
-- status changes to 'received'.
