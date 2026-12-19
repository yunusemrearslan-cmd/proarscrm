-- ============================================================
-- 118 - Müşteri Portalı sipariş işlem yetkileri
-- ------------------------------------------------------------
-- Siparişler modülüne görüntüleme dışında onaylama, değiştirme
-- (teslim alma) ve işlem yapma (iptal) yetkileri eklenir.
-- Mevcut erişimi korumak için yetkili kullanıcı ve görüntüleme
-- rollerinde bu yetkiler kapalı başlar; yönetici tümünü alır.
-- ============================================================

INSERT IGNORE INTO `portal_role_capabilities` (`role_key`, `module_key`, `capability_key`, `allowed`) VALUES
    ('admin',  'orders', 'approve', 1),
    ('admin',  'orders', 'update',  1),
    ('admin',  'orders', 'manage',  1),
    ('editor', 'orders', 'approve', 0),
    ('editor', 'orders', 'update',  0),
    ('editor', 'orders', 'manage',  0),
    ('viewer', 'orders', 'approve', 0),
    ('viewer', 'orders', 'update',  0),
    ('viewer', 'orders', 'manage',  0);
