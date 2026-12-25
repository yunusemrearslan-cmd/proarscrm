-- -----------------------------------------------------------
-- 111 – E-posta modülü (gelen/giden/taslak/çöp, ekler, modül bağlantıları)
-- -----------------------------------------------------------
-- mail_accounts tablosuna sahiplik + SMTP alanları eklenir (mevcut
-- IMAP kolonları ve kayıtları korunur). Yeni tablolar:
--   mail_messages, mail_attachments, mail_links
-- MariaDB yeniden çalıştırılabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_111_email_module.sql
-- -----------------------------------------------------------

ALTER TABLE mail_accounts
    ADD COLUMN IF NOT EXISTS user_id INT(10) UNSIGNED NULL DEFAULT NULL AFTER id,
    ADD COLUMN IF NOT EXISTS smtp_host VARCHAR(190) NULL DEFAULT NULL AFTER folder,
    ADD COLUMN IF NOT EXISTS smtp_port SMALLINT(5) UNSIGNED NULL DEFAULT NULL AFTER smtp_host,
    ADD COLUMN IF NOT EXISTS smtp_encryption ENUM('ssl','tls','none') NULL DEFAULT NULL AFTER smtp_port,
    ADD COLUMN IF NOT EXISTS smtp_username VARCHAR(190) NULL DEFAULT NULL AFTER smtp_encryption,
    ADD COLUMN IF NOT EXISTS smtp_password VARCHAR(255) NULL DEFAULT NULL AFTER smtp_username,
    ADD COLUMN IF NOT EXISTS smtp_from_email VARCHAR(190) NULL DEFAULT NULL AFTER smtp_password,
    ADD COLUMN IF NOT EXISTS is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER smtp_from_email;

CREATE TABLE IF NOT EXISTS `mail_messages` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `account_id` INT(10) UNSIGNED NULL DEFAULT NULL,
    `user_id` INT(10) UNSIGNED NOT NULL,
    `folder` ENUM('inbox','sent','drafts','trash') NOT NULL DEFAULT 'inbox',
    `direction` ENUM('in','out') NOT NULL DEFAULT 'in',
    `imap_uid` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `message_id` VARCHAR(255) NULL DEFAULT NULL,
    `in_reply_to` VARCHAR(255) NULL DEFAULT NULL,
    `refs` TEXT NULL DEFAULT NULL,
    `from_name` VARCHAR(190) NULL DEFAULT NULL,
    `from_email` VARCHAR(190) NOT NULL DEFAULT '',
    `to_emails` TEXT NULL DEFAULT NULL,
    `cc_emails` TEXT NULL DEFAULT NULL,
    `bcc_emails` TEXT NULL DEFAULT NULL,
    `subject` VARCHAR(500) NULL DEFAULT NULL,
    `body_text` MEDIUMTEXT NULL DEFAULT NULL,
    `body_html` MEDIUMTEXT NULL DEFAULT NULL,
    `snippet` VARCHAR(300) NULL DEFAULT NULL,
    `has_attachments` TINYINT(1) NOT NULL DEFAULT 0,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `is_starred` TINYINT(1) NOT NULL DEFAULT 0,
    `send_status` ENUM('none','sent','simulated','failed') NOT NULL DEFAULT 'none',
    `sent_at` DATETIME NULL DEFAULT NULL,
    `received_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NULL DEFAULT NULL,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_mail_account_uid` (`account_id`, `imap_uid`),
    KEY `idx_mail_user_folder` (`user_id`, `folder`, `received_at`),
    KEY `idx_mail_folder_deleted` (`folder`, `deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `mail_attachments` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `message_id` BIGINT(20) UNSIGNED NOT NULL,
    `filename` VARCHAR(255) NOT NULL,
    `content_type` VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
    `size_bytes` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `content` LONGBLOB NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mail_att_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `mail_links` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `message_id` BIGINT(20) UNSIGNED NOT NULL,
    `entity_type` VARCHAR(40) NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `created_by` INT(10) UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_mail_link` (`message_id`, `entity_type`, `entity_id`),
    KEY `idx_mail_link_entity` (`entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
