-- proars_crm migrate_030: invoices PO columns (re-runnable)
-- IF NOT EXISTS guards: zaten varsa eklemeyi atlar

-- 1) PO link columns
ALTER TABLE invoices
    ADD COLUMN po_id INT(10) UNSIGNED NULL,
    ADD COLUMN invoice_date DATE NOT NULL,
    ADD COLUMN grand_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN currency_doc VARCHAR(5) NOT NULL DEFAULT 'TRY',
    ADD COLUMN second_currency_doc VARCHAR(5) NULL,
    ADD COLUMN exchange_rate_doc DECIMAL(18,6) NOT NULL DEFAULT 1.000000;

-- 2) indexes for matching lookups
ALTER TABLE invoices
    ADD INDEX idx_po_id (po_id),
    ADD INDEX idx_invoice_date (invoice_date),
    ADD INDEX idx_grand_total (grand_total);