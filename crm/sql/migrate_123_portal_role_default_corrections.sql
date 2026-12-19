-- ============================================================
-- 123 - Portal rol varsayılanlarındaki bayat kayıtları düzelt
-- ------------------------------------------------------------
-- Yalnızca bilinen eski varsayılan değerleri düzeltir.
-- Özelleştirilmiş rol etiketlerine ve diğer izinlere dokunmaz.
-- ============================================================

-- Eski varsayılan etiket yalnızca hâlâ eski değerdeyse düzeltilir
UPDATE `portal_roles`
SET `label` = 'Görüntüleme'
WHERE `role_key` = 'viewer' AND `label` = 'Görüntüleyici';

-- Görüntüleme rolünde bayat kalmış talep oluşturma iznini kapat
UPDATE `portal_role_capabilities`
SET `allowed` = 0
WHERE `role_key` = 'viewer'
  AND `module_key` = 'tickets'
  AND `capability_key` = 'create'
  AND `allowed` = 1;
