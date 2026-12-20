-- proars_crm migrate_096: purchase order exchange rate snapshot
-- Idempotent: ADD COLUMN IF NOT EXISTS.

-- 1) purchase_orders table columns
ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS rate_source VARCHAR(10) NOT NULL DEFAULT 'manual' AFTER exchange_rate,
    ADD COLUMN IF NOT EXISTS rate_date DATE NULL AFTER rate_source,
    ADD COLUMN IF NOT EXISTS grand_total_base DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER rate_date;

-- 2) Existing POs: set default values
UPDATE purchase_orders SET rate_source = 'manual', rate_date = NULL, grand_total_base = grand_total WHERE rate_source IS NULL;