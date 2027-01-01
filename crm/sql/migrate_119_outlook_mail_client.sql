-- -----------------------------------------------------------
-- 119 - Outlook tarzı e-posta istemcisi
--  * Hesap bazlı otomatik senkron aralığı
--  * Gömülü (cid) görseller için ek alanları
--  * Silinen maillerin bağlı kayda kopyası (mail_copies)
--  * Eklerin modüle kaydedilmesi (mail_entity_attachments)
--  * Özel klasörler (mail_folders, custom_folder)
-- MariaDB yeniden çalıştırılabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_119_outlook_mail_client.sql
-- -----------------------------------------------------------

ALTER TABLE `mail_accounts`
    ADD COLUMN IF NOT EXISTS `sync_interval_minutes` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 5 AFTER `is_default`;

ALTER TABLE `mail_attachments`
    ADD COLUMN IF NOT EXISTS `content_id` VARCHAR(255) NULL DEFAULT NULL AFTER `size_bytes`,
    ADD COLUMN IF NOT EXISTS `is_inline` TINYINT(1) NOT NULL DEFAULT 0 AFTER `content_id`;

ALTER TABLE `mail_messages`
    ADD COLUMN IF NOT EXISTS `custom_folder` VARCHAR(100) NULL DEFAULT NULL AFTER `folder`,
    ADD COLUMN IF NOT EXISTS `folder_before_trash` VARCHAR(100) NULL DEFAULT NULL AFTER `custom_folder`,
    ADD KEY IF NOT EXISTS `idx_mail_custom_folder` (`user_id`, `custom_folder`);

CREATE TABLE IF NOT EXISTS `mail_folders` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT(10) UNSIGNED NULL DEFAULT NULL,
    `name` VARCHAR(100) NOT NULL,
    `sort_order` INT(11) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_mail_folder_user_name` (`user_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `mail_copies` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity_type` VARCHAR(40) NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `source_message_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `account_id` INT(10) UNSIGNED NULL DEFAULT NULL,
    `user_id` INT(10) UNSIGNED NULL DEFAULT NULL,
    `direction` ENUM('in','out') NOT NULL DEFAULT 'in',
    `from_name` VARCHAR(190) NULL DEFAULT NULL,
    `from_email` VARCHAR(190) NOT NULL DEFAULT '',
    `to_emails` TEXT NULL DEFAULT NULL,
    `cc_emails` TEXT NULL DEFAULT NULL,
    `subject` VARCHAR(500) NULL DEFAULT NULL,
    `body_text` MEDIUMTEXT NULL DEFAULT NULL,
    `body_html` MEDIUMTEXT NULL DEFAULT NULL,
    `snippet` VARCHAR(300) NULL DEFAULT NULL,
    `has_attachments` TINYINT(1) NOT NULL DEFAULT 0,
    `message_date` DATETIME NULL DEFAULT NULL,
    `original_folder` VARCHAR(20) NOT NULL DEFAULT 'inbox',
    `copied_by` INT(10) UNSIGNED NULL DEFAULT NULL,
    `copied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mail_copy_entity` (`entity_type`, `entity_id`),
    KEY `idx_mail_copy_source` (`source_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `mail_copy_attachments` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `copy_id` BIGINT(20) UNSIGNED NOT NULL,
    `filename` VARCHAR(255) NOT NULL,
    `content_type` VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
    `size_bytes` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `content` LONGBLOB NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mail_copy_att_copy` (`copy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `mail_entity_attachments` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity_type` VARCHAR(40) NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `source_message_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `source_attachment_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `filename` VARCHAR(255) NOT NULL,
    `content_type` VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
    `size_bytes` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `content` LONGBLOB NULL,
    `uploaded_by` INT(10) UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mail_entity_att` (`entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
