-- ============================================================
-- migrate_079: app_modules — crm.purchase kaydı
-- ============================================================
-- crm/includes/auth_check.php, modules/purchase dizinini 'crm.purchase'
-- anahtarına bağlar ve 'manage' seviyesi ister. app_modules tablosunda bu
-- anahtar yoksa userModuleAccess() bilinmeyen modül için 'none' döndürür;
-- bu yüzden satın alma sayfaları admin dahil herkese 403 verir. Ters durumda,
-- yani auth_check kaydı da yoksa modül tamamen kapıssız kalır.
--
-- Kayıt, migration 048'in crm.activities için yaptığı gibi kataloğa eklenir
-- (scope=crm, is_enabled=1). Rol varsayılanları değişmez; admin manage,
-- manager/user view. auth_check 'manage' istediği için varsayılan view
-- yetersizdir: yönetici bu kullanıcılara Admin Kontrol ekranından manage
-- verebilir.
--
-- Yeniden çalıştırılabilir: ON DUPLICATE KEY UPDATE yalnızca etiketi tazeler,
-- yöneticinin kapattığı modülü (is_enabled=0) tekrar açmaz.
-- ============================================================

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES ('crm.purchase', 'Satın Alım', 'crm', 100, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
