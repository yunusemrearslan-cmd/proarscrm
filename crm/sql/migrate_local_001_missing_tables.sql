-- ============================================================
-- Proars CRM - Lokal kurulum için eksik tablo/sütun tamamlama
-- Gerekçe: sql/proars_crm.sql yalnızca ilk 7 tabloyu içerir (2026-05-19).
-- Kod ise aşağıdaki ek tabloları/sütunları kullanır. Bu dosya
-- "IF NOT EXISTS / ADD COLUMN IF NOT EXISTS" mantığıyla güvenle
-- tekrar çalıştırılabilir (MariaDB 10.4 uyumlu değildir; bu yüzden
-- sütun eklemelerde hata alırsanız ilgili satırı atlayın).
-- Çalıştırma sırası: 1) proars_crm.sql  2) bu dosya  3) update_db.php
-- ============================================================

-- ---------- QUOTES: sonradan eklenen sütunlar ----------
ALTER TABLE `quotes` ADD COLUMN IF NOT EXISTS `frontpage_id` INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `quotes` ADD COLUMN IF NOT EXISTS `content` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `quotes` ADD COLUMN IF NOT EXISTS `total_discount` DECIMAL(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `quotes` ADD COLUMN IF NOT EXISTS `reminder_sent_at` DATETIME NULL DEFAULT NULL;

-- status alanı: kod tablosu dinamik (örn. sözlü_onay_alındı) olduğu için
-- ENUM yerine VARCHAR yapılır. Mevcut ENUM değerleri korunur.
-- (MariaDB'de IF NOT EXISTS desteklenmez; hata verirse manuel uygulayın)
-- ALTER TABLE `quotes` MODIFY COLUMN `status` VARCHAR(50) NOT NULL DEFAULT 'pending';

-- ---------- PRODUCTS: maliyet fiyatı ----------
ALTER TABLE `products` ADD COLUMN IF NOT EXISTS `cost_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00;

-- ---------- QUOTE_ITEMS: iskontolu kaydetme (save.php + kâr JOIN'i kullanır) ----------
ALTER TABLE `quote_items` ADD COLUMN IF NOT EXISTS `discount_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `quote_items` ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

-- ---------- Teklif durumları (dinamik) ----------
CREATE TABLE IF NOT EXISTS `quote_statuses` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `label` VARCHAR(100) NOT NULL,
    `badge` VARCHAR(20) NOT NULL DEFAULT 'secondary',
    `icon` VARCHAR(50) NOT NULL DEFAULT 'bi-circle',
    `sort_order` INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT IGNORE INTO `quote_statuses` (`code`, `label`, `badge`, `icon`, `sort_order`) VALUES
('pending', 'Beklemede', 'warning', 'bi-clock', 1),
('sözlü_onay_alındı', 'Sözlü Onay Alındı', 'info', 'bi-telephone-inbound', 2),
('approved', 'Onaylandı', 'success', 'bi-check-circle', 3),
('rejected', 'Reddedildi', 'danger', 'bi-x-circle', 4),
('cancelled', 'İptal', 'secondary', 'bi-slash-circle', 5);

-- ---------- Dipnotlar ----------
CREATE TABLE IF NOT EXISTS `footnotes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `content` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `quote_footnotes` (
    `quote_id` INT UNSIGNED NOT NULL,
    `footnote_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`quote_id`, `footnote_id`),
    CONSTRAINT `fk_qf_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_qf_footnote` FOREIGN KEY (`footnote_id`) REFERENCES `footnotes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Önsayfalar (kapak) ----------
CREATE TABLE IF NOT EXISTS `frontpages` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `content` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Belgelerim ----------
CREATE TABLE IF NOT EXISTS `documents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `file_name` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `quote_documents` (
    `quote_id` INT UNSIGNED NOT NULL,
    `document_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`quote_id`, `document_id`),
    CONSTRAINT `fk_qd_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_qd_document` FOREIGN KEY (`document_id`) REFERENCES `documents`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Banka hesapları ----------
CREATE TABLE IF NOT EXISTS `bank_accounts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `bank_name` VARCHAR(255) NOT NULL DEFAULT '',
    `branch` VARCHAR(255) NULL,
    `iban` VARCHAR(50) NULL,
    `show_on_quote` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Müşteri yetkilileri ----------
CREATE TABLE IF NOT EXISTS `customer_contacts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `customer_id` INT UNSIGNED NOT NULL,
    `name_surname` VARCHAR(150) NOT NULL,
    `title` VARCHAR(100) NULL,
    `email` VARCHAR(150) NULL,
    `phone` VARCHAR(30) NULL,
    `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
    CONSTRAINT `fk_cc_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `quote_contacts` (
    `quote_id` INT UNSIGNED NOT NULL,
    `contact_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`quote_id`, `contact_id`),
    CONSTRAINT `fk_qc_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_qc_contact` FOREIGN KEY (`contact_id`) REFERENCES `customer_contacts`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Demo takibi ----------
CREATE TABLE IF NOT EXISTS `demo_tracking` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `quote_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `demo_date` DATE NOT NULL,
    `demo_end_date` DATE NOT NULL,
    `status` VARCHAR(30) NOT NULL DEFAULT 'teslim_edildi',
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_demo_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `demo_tracking_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `demo_tracking_id` INT UNSIGNED NOT NULL,
    `quote_item_id` INT UNSIGNED NULL,
    `product_id` INT UNSIGNED NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `quote_quantity_at_save` INT NULL,
    CONSTRAINT `fk_dti_demo` FOREIGN KEY (`demo_tracking_id`) REFERENCES `demo_tracking`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `demo_tracking_item_serials` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `demo_tracking_item_id` INT UNSIGNED NOT NULL,
    `serial_no` VARCHAR(100) NOT NULL,
    CONSTRAINT `fk_dtis_item` FOREIGN KEY (`demo_tracking_item_id`) REFERENCES `demo_tracking_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------- Mail logları (update_db.php ile aynı) ----------
CREATE TABLE IF NOT EXISTS `quote_email_logs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `quote_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `to_emails` TEXT NOT NULL,
    `cc_emails` TEXT,
    `subject` VARCHAR(255),
    `status` VARCHAR(20) DEFAULT 'success',
    `error_message` TEXT,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_qel_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
