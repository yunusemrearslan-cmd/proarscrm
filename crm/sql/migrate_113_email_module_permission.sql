-- -----------------------------------------------------------
-- 113 - E-posta modülü yetki kaydı
-- app_modules tablosuna crm.email eklenir; böylece e-posta modülü
-- Yetki Yönetimi ekranından kullanıcı bazında kapatılabilir.
-- -----------------------------------------------------------

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
SELECT 'crm.email', 'CRM · E-posta', 'crm', 48, 1
WHERE NOT EXISTS (SELECT 1 FROM `app_modules` WHERE `module_key` = 'crm.email');
