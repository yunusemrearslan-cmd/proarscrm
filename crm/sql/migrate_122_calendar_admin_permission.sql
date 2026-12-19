-- ============================================================
-- 122 - Takvim modülü yöneticilere varsayılan olarak açılır
-- ------------------------------------------------------------
-- crm.calendar modülü eklendikten sonra yöneticilerin Takvim
-- sayfasını görebilmesi için user_module_permissions tablosuna
-- manage yetkisi eklenir. Yöneticinin daha önce verdiği explicit
-- seçimler (none/view/manage) korunur (INSERT IGNORE).
-- ============================================================

INSERT IGNORE INTO `user_module_permissions` (`user_id`, `module_key`, `access`)
SELECT `id`, 'crm.calendar', 'manage'
FROM `users`
WHERE `role` = 'admin'
  AND `is_active` = 1;
