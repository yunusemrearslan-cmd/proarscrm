-- ================================================================
-- Proars CRM - Migration 031: Tedarikçi banka/IBAN değişiklik iş akışı
--
-- Bu dosya ekler:
--   1. vendor_bank_change_requests tablosu
--   2. duplicate_detection_required / bank_change_expiry_grace_days
--      varsayılan ayarları
--
-- Ne eklenmez:
--   - Otomatik approval rule motoru
--   - approval_log tablosu
--   - Ödeme akışı değişikliği
-- ================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- 1. vendor_bank_change_requests
-- ------------------------------------------------------------
-- Her satır bir banka/Hesap/IBAN değişikliği talebini temsil eder.
-- Aynı satır içinde hem eski hem yeni banka bilgileri saklanır
-- (old_* / new_*). Tek bir kişi (requester) tarafından oluşturulur,
-- ikinci bir kişi (approver) tarafından onaylanır / reddedilir.
--
-- request_status: pending | approved | rejected | expired | cancelled
-- ------------------------------------------------------------
DROP TABLE IF EXISTS vendor_bank_change_requests;

CREATE TABLE IF NOT EXISTS vendor_bank_change_requests (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- Tedarikçi (customers.id üzerinden)
    vendor_id       INT UNSIGNED NOT NULL,

    -- Eski banka bilgisi (snapshot)
    old_bank_name   VARCHAR(255) DEFAULT NULL,
    old_iban        VARCHAR(50)  DEFAULT NULL,
    old_account_no  VARCHAR(34)  DEFAULT NULL,
    old_currency    CHAR(3)      DEFAULT NULL,

    -- Yeni banka bilgisi (request edilen)
    new_bank_name   VARCHAR(255) DEFAULT NULL,
    new_iban        VARCHAR(50)  DEFAULT NULL,
    new_account_no  VARCHAR(34)  DEFAULT NULL,
    new_currency    CHAR(3)      DEFAULT NULL,

    -- İnsan / approval tarafı
    requester_id    INT UNSIGNED NOT NULL,
    approver_id     INT UNSIGNED DEFAULT NULL,

    request_status  ENUM('pending','approved','rejected','expired','cancelled') NOT NULL DEFAULT 'pending',

    notes           TEXT DEFAULT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    approved_at     DATETIME     DEFAULT NULL,
    cancelled_at    DATETIME     DEFAULT NULL,
    cancelled_by    INT UNSIGNED DEFAULT NULL,

    CONSTRAINT fk_vendor_bank_change_vendor FOREIGN KEY (vendor_id)
        REFERENCES customers(id) ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT fk_vendor_bank_change_requester FOREIGN KEY (requester_id)
        REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,

    CONSTRAINT fk_vendor_bank_change_approver FOREIGN KEY (approver_id)
        REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;


-- ------------------------------------------------------------
-- 2. bank_change approval_required ayarları
-- ------------------------------------------------------------
-- bank_change_approval_required = 1 → banka değişikliklerinde ikinci
-- kişi onayı zorunlu.
--
-- bank_change_expiry_grace_days = 1 → expires_at geçmiş request'ler
-- manuel veya periyodik temizlenebilir (tabloda otomatik silinmez).
-- ------------------------------------------------------------
INSERT INTO settings (setting_key, setting_value, setting_group)
SELECT * FROM (
    SELECT 'bank_change_approval_required', '1', 'vendor_bank' UNION ALL
    SELECT 'bank_change_expiry_grace_days', '1', 'vendor_bank'
) t
WHERE NOT EXISTS (
    SELECT 1 FROM settings s
    WHERE s.setting_group = 'vendor_bank'
      AND s.setting_key = 'bank_change_approval_required'
);
