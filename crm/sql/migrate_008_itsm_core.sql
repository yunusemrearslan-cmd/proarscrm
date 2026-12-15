-- proars_crm migrate_008: ITSM core (re-runnable)
-- Same pattern as migrate_002: information_schema guard + PREPARE/EXECUTE

-- 1) Rol: yönetici (manager) rolü eklenir
-- Kolon zaten tanımlıysa ALTER'i atlar (MySQL 8 ADD COLUMN IF NOT EXISTS desteklemez)
SET @role_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'role'
);

SET @sql_modify_role := IF(
    @role_col_exists = 0,
    'ALTER TABLE `users` MODIFY COLUMN `role` ENUM("admin","manager","user") NOT NULL DEFAULT "user"',
    'SELECT 0'
);

PREPARE stmt_modify_role FROM @sql_modify_role;
EXECUTE stmt_modify_role;
DEALLOCATE PREPARE stmt_modify_role;

-- 2) Modül kataloğu (Admin Kontrol bu tablodan yönetir)
CREATE TABLE IF NOT EXISTS `app_modules` (
    `module_key` VARCHAR(50) NOT NULL PRIMARY KEY,
    `label` VARCHAR(100) NOT NULL,
    `scope` ENUM('crm','itsm') NOT NULL DEFAULT 'crm',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT IGNORE INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`) VALUES
('crm.dashboard',   'CRM · Panel',               'crm',  10),
('crm.quotes',      'CRM · Teklifler',           'crm',  20),
('crm.customers',   'CRM · Müşteriler',          'crm',  30),
('crm.products',    'CRM · Ürünler',             'crm',  40),
('crm.demo',        'CRM · Demo Takibi',         'crm',  50),
('crm.documents',   'CRM · Belgelerim',          'crm',  60),
('crm.reports',     'CRM · Raporlar',            'crm',  70),
('crm.users',       'CRM · Kullanıcılar',        'crm',  80),
('crm.settings',    'CRM · Ayarlar',             'crm',  90),
('itsm.dashboard',  'IT SM · Servis Paneli',     'itsm', 110),
('itsm.tickets',    'IT SM · Çağrılar',          'itsm', 120),
('itsm.reports',    'IT SM · Servis Raporları',  'itsm', 130);

-- 3) Kullanıcı bazlı modül yetkileri
CREATE TABLE IF NOT EXISTS `user_module_permissions` (
    `user_id` INT UNSIGNED NOT NULL,
    `module_key` VARCHAR(50) NOT NULL,
    `access` ENUM('none','view','manage') NOT NULL DEFAULT 'view',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `module_key`),
    KEY `idx_ump_module` (`module_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 4) Çağrı kategorileri + SLA politikaları
CREATE TABLE IF NOT EXISTS `ticket_categories` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT IGNORE INTO `ticket_categories` (`id`, `name`, `sort_order`) VALUES