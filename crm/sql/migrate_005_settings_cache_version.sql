-- ============================================================
-- Proars CRM - Migration 005: Ayar Önbelleği Sürüm Anahtarı
-- getSettings() önbelleği bu değer değiştiğinde tüm oturumlarda
-- otomatik tazelenir. Kod satır yoksa kendisi de oluşturur;
-- bu dosya yalnızca kurulumda hazır gelmesi içindir.
-- Güvenle tekrar çalıştırılabilir.
-- ============================================================

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('settings_cache_version', '0', 'system')
ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`;
