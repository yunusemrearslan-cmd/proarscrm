-- proars_crm migrate_007: quotes dual currency (re-runnable)
-- IF NOT EXISTS guards: zaten varsa eklemeyi atlar

-- 1) quotes table columns
ALTER TABLE quotes
    ADD COLUMN IF NOT EXISTS second_currency VARCHAR(5) NULL AFTER currency,
    ADD COLUMN IF NOT EXISTS exchange_rate DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER second_currency,
    ADD COLUMN IF NOT EXISTS rate_date DATE NULL AFTER exchange_rate,
    ADD COLUMN IF NOT EXISTS rate_source VARCHAR(10) NOT NULL DEFAULT 'manual' AFTER rate_date,
    ADD COLUMN IF NOT EXISTS show_dual TINYINT(1) NOT NULL DEFAULT 1 AFTER rate_source,
    ADD COLUMN IF NOT EXISTS subtotal_second DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER grand_total,
    ADD COLUMN IF NOT EXISTS total_vat_second DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER subtotal_second,
    ADD COLUMN IF NOT EXISTS grand_total_second DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER total_vat_second;

-- 2) quote_items table columns
ALTER TABLE quote_items
    ADD COLUMN IF NOT EXISTS currency VARCHAR(5) NOT NULL DEFAULT 'TRY' AFTER stock_code,
    ADD COLUMN IF NOT EXISTS exchange_rate DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER currency,
    ADD COLUMN IF NOT EXISTS unit_price_base DECIMAL(14,4) NOT NULL DEFAULT 0 AFTER unit_price,
    ADD COLUMN IF NOT EXISTS line_total_base DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER line_total;

-- 3) Existing quotes: set default values for newly added columns
UPDATE quotes SET second_currency = NULL, exchange_rate = 1, show_dual = 0 WHERE second_currency IS NULL;

-- 4) Existing quote items: set currency based on linked quote currency
UPDATE quote_items qi JOIN quotes q ON qi.quote_id = q.id SET qi.currency = q.currency WHERE qi.currency = 'TRY' AND q.currency <> 'TRY';