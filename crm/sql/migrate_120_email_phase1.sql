-- -----------------------------------------------------------
-- 120 - E-posta istemcisi 1. faz
--  * Eklerin diskte tutulmasi (mail_attachments.file_path)
--  * Bagli kayda kopyalanan eklerin diskte tutulmasi
--  * IMAP klasor eslemesi (Gelen/Gonderilen) ve okundu/yildiz/silindi aktarimi
--  * Mesajin hangi IMAP klasorunden geldigi (imap_folder)
-- MariaDB yeniden calistirilabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_120_email_phase1.sql
-- -----------------------------------------------------------

ALTER TABLE `mail_attachments`
    ADD COLUMN IF NOT EXISTS `file_path` VARCHAR(255) NULL DEFAULT NULL AFTER `is_inline`;

ALTER TABLE `mail_copy_attachments`
    ADD COLUMN IF NOT EXISTS `file_path` VARCHAR(255) NULL DEFAULT NULL AFTER `content`;

ALTER TABLE `mail_accounts`
    ADD COLUMN IF NOT EXISTS `sent_folder` VARCHAR(100) NOT NULL DEFAULT 'Sent' AFTER `folder`,
    ADD COLUMN IF NOT EXISTS `sync_sent` TINYINT(1) NOT NULL DEFAULT 1 AFTER `sent_folder`,
    ADD COLUMN IF NOT EXISTS `last_sent_uid` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0 AFTER `sync_sent`,
    ADD COLUMN IF NOT EXISTS `sent_uidvalidity` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `last_sent_uid`;

ALTER TABLE `mail_messages`
    ADD COLUMN IF NOT EXISTS `imap_folder` VARCHAR(100) NULL DEFAULT NULL AFTER `imap_uid`,
    ADD KEY IF NOT EXISTS `idx_mail_imap_folder` (`account_id`, `imap_folder`, `imap_uid`);

UPDATE `mail_messages` SET `imap_folder` = 'INBOX'
WHERE `imap_uid` IS NOT NULL AND `imap_uid` > 0 AND (`imap_folder` IS NULL OR `imap_folder` = '');
