-- proars_crm migrate_009: ITSM field service

-- 1) Müşteri cihaz envanteri
CREATE TABLE IF NOT EXISTS `customer_devices` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `customer_id` INT UNSIGNED NOT NULL,
    `product_id` INT UNSIGNED NULL,
    `device_type` ENUM('server','pc','laptop','printer','network','ups','other') NOT NULL DEFAULT 'other',
    `brand` VARCHAR(80) NULL,
    `model` VARCHAR(120) NULL,
    `serial_no` VARCHAR(120) NULL,
    `asset_tag` VARCHAR(80) NULL,
    `location` VARCHAR(150) NULL,
    `purchase_date` DATE NULL,
    `warranty_start` DATE NULL,
    `warranty_end` DATE NULL,
    `warranty_type` ENUM('vendor','proars','none') NOT NULL DEFAULT 'none',
    `status` ENUM('active','in_service','retired','lost') NOT NULL DEFAULT 'active',
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_dev_customer` (`customer_id`),
    KEY `idx_dev_serial` (`serial_no`),
    KEY `idx_dev_warranty` (`warranty_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 2) Saha servisi işleri
CREATE TABLE IF NOT EXISTS `field_jobs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `job_no` VARCHAR(30) NOT NULL UNIQUE,
    `ticket_id` INT UNSIGNED NULL,
    `customer_id` INT UNSIGNED NOT NULL,
    `device_id` INT UNSIGNED NULL,
    `assigned_user_id` INT UNSIGNED NULL,
    `planned_start` DATETIME NULL,
    `planned_end` DATETIME NULL,
    `actual_start` DATETIME NULL,
    `actual_end` DATETIME NULL,
    `status` ENUM('planned','en_route','on_site','done','cancelled','no_show') NOT NULL DEFAULT 'planned',
    `address` VARCHAR(255) NULL,
    `contact_name` VARCHAR(120) NULL,
    `contact_phone` VARCHAR(30) NULL,
    `checkin_lat` DECIMAL(10,7) NULL,
    `checkin_lng` DECIMAL(10,7) NULL,
    `checkout_lat` DECIMAL(10,7) NULL,
    `checkout_lng` DECIMAL(10,7) NULL,
    `work_minutes` INT NULL,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_fj_ticket` (`ticket_id`),
    KEY `idx_fj_customer` (`customer_id`),
    KEY `idx_fj_assigned` (`assigned_user_id`),
    KEY `idx_fj_planned` (`planned_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 3) Servis formu (+ müşteri imzası)
CREATE TABLE IF NOT EXISTS `service_forms` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `form_no` VARCHAR(30) NOT NULL UNIQUE,
    `type` ENUM('onsite','remote','workshop') NOT NULL DEFAULT 'onsite',
    `ticket_id` INT UNSIGNED NULL,
    `field_job_id` INT UNSIGNED NULL,
    `customer_id` INT UNSIGNED NOT NULL,
    `device_id` INT UNSIGNED NULL,
    `reported_issue` TEXT NULL,
    `diagnosis` TEXT NULL,
    `work_done` TEXT NULL,
    `parts_used` TEXT NULL,
    `is_warranty` TINYINT(1) NOT NULL DEFAULT 0,
    `labor_hours` DECIMAL(6,2) NOT NULL DEFAULT 0,
    `labor_rate` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `vat_rate` DECIMAL(5,2) NOT NULL DEFAULT 20,
    `technician_id` INT UNSIGNED NULL,
    `customer_signature` VARCHAR(255) NULL,
    `signed_by_name` VARCHAR(120) NULL,
    `signed_at` DATETIME NULL,
    `status` ENUM('draft','pending_approval','approved','invoiced') NOT NULL DEFAULT 'draft',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_sf_ticket` (`ticket_id`),
    KEY `idx_sf_job` (`field_job_id`),
    KEY `idx_sf_device` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 4) Menü / yetki modülleri
INSERT IGNORE INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`) VALUES
('itsm.devices', 'IT SM · Cihaz Envanteri', 'itsm', 124),
('itsm.field',   'IT SM · Saha Servisi',    'itsm', 126);

-- 5) Çağrı ↔ cihaz bağlantısı
-- device_id kolonu zaten varsa eklenmez (ekstra işlem yapmıyoruz)
ALTER TABLE `tickets` ADD COLUMN IF NOT EXISTS `device_id` INT UNSIGNED NULL AFTER `customer_id`;
ALTER TABLE `tickets` ADD INDEX IF NOT EXISTS `idx_t_device` (`device_id`);

-- Saha servisi formuna parts_cost kolonu eklenir (zaten varsa atlanır)
ALTER TABLE `service_forms` ADD COLUMN IF NOT EXISTS `parts_cost` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `parts_used`;

-- ticket_events type kolonu güncellenir (zaten varsa değişmez)
SET @ticket_events_type_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ticket_events'
      AND COLUMN_NAME = 'type'
);
SET @sql_ticket_events_type_modify := IF(
    @ticket_events_type_col_exists > 0,
    "ALTER TABLE `ticket_events` MODIFY COLUMN `type` ENUM('create','note','status','assign','mail','time','resolve','field') NOT NULL DEFAULT 'note'",
    'DO 0'
);
PREPARE stmt_ticket_events_type_modify FROM @sql_ticket_events_type_modify;
EXECUTE stmt_ticket_events_type_modify;
DEALLOCATE PREPARE stmt_ticket_events_type_modify;
