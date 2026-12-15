-- ============================================================
-- migrate_048: app_modules — crm.activities kaydı
-- ============================================================
-- Sorun: crm/includes/auth_check.php, modules/activities dizinini
-- 'crm.activities' anahtarına bağlar ve requireModuleAccess() çağırır.
-- app_modules tablosunda bu anahtar yoktu; userModuleAccess() bilinmeyen
-- modül için 'none' döndüğü için aktivite listesi/formu — admin dahil —
-- her zaman 403 "Yetkisiz Erişim" veriyordu.
--
-- Kayıt, diğer CRM modülleriyle aynı biçimde eklenir (scope=crm,
-- is_enabled=1). Rol varsayılanları değişmez: admin manage, manager/user
-- view (permissions.php defaultModuleAccess). Admin Kontrol ekranından
-- kullanıcı bazında daraltılabilir.
--
-- Yeniden çalıştırılabilir: ON DUPLICATE KEY UPDATE yalnızca etiketi tazeler,
-- yöneticinin kapattığı modülü (is_enabled=0) tekrar açmaz.
-- ============================================================

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.activities', 'CRM · Aktiviteler', 'crm', 55, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
