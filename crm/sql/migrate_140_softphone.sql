-- ============================================================
-- 140 - WebRTC / SIP Telefon modülü
-- ------------------------------------------------------------
-- Kullanıcı bazlı SIP kullanıcı adı (WebRTC kaydı için) ve
-- ayrı modül yetki kaydı. Idempotent.
-- ============================================================

ALTER TABLE `user_telephony`
    ADD COLUMN IF NOT EXISTS `sip_user` VARCHAR(100) DEFAULT NULL AFTER `extension`;

INSERT IGNORE INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`) VALUES
('crm.softphone', 'CRM · WebRTC Telefon', 'crm', 57, 1);
