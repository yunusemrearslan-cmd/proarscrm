-- ============================================================
-- 116 - Müşteri Portalı modül ve işlem bazlı yetkilendirme
-- ------------------------------------------------------------
-- 115'teki bölüm + erişim seviyesi (none/view/manage) modeli
-- modül + işlem (view/approve/create/update/manage) modeline
-- taşınır. Mevcut rol yetkileri korunarak yeni tabloya aktarılır.
-- ============================================================

-- portal_roles tablosu (115'ten bağımsız, fresh install için)
CREATE TABLE IF NOT EXISTS `portal_roles` (
    `role_key`    VARCHAR(30) NOT NULL PRIMARY KEY,
    `label`       VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL DEFAULT NULL,
    `sort_order`  INT NOT NULL DEFAULT 0,
    `is_system`   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Varsayılan roller (portal_role_capabilities FK'sı bu satırlara ihtiyaç duyar)
INSERT INTO `portal_roles` (`role_key`, `label`, `description`, `sort_order`, `is_system`) VALUES
    ('admin',  'Yönetici',         'Tüm portal bölümlerini ve işlemlerini yönetebilir.',          10, 1),
    ('editor', 'Yetkili Kullanıcı', 'Bölümleri görüntüler; destek taleplerini ve profilini yönetir.', 20, 0),
    ('viewer', 'Görüntüleme',      'Bölümleri yalnızca görüntüler, değişiklik yapamaz.',           30, 0)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `sort_order` = VALUES(`sort_order`),
    `is_system` = VALUES(`is_system`);

-- portal_role_capabilities tablosu (fresh install için)
CREATE TABLE IF NOT EXISTS `portal_role_capabilities` (
    `role_key`       VARCHAR(30) NOT NULL,
    `module_key`     VARCHAR(40) NOT NULL,
    `capability_key` VARCHAR(30) NOT NULL,
    `allowed`        TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`role_key`, `module_key`, `capability_key`),
    CONSTRAINT `fk_prc_role` FOREIGN KEY (`role_key`) REFERENCES `portal_roles` (`role_key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 115 tablosu varsa eski yetkileri yeni modele taşı
SET @old_permissions_exists := (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_role_permissions'
);

SET @sql_copy_view := IF(
    @old_permissions_exists = 1,
    'INSERT IGNORE INTO `portal_role_capabilities` (`role_key`, `module_key`, `capability_key`, `allowed`)
     SELECT `role_key`, `section_key`, ''view'', 1
     FROM `portal_role_permissions`
     WHERE `access` IN (''view'', ''manage'')',
    'DO 0'
);
PREPARE stmt_copy_view FROM @sql_copy_view;
EXECUTE stmt_copy_view;
DEALLOCATE PREPARE stmt_copy_view;

SET @sql_copy_actions := IF(
    @old_permissions_exists = 1,
    'INSERT IGNORE INTO `portal_role_capabilities` (`role_key`, `module_key`, `capability_key`, `allowed`)
     SELECT p.`role_key`, p.`section_key`, c.cap, 1
     FROM `portal_role_permissions` p
     JOIN (
         SELECT ''quotes'' AS module_key, ''approve'' AS cap
         UNION ALL SELECT ''tickets'', ''create''
         UNION ALL SELECT ''tickets'', ''update''
         UNION ALL SELECT ''profile'', ''update''
     ) c ON c.module_key = p.`section_key`
     WHERE p.`access` = ''manage''',
    'DO 0'
);
PREPARE stmt_copy_actions FROM @sql_copy_actions;
EXECUTE stmt_copy_actions;
DEALLOCATE PREPARE stmt_copy_actions;

-- Varsayılan matris (INSERT IGNORE: yöneticinin yaptığı değişiklikleri bozmaz)
INSERT IGNORE INTO `portal_role_capabilities` (`role_key`, `module_key`, `capability_key`, `allowed`) VALUES
    ('admin',  'dashboard', 'view',    1),
    ('admin',  'quotes',    'view',    1),
    ('admin',  'quotes',    'approve', 1),
    ('admin',  'quotes',    'manage',  1),
    ('admin',  'orders',    'view',    1),
    ('admin',  'tickets',   'view',    1),
    ('admin',  'tickets',   'create',  1),
    ('admin',  'tickets',   'update',  1),
    ('admin',  'tickets',   'manage',  1),
    ('admin',  'contracts', 'view',    1),
    ('admin',  'profile',   'view',    1),
    ('admin',  'profile',   'update',  1),
    ('editor', 'dashboard', 'view',    1),
    ('editor', 'quotes',    'view',    1),
    ('editor', 'quotes',    'approve', 0),
    ('editor', 'quotes',    'manage',  0),
    ('editor', 'orders',    'view',    1),
    ('editor', 'tickets',   'view',    1),
    ('editor', 'tickets',   'create',  1),
    ('editor', 'tickets',   'update',  1),
    ('editor', 'tickets',   'manage',  0),
    ('editor', 'contracts', 'view',    1),
    ('editor', 'profile',   'view',    1),
    ('editor', 'profile',   'update',  1),
    ('viewer', 'dashboard', 'view',    1),
    ('viewer', 'quotes',    'view',    1),
    ('viewer', 'quotes',    'approve', 0),
    ('viewer', 'quotes',    'manage',  0),
    ('viewer', 'orders',    'view',    1),
    ('viewer', 'tickets',   'view',    1),
    ('viewer', 'tickets',   'create',  0),
    ('viewer', 'tickets',   'update',  0),
    ('viewer', 'tickets',   'manage',  0),
    ('viewer', 'contracts', 'view',    1),
    ('viewer', 'profile',   'view',    1),
    ('viewer', 'profile',   'update',  0);

-- Eski model tablosu artık kullanılmıyor (re-runnable: DROP TABLE kaldırıldı)
