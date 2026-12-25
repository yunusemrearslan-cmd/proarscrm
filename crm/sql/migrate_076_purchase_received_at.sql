-- migrate_076: Purchase order received at timestamp
-- Adds received_at column for cycle time / delivery-drift reporting
-- Idempotent: ADD COLUMN IF NOT EXISTS pattern

-- received_at: datetime, NULL=not yet received, written by receive flow
ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS `received_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`;

-- Index for fast lookup by receipt timestamp
CREATE INDEX IF NOT EXISTS idx_purchase_orders_received_at ON purchase_orders(received_at);
