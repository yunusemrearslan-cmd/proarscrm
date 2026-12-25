-- proars_crm migrate_030: invoices PO columns (re-runnable)
-- IF NOT EXISTS guards: zaten varsa eklemeyi atlar

-- 1) PO link columns
ALTER TABLE invoices
    ADD COLUMN IF NOT EXISTS po_id INT(10) UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS invoice_date DATE NOT NULL,
    ADD COLUMN IF NOT EXISTS grand_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS currency_doc VARCHAR(5) NOT NULL DEFAULT 'TRY',
    ADD COLUMN IF NOT EXISTS second_currency_doc VARCHAR(5) NULL,
    ADD COLUMN IF NOT EXISTS exchange_rate_doc DECIMAL(18,6) NOT NULL DEFAULT 1.000000;

-- 2) indexes for matching lookups
ALTER TABLE invoices
    ADD INDEX IF NOT EXISTS idx_po_id (po_id),
    ADD INDEX IF NOT EXISTS idx_invoice_date (invoice_date),
    ADD INDEX IF NOT EXISTS idx_grand_total (grand_total);