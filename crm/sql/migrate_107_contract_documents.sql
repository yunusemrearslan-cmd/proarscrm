-- ============================================================
-- Proars CRM - Sözleşme ek belge/dosya desteği (107)
-- Sözleşmeye bağlı belgeler contract_documents tablosunda tutulur.
-- Dosyalar uploads/contract_documents altında saklanır; sözleşme
-- silinince kayıtlar ON DELETE CASCADE ile, dosyalar uygulama tarafından silinir.
-- ============================================================

CREATE TABLE IF NOT EXISTS `contract_documents` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `contract_id`   INT UNSIGNED NOT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `stored_name`   VARCHAR(255) NOT NULL,
    `mime_type`     VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
    `file_size`     INT UNSIGNED NOT NULL DEFAULT 0,
    `uploaded_by`   INT UNSIGNED NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_contract_documents_contract` (`contract_id`),
    CONSTRAINT `fk_contract_documents_contract` FOREIGN KEY (`contract_id`)
        REFERENCES `contracts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
