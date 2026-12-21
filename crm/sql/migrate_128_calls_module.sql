-- ============================================================
-- 128 - Çağrı (Telefon) Modülü
-- ------------------------------------------------------------
-- Kalıcı çağrı kayıtları, görüşme notları, olay günlüğü,
-- katılımcılar, kapanış durumları, kullanıcı dahili bilgisi,
-- aktivite bağlantısı ve modül yetki kayıtları.
-- Silme yoktur: kayıtlar yalnız eklenir veya güncellenir.
-- Yeniden çalıştırılabilir (MariaDB IF NOT EXISTS / INSERT IGNORE).
-- ============================================================

CREATE TABLE IF NOT EXISTS `call_outcomes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL,
    `label` VARCHAR(150) NOT NULL,
    `badge` VARCHAR(30) NOT NULL DEFAULT 'secondary',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_system` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_call_outcomes_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT IGNORE INTO `call_outcomes` (`code`, `label`, `badge`, `sort_order`, `is_system`) VALUES
('reached',            'Ulaşıldı',                                 'success',   10, 1),
('unreached',          'Ulaşılmadı',                               'danger',    20, 1),
('unavailable',        'Müsaitliği olmadığı için görüşülemedi',    'warning',   30, 1),
('wrong_number',       'Yanlış numara',                            'dark',      40, 1),
('callback_requested', 'Geri arama istendi',                       'info',      50, 1);

CREATE TABLE IF NOT EXISTS `calls` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `call_no` VARCHAR(30) NOT NULL,
    `direction` ENUM('inbound','outbound') NOT NULL DEFAULT 'outbound',
    `provider` VARCHAR(30) NOT NULL DEFAULT 'mock',
    `provider_call_id` VARCHAR(128) DEFAULT NULL,
    `from_number` VARCHAR(40) DEFAULT NULL,
    `to_number` VARCHAR(40) DEFAULT NULL,
    `extension` VARCHAR(30) DEFAULT NULL,
    `agent_user_id` INT UNSIGNED DEFAULT NULL,
    `customer_id` INT UNSIGNED DEFAULT NULL,
    `contact_id` INT UNSIGNED DEFAULT NULL,
    `linked_type` VARCHAR(30) NOT NULL DEFAULT 'none',
    `linked_id` INT UNSIGNED DEFAULT NULL,
    `activity_id` INT UNSIGNED DEFAULT NULL,
    `ticket_id` INT UNSIGNED DEFAULT NULL,
    `status` ENUM('ringing','answered','held','ended') NOT NULL DEFAULT 'ringing',
    `outcome_id` INT UNSIGNED DEFAULT NULL,
    `interaction_note` MEDIUMTEXT DEFAULT NULL,
    `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `answered_at` DATETIME DEFAULT NULL,
    `ended_at` DATETIME DEFAULT NULL,
    `created_by` INT UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_calls_no` (`call_no`),
    UNIQUE KEY `uq_calls_provider_call` (`provider`, `provider_call_id`),
    KEY `idx_calls_agent` (`agent_user_id`),
    KEY `idx_calls_customer` (`customer_id`),
    KEY `idx_calls_status` (`status`),
    KEY `idx_calls_created` (`created_at`),
    KEY `idx_calls_ticket` (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `call_notes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `call_id` INT UNSIGNED NOT NULL,
    `author_user_id` INT UNSIGNED NOT NULL,
    `body` MEDIUMTEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_call_notes_call_author` (`call_id`, `author_user_id`),
    KEY `idx_call_notes_call` (`call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `call_events` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `call_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED DEFAULT NULL,
    `event_type` VARCHAR(40) NOT NULL,
    `message` VARCHAR(500) DEFAULT NULL,
    `payload_json` TEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_call_events_call` (`call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `call_participants` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `call_id` INT UNSIGNED NOT NULL,
    `role` VARCHAR(20) NOT NULL DEFAULT 'third',
    `number` VARCHAR(40) DEFAULT NULL,
    `extension` VARCHAR(30) DEFAULT NULL,
    `channel_id` VARCHAR(128) DEFAULT NULL,
    `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `left_at` DATETIME DEFAULT NULL,
    KEY `idx_call_participants_call` (`call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `user_telephony` (
    `user_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `extension` VARCHAR(30) DEFAULT NULL,
    `sip_secret_enc` TEXT DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Aktivite bağlantısı: call_id + ticket bağlantı tipi
ALTER TABLE `activities`
    ADD COLUMN IF NOT EXISTS `call_id` INT UNSIGNED NULL DEFAULT NULL AFTER `linked_id`;

SET @activities_linked_type_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'activities'
      AND COLUMN_NAME = 'linked_type'
);
SET @sql_activities_linked_type_modify := IF(
    @activities_linked_type_col_exists > 0,
    "ALTER TABLE `activities` MODIFY COLUMN `linked_type` ENUM('quote','order','customer','product','purchase_order','manual','ticket') NOT NULL DEFAULT 'manual'",
    'DO 0'
);
PREPARE stmt_activities_linked_type_modify FROM @sql_activities_linked_type_modify;
EXECUTE stmt_activities_linked_type_modify;
DEALLOCATE PREPARE stmt_activities_linked_type_modify;

-- Modül kataloğu: çağrı modülü (varsayılan kapalı; admin yetkilendirir)
INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES
    ('crm.calls',  'CRM · Çağrı Merkezi',  'crm',  56, 1),
    ('itsm.calls', 'IT SM · Çağrı Merkezi', 'itsm', 122, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `scope` = VALUES(`scope`), `sort_order` = VALUES(`sort_order`), `is_enabled` = VALUES(`is_enabled`);
