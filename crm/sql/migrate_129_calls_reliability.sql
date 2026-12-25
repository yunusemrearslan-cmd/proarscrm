-- ============================================================
-- 129 - Çağrı modülü güvenilirlik ve yetki geliştirmeleri
-- ------------------------------------------------------------
-- - Asterisk kanal/uniqueid/originate eşleştirme kolonları
-- - Danışma aktarımı köprü kimliği
-- - Kullanıcı dahilisi benzersizliği (boş/NULL değerler serbest)
-- Idempotent: mevcut 128 migration'a dokunmaz.
-- ============================================================

ALTER TABLE `calls`
    ADD COLUMN `provider_uniqueid` VARCHAR(128) DEFAULT NULL AFTER `provider_call_id`,
    ADD COLUMN `agent_channel_id` VARCHAR(128) DEFAULT NULL AFTER `provider_uniqueid`,
    ADD COLUMN `originate_action_id` VARCHAR(64) DEFAULT NULL AFTER `agent_channel_id`;

ALTER TABLE `calls`
    ADD INDEX  `idx_calls_provider_uniqueid` (`provider_uniqueid`),
    ADD INDEX  `idx_calls_originate_action` (`originate_action_id`);

ALTER TABLE `call_participants`
    ADD COLUMN `bridge_id` VARCHAR(128) DEFAULT NULL AFTER `channel_id`;

ALTER TABLE `user_telephony`
    ADD UNIQUE KEY `uq_user_telephony_extension` (`extension`);
