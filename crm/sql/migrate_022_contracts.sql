-- ============================================================
-- Proars CRM - Sözleşme & Yenileme modülü (022)
-- Sözleşmeler tek tabloda tutulur; yenileme geçmişi audit_log'a yazılır
-- (table_name='contracts', action='contract_renew').
-- Durum (aktif / yenileme yakın / süresi geçti) saklanmaz, bitiş tarihinden
-- hesaplanır; yalnızca iptal kalıcı bir durumdur.
-- ============================================================

CREATE TABLE IF NOT EXISTS `contracts` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `contract_no`    VARCHAR(40)  NOT NULL,
    `customer_id`    INT UNSIGNED NOT NULL,
    `title`          VARCHAR(200) NOT NULL,
    `contract_type`  ENUM('bakim','hosting','lisans','hizmet','diger') NOT NULL DEFAULT 'hizmet',
    `start_date`     DATE NOT NULL,
    `end_date`       DATE NOT NULL,
    `renewal_months` TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `amount`         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `currency`       VARCHAR(3) NOT NULL DEFAULT 'TRY',
    `auto_renew`     TINYINT(1) NOT NULL DEFAULT 0,
    `status`         ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    `notes`          TEXT NULL,
    `created_by`     INT UNSIGNED NULL,
    `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_contract_no` (`contract_no`),
    KEY `idx_contracts_end` (`end_date`, `status`),
    KEY `idx_contracts_customer` (`customer_id`),
    CONSTRAINT `fk_contracts_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Yetki kataloğuna modül kaydı (Admin Kontrol > Yetki Yönetimi ekranında görünür)
INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.contracts', 'CRM · Sözleşmeler', 'crm', 45, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `is_enabled` = 1;

-- Yenileme uyarı penceresi (gün); ayarlardan değiştirilebilir
INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('contract_warning_days', '30', 'contracts')
ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`;
