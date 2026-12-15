-- ============================================================
-- Proars CRM - Migration 012: Aktivite / Görev / Hatırlatma Modülü
-- ============================================================

-- ------------------------------------------------------------
-- 1. AKTİVİLLER TABLOSU (Activities)
-- ------------------------------------------------------------
-- Tüm aktivite tipleri: call, meeting, email, note, follow_up, reminder
-- Linked to: quotes, orders, customers, products, purchase_orders
CREATE TABLE IF NOT EXISTS `activities` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `activity_no` VARCHAR(30) NOT NULL UNIQUE,
    `activity_type` ENUM('call', 'meeting', 'email', 'note', 'follow_up', 'reminder') NOT NULL DEFAULT 'call',
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `linked_type` ENUM('quote', 'order', 'customer', 'product', 'purchase_order', 'manual') NOT NULL DEFAULT 'manual',
    `linked_id` INT UNSIGNED DEFAULT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `due_date` DATE DEFAULT NULL,
    `reminder_date` DATE DEFAULT NULL,
    `reminder_sent` TINYINT(1) NOT NULL DEFAULT 0,
    `status` ENUM('pending', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
    `completed_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_activity_type` (`activity_type`),
    INDEX `idx_activity_linked` (`linked_type`, `linked_id`),
    INDEX `idx_activity_user` (`user_id`),
    INDEX `idx_activity_due` (`due_date`),
    INDEX `idx_activity_status` (`status`),
    INDEX `idx_activity_no` (`activity_no`),
    CONSTRAINT `fk_activity_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 2. VARSAYILAN AYARLAR
-- ------------------------------------------------------------
INSERT INTO `stock_settings` (`min_stock_alert`, `notify_low_stock`, `default_currency`) VALUES
(5, 1, 'TRY')
ON DUPLICATE KEY UPDATE `min_stock_alert` = 5;

-- ------------------------------------------------------------
-- 3. TETİKLEİCİ: Aktivite oluşturulduğunda uyarı oluştur
-- ------------------------------------------------------------
-- NOT: Buradaki trigger blogu bozuktu (tek satirda literal \n kacislari).
-- Govdesi bos oldugu icin hicbir sey yapmiyordu; aktivite uyarilari uygulama
-- kodunda uretildiginden tanim kaldirildi.
