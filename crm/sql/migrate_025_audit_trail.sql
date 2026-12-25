-- ============================================================
-- Proars CRM - Yetki & Denetim İzi (025)
-- audit_log artık kimin, hangi modülde, hangi IP'den işlem yaptığını
-- ve önceki değerleri de tutar. Mevcut kayıtlar (contracts, onay akışı,
-- üç yönlü eşleştirme) etkilenmez: yeni alanlar nullable.
-- ============================================================

ALTER TABLE `audit_log`
    ADD COLUMN IF NOT EXISTS `user_id` INT UNSIGNED NULL AFTER `id`,
    ADD COLUMN IF NOT EXISTS `module_key` VARCHAR(50) NULL AFTER `user_id`,
    ADD COLUMN IF NOT EXISTS `ip_address` VARCHAR(45) NULL AFTER `action`,
    ADD COLUMN IF NOT EXISTS `user_agent` VARCHAR(255) NULL AFTER `ip_address`,
    ADD COLUMN IF NOT EXISTS `old_values` TEXT NULL AFTER `new_values`;

ALTER TABLE `audit_log`
    ADD INDEX IF NOT EXISTS `idx_audit_user` (`user_id`),
    ADD INDEX IF NOT EXISTS `idx_audit_module` (`module_key`),
    ADD INDEX IF NOT EXISTS `idx_audit_created` (`created_at`),
    ADD INDEX IF NOT EXISTS `idx_audit_record` (`table_name`, `record_id`);

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.audit', 'CRM · Yetki & Denetim', 'crm', 95, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
