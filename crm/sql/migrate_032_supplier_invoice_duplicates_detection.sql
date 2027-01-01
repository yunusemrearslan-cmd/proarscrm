-- ================================================================
-- Proars CRM - Migration 032: Tedarikçi faturası örtüşmesi tespiti
--
-- Bu dosya ekler:
--   1. invoice_duplicates tablosu (duplicate inceleme kayıtları)
--   2. duplicate_detection_* varsayılan ayarları
--   3. executable candidate-finder SELECT (invoices + customers üzerinden)
--
-- Ne eklenmez:
--   - Otomatik trigger, EVENT veya rule motoru
--   - InvoiceItems veya invoices tablosuna yeni kolon
--   - Ödeme akışı değişikliği
-- ================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- 1. invoice_duplicates
-- ------------------------------------------------------------
-- Aynı tedarikçiye ait iki fatura arasındaki "aynı fatura mı?"
-- ihtimalini incelemek için kullanılır.
-- Tabloda satır (invoice_id, duplicate_invoice_id) ikilisi
-- UNIQUE'dir; aynı ikili tekrar eklenemez.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS invoice_duplicates (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- İlgi çeken fatura (birinci)
    invoice_id          INT UNSIGNED DEFAULT NULL,
    invoice_no          VARCHAR(64)  DEFAULT NULL,
    invoice_date        DATE         DEFAULT NULL,
    invoice_amount      DECIMAL(15,2) DEFAULT NULL,
    currency            CHAR(3)      DEFAULT NULL,
    pdf_hash            VARCHAR(128) DEFAULT NULL,

    -- Eşleşme adayı (ikinci)
    duplicate_invoice_id INT UNSIGNED DEFAULT NULL,
    duplicate_invoice_no VARCHAR(64)  DEFAULT NULL,
    duplicate_invoice_date DATE       DEFAULT NULL,
    duplicate_invoice_amount DECIMAL(15,2) DEFAULT NULL,
    duplicate_currency    CHAR(3)     DEFAULT NULL,
    duplicate_pdf_hash    VARCHAR(128) DEFAULT NULL,

    -- Eşleşme detayı
    vendor_id           INT UNSIGNED DEFAULT NULL,
    match_type          ENUM('invoice_no','invoice_no_amount',
                             'invoice_no_amount_date','pdf_hash',
                             'amount_date','other') DEFAULT NULL,
    match_status        ENUM('pending','confirmed','ignored') NOT NULL DEFAULT 'pending',
    notes               TEXT DEFAULT NULL,

    checked_by          INT UNSIGNED DEFAULT NULL,

    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_invoice_duplicates_created_at (created_at),
    INDEX idx_invoice_duplicates_status (match_status),
    INDEX idx_invoice_duplicates_vendor (vendor_id),
    INDEX idx_invoice_duplicates_invoice (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;


-- ------------------------------------------------------------
-- 2. duplicate_detection ayarları
-- ------------------------------------------------------------
INSERT IGNORE INTO settings (setting_key, setting_value, setting_group)
VALUES
    ('duplicate_detection_enabled', '1', 'invoices'),
    ('duplicate_detection_check_pdf_hash', '1', 'invoices'),
    ('duplicate_detection_check_amounts', '1', 'invoices'),
    ('duplicate_detection_min_amount_delta_pct', '2', 'invoices'),
    ('duplicate_detection_default_check_interval_days', '7', 'invoices');


-- ------------------------------------------------------------
-- 3. Candidate-finder SELECT (executable)
-- ------------------------------------------------------------
-- Aynı tedarikçiye (customer) ait invoices arasında,
--   - aynı invoice_no, veya
--   - aynı/çok yakın tarih ve aynı/çok yakın miktar
-- olduğunda duplicate inceleme hedefi olarak listeler.
--
-- NOT: invoices + customers üzerinden çalışır; invoice_duplicates
--      tablosuna doğrudan INSERT yapmaz. Sonuçlar incelemeli ve uygun
--      olanlar INSERT edilir.
-- ------------------------------------------------------------
SELECT
    i1.id              AS invoice_id,
    i1.invoice_no      AS invoice_no,
    i1.issue_date      AS invoice_date,
    i1.total_amount    AS invoice_amount,
    i1.total_currency  AS currency,
    i2.id              AS duplicate_invoice_id,
    i2.invoice_no      AS duplicate_invoice_no,
    i2.issue_date      AS duplicate_invoice_date,
    i2.total_amount    AS duplicate_invoice_amount,
    i2.total_currency  AS duplicate_currency,
    c.id               AS vendor_id,
    c.company_name     AS vendor_name
FROM invoices i1
JOIN invoices i2
    ON i1.id < i2.id
JOIN customers c
    ON (i1.order_id = c.id OR i2.order_id = c.id)
    AND c.customer_type = 'corporate'
WHERE
    (
        i1.invoice_no = i2.invoice_no
        OR (
            ABS(DATEDIFF(i1.issue_date, i2.issue_date)) <= 1
            AND i1.total_amount > 0
            AND i2.total_amount > 0
            AND ABS(i1.total_amount - i2.total_amount)
                / NULLIF(GREATEST(i1.total_amount, i2.total_amount), 0)
                * 100
                <= 2.0
            AND i1.total_currency = i2.total_currency
        )
    )
ORDER BY c.company_name, i1.invoice_no, i1.issue_date;
