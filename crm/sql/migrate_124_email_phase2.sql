-- -----------------------------------------------------------
-- 124 - E-posta istemcisi 2. faz
--  * Konu/grup (thread) kimliği ve yanıt/iletme işaretleri
--  * Hesap bazlı imza ve OAuth hazırlık alanları
--  * Göndermeyi geri al için gönderim kuyruğu
-- MariaDB yeniden çalıştırılabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_124_email_phase2.sql
-- -----------------------------------------------------------

ALTER TABLE `mail_messages`
    ADD COLUMN IF NOT EXISTS `thread_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL AFTER `refs`,
    ADD COLUMN IF NOT EXISTS `is_answered` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_starred`,
    ADD COLUMN IF NOT EXISTS `is_forwarded` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_answered`,
    ADD KEY IF NOT EXISTS `idx_mail_thread` (`user_id`, `thread_id`),
    ADD KEY IF NOT EXISTS `idx_mail_starred` (`user_id`, `is_starred`);

SET @mail_messages_send_status_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mail_messages'
      AND COLUMN_NAME = 'send_status'
);
SET @sql_mail_messages_send_status_modify := IF(
    @mail_messages_send_status_col_exists > 0,
    "ALTER TABLE `mail_messages` MODIFY COLUMN `send_status` ENUM('none','queued','sent','simulated','failed') NOT NULL DEFAULT 'none'",
    'DO 0'
);
PREPARE stmt_mail_messages_send_status_modify FROM @sql_mail_messages_send_status_modify;
EXECUTE stmt_mail_messages_send_status_modify;
DEALLOCATE PREPARE stmt_mail_messages_send_status_modify;

ALTER TABLE `mail_accounts`
    ADD COLUMN IF NOT EXISTS `signature_html` TEXT NULL DEFAULT NULL AFTER `smtp_from_email`,
    ADD COLUMN IF NOT EXISTS `auth_type` ENUM('password','oauth') NOT NULL DEFAULT 'password' AFTER `signature_html`,
    ADD COLUMN IF NOT EXISTS `oauth_provider` VARCHAR(20) NULL DEFAULT NULL AFTER `auth_type`,
    ADD COLUMN IF NOT EXISTS `oauth_client_id` VARCHAR(190) NULL DEFAULT NULL AFTER `oauth_provider`,
    ADD COLUMN IF NOT EXISTS `oauth_client_secret` VARCHAR(255) NULL DEFAULT NULL AFTER `oauth_client_id`,
    ADD COLUMN IF NOT EXISTS `oauth_refresh_token` VARCHAR(512) NULL DEFAULT NULL AFTER `oauth_client_secret`,
    ADD COLUMN IF NOT EXISTS `oauth_access_token` VARCHAR(512) NULL DEFAULT NULL AFTER `oauth_refresh_token`,
    ADD COLUMN IF NOT EXISTS `oauth_expires_at` DATETIME NULL DEFAULT NULL AFTER `oauth_access_token`,
    ADD COLUMN IF NOT EXISTS `oauth_scope` VARCHAR(255) NULL DEFAULT NULL AFTER `oauth_expires_at`;

CREATE TABLE IF NOT EXISTS `mail_send_queue` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `message_id` BIGINT(20) UNSIGNED NOT NULL,
    `account_id` INT(10) UNSIGNED NULL DEFAULT NULL,
    `user_id` INT(10) UNSIGNED NOT NULL,
    `source_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `mode` VARCHAR(20) NOT NULL DEFAULT 'new',
    `send_after` DATETIME NOT NULL,
    `status` ENUM('queued','sending','sent','failed','undone') NOT NULL DEFAULT 'queued',
    `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
    `error` VARCHAR(500) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_queue_message` (`message_id`),
    KEY `idx_queue_due` (`status`, `send_after`),
    KEY `idx_queue_user` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
