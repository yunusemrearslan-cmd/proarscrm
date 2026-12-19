-- ============================================================
-- 117 - Müşteri Portalı yetki geçmişi ve geri alma
-- ------------------------------------------------------------
-- Portal rol yetki değişiklikleri ile portal kullanıcısı rol
-- atamalarının önce/sonra anlık görüntülerini ve değiştiren
-- personeli saklar. Yönetim ekranından görüntülenir ve geri alınır.
-- ============================================================

CREATE TABLE IF NOT EXISTS `portal_rbac_history` (
    `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `event_type`        VARCHAR(20) NOT NULL,
    `role_key`          VARCHAR(30) NULL DEFAULT NULL,
    `portal_user_id`    INT UNSIGNED NULL DEFAULT NULL,
    `customer_id`       INT UNSIGNED NULL DEFAULT NULL,
    `target_label`      VARCHAR(255) NULL DEFAULT NULL,
    `summary`           VARCHAR(500) NULL DEFAULT NULL,
    `before_data`       LONGTEXT NULL DEFAULT NULL,
    `after_data`        LONGTEXT NULL DEFAULT NULL,
    `changed_by`        INT UNSIGNED NULL DEFAULT NULL,
    `changed_by_name`   VARCHAR(100) NULL DEFAULT NULL,
    `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reverted_at`       DATETIME NULL DEFAULT NULL,
    `reverted_by_name`  VARCHAR(100) NULL DEFAULT NULL,
    KEY `idx_prh_created` (`created_at`),
    KEY `idx_prh_user` (`portal_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- portal_role_capabilities tablosu fresh install için (migrate_116'den bağımsız)
CREATE TABLE IF NOT EXISTS `portal_role_capabilities` (
    `role_key`          VARCHAR(30) NOT NULL,
    `module_key`        VARCHAR(40) NOT NULL,
    `capability_key`    VARCHAR(40) NOT NULL,
    `allowed`           TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`role_key`, `module_key`, `capability_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;