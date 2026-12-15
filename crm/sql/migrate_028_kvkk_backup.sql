-- ============================================================
-- Proars CRM - KVKK & Yedekleme (028)
-- kvkk_requests : veri sahibi başvuruları (KVKK md.13 - 30 gün yanıt süresi)
-- kvkk_consents : rıza / aydınlatma kayıtları
-- backups       : alınan veritabanı yedeklerinin kaydı ve bütünlük özeti
-- ============================================================

CREATE TABLE IF NOT EXISTS `kvkk_requests` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `customer_id`   INT UNSIGNED NULL DEFAULT NULL,
    `subject_name`  VARCHAR(150) NOT NULL,
    `subject_email` VARCHAR(150) NULL DEFAULT NULL,
    `request_type`  ENUM('access','correction','deletion','objection','portability','other') NOT NULL DEFAULT 'access',
    `channel`       ENUM('email','phone','web','in_person','other') NOT NULL DEFAULT 'email',
    `received_at`   DATE NOT NULL,
    `due_at`        DATE NOT NULL COMMENT 'received_at + 30 gün',
    `status`        ENUM('open','in_progress','done','rejected') NOT NULL DEFAULT 'open',
    `resolution`    TEXT NULL,
    `closed_at`     DATETIME NULL DEFAULT NULL,
    `created_by`    INT UNSIGNED NULL DEFAULT NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_kvkk_requests_due` (`due_at`),
    KEY `idx_kvkk_requests_status` (`status`),
    KEY `idx_kvkk_requests_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `kvkk_consents` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `customer_id`   INT UNSIGNED NULL DEFAULT NULL,
    `subject_name`  VARCHAR(150) NOT NULL,
    `subject_email` VARCHAR(150) NULL DEFAULT NULL,
    `purpose`       VARCHAR(200) NOT NULL,
    `legal_basis`   ENUM('consent','contract','legal_obligation','legitimate_interest') NOT NULL DEFAULT 'consent',
    `channel`       ENUM('email','phone','web','in_person','other') NOT NULL DEFAULT 'web',
    `granted_at`    DATE NOT NULL,
    `withdrawn_at`  DATE NULL DEFAULT NULL,
    `status`        ENUM('active','withdrawn') NOT NULL DEFAULT 'active',
    `document_no`   VARCHAR(100) NULL DEFAULT NULL,
    `notes`         VARCHAR(500) NULL DEFAULT NULL,
    `created_by`    INT UNSIGNED NULL DEFAULT NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_kvkk_consents_status` (`status`),
    KEY `idx_kvkk_consents_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `backups` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filename`        VARCHAR(190) NOT NULL,
    `size_bytes`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `checksum_sha256` CHAR(64) NULL DEFAULT NULL,
    `status`          ENUM('success','failed') NOT NULL DEFAULT 'success',
    `error_message`   VARCHAR(500) NULL DEFAULT NULL,
    `note`            VARCHAR(255) NULL DEFAULT NULL,
    `created_by`      INT UNSIGNED NULL DEFAULT NULL,
    `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_backups_filename` (`filename`),
    KEY `idx_backups_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.kvkk', 'CRM · KVKK & Yedekleme', 'crm', 97, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`, `updated_at`)
SELECT 'kvkk_backup_retention_days', '14', 'kvkk', NOW()
WHERE NOT EXISTS (SELECT 1 FROM `settings` WHERE `setting_key` = 'kvkk_backup_retention_days');
