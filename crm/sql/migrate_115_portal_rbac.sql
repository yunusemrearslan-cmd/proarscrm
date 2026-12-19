-- ============================================================
-- 115 - Müşteri Portalı rol bazlı yetkilendirme
-- ------------------------------------------------------------
-- portal_users.role sütunu eklenir. Yeni portal kullanıcıları için varsayılan
-- rol "viewer" / Görüntüleme olur; bu migration sırasında zaten var olan
-- kullanıcılar eski erişimlerini korumak için bir kez "editor" yapılır.
-- Roller portal_roles, rol-bölüm yetkileri portal_role_permissions
-- tablolarında tutulur.
-- ============================================================

SET @role_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_users'
      AND COLUMN_NAME = 'role'
);

SET @sql_add_role := IF(
    @role_col_exists = 0,
    'ALTER TABLE `portal_users` ADD COLUMN `role` VARCHAR(30) NOT NULL DEFAULT ''viewer'' AFTER `full_name`',
    'DO 0'
);

PREPARE stmt_add_role FROM @sql_add_role;
EXECUTE stmt_add_role;
DEALLOCATE PREPARE stmt_add_role;

-- Sütun yeni eklendiyse mevcut kullanıcılar eski erişimini korusun (editor).
SET @sql_legacy_role := IF(
    @role_col_exists = 0,
    'UPDATE `portal_users` SET `role` = ''editor''',
    'DO 0'
);
PREPARE stmt_legacy_role FROM @sql_legacy_role;
EXECUTE stmt_legacy_role;
DEALLOCATE PREPARE stmt_legacy_role;

CREATE TABLE IF NOT EXISTS `portal_roles` (
    `role_key`    VARCHAR(30) NOT NULL PRIMARY KEY,
    `label`       VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL DEFAULT NULL,
    `sort_order`  INT NOT NULL DEFAULT 0,
    `is_system`   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT INTO `portal_roles` (`role_key`, `label`, `description`, `sort_order`)
VALUES
    ('admin',  'Yönetici',         'Tüm portal bölümlerini ve işlemlerini yönetebilir.', 10),
    ('editor', 'Yetkili Kullanıcı', 'Bölümleri görüntüler; destek taleplerini ve profilini yönetir.', 20),
    ('viewer', 'Görüntüleme',      'Bölümleri yalnızca görüntüler, değişiklik yapamaz.', 30)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `sort_order` = VALUES(`sort_order`);

CREATE TABLE IF NOT EXISTS `portal_role_permissions` (
    `role_key`    VARCHAR(30) NOT NULL,
    `section_key` VARCHAR(40) NOT NULL,
    `access`      ENUM('none','view','manage') NOT NULL DEFAULT 'none',
    `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`role_key`, `section_key`),
    CONSTRAINT `fk_prp_role` FOREIGN KEY (`role_key`) REFERENCES `portal_roles` (`role_key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Varsayılan roller (mevcut INSERT IGNORE, yöneticinin yaptığı değişiklikleri bozmaz)
INSERT IGNORE INTO `portal_role_permissions` (`role_key`, `section_key`, `access`) VALUES
    ('admin',  'dashboard', 'manage'),
    ('admin',  'quotes',    'manage'),
    ('admin',  'orders',    'manage'),
    ('admin',  'tickets',   'manage'),
    ('admin',  'contracts', 'manage'),
    ('admin',  'profile',   'manage'),
    ('editor', 'dashboard', 'view'),
    ('editor', 'quotes',    'view'),
    ('editor', 'orders',    'view'),
    ('editor', 'tickets',   'manage'),
    ('editor', 'contracts', 'view'),
    ('editor', 'profile',   'manage'),
    ('viewer', 'dashboard', 'view'),
    ('viewer', 'quotes',    'view'),
    ('viewer', 'orders',    'view'),
    ('viewer', 'tickets',   'view'),
    ('viewer', 'contracts', 'view'),
    ('viewer', 'profile',   'view');
