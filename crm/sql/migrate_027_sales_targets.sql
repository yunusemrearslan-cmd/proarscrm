-- ============================================================
-- Proars CRM - Hedef / Prim & Komisyon (027)
-- Kullanıcı + dönem (YYYY-MM) başına tek hedef satırı.
-- Gerçekleşme ayrı tabloda tutulmaz: dönem içinde onaylanmış
-- tekliflerden (quotes.status='approved') canlı hesaplanır.
-- ============================================================

CREATE TABLE IF NOT EXISTS `sales_targets` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `period`          CHAR(7) NOT NULL COMMENT 'YYYY-MM',
    `target_amount`   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `commission_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Gerçekleşen ciro üzerinden %',
    `bonus_amount`    DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Hedef aşılınca ödenen sabit prim',
    `payout_status`   ENUM('pending','paid') NOT NULL DEFAULT 'pending',
    `paid_at`         DATETIME NULL DEFAULT NULL,
    `notes`           VARCHAR(255) NULL DEFAULT NULL,
    `created_by`      INT UNSIGNED NULL DEFAULT NULL,
    `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sales_targets_user_period` (`user_id`, `period`),
    KEY `idx_sales_targets_period` (`period`),
    CONSTRAINT `fk_sales_targets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.commission', 'CRM · Hedef & Prim', 'crm', 65, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
