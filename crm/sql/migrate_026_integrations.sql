-- ============================================================
-- Proars CRM - Entegrasyonlar (026)
-- Giden webhook/Slack/Teams entegrasyonları ve teslim geçmişi.
-- Her teslim ayrı satırdır; tekrar denemeler yeni kayıt üretir, böylece
-- geçmiş bozulmadan kalır. Entegrasyon silinince geçmişi de silinir.
-- ============================================================

CREATE TABLE IF NOT EXISTS `integrations` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`         VARCHAR(100) NOT NULL,
    `type`         ENUM('webhook','slack','teams') NOT NULL DEFAULT 'webhook',
    `endpoint_url` VARCHAR(500) NOT NULL,
    `secret`       VARCHAR(255) NULL DEFAULT NULL,
    `events`       TEXT NULL,
    `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
    `last_run_at`  DATETIME NULL DEFAULT NULL,
    `last_status`  VARCHAR(255) NULL DEFAULT NULL,
    `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_integrations_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_deliveries` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `integration_id` INT UNSIGNED NOT NULL,
    `event`          VARCHAR(60) NOT NULL,
    `payload`        MEDIUMTEXT NULL,
    `response_code`  SMALLINT NULL DEFAULT NULL,
    `response_body`  VARCHAR(1000) NULL DEFAULT NULL,
    `status`         ENUM('success','failed') NOT NULL,
    `duration_ms`    INT UNSIGNED NULL DEFAULT NULL,
    `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_delivery_integration` (`integration_id`, `id`),
    CONSTRAINT `fk_delivery_integration` FOREIGN KEY (`integration_id`) REFERENCES `integrations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.integrations', 'CRM · Entegrasyonlar', 'crm', 96, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
