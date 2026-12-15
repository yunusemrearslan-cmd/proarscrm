-- ============================================================
-- Proars CRM - Müşteri Portalı (023)
-- Portal hesapları CRM kullanıcılarından ayrıdır: her müşterinin en fazla
-- bir portal hesabı olur ve yalnızca kendi teklif/sipariş/sözleşmelerini
-- görür. Parolalar password_hash() ile saklanır.
-- Portal oturumu ayrı çerez adı kullanır (PROARSPORTAL); personel oturumu
-- ile karışmaz.
-- ============================================================

CREATE TABLE IF NOT EXISTS `portal_users` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `customer_id`   INT UNSIGNED NOT NULL,
    `email`         VARCHAR(150) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `full_name`     VARCHAR(150) NULL,
    `is_active`     TINYINT(1) NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL DEFAULT NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_portal_email` (`email`),
    UNIQUE KEY `uq_portal_customer` (`customer_id`),
    CONSTRAINT `fk_portal_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
