-- ============================================================
-- 131 - Portal RBAC matrisinde kullanılmayan yetki satırlarını temizle
-- ------------------------------------------------------------
-- Teklif onaylama/İşlem Yapma, sipariş onaylama/Değiştirme/İşlem Yapma
-- ve destek talebi onaylama işlemleri portalda tanımlı değildir.
-- Eski migration ve kurulumlardan kalan satırlar matristen kaldırılır.
-- ============================================================

DELETE FROM `portal_role_capabilities`
WHERE (`module_key` = 'quotes' AND `capability_key` IN ('approve', 'manage'))
   OR (`module_key` = 'orders' AND `capability_key` IN ('approve', 'update', 'manage'))
   OR (`module_key` = 'tickets' AND `capability_key` = 'approve');
