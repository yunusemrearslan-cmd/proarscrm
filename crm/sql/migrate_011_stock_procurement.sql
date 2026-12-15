-- ============================================================
-- Proars CRM - Migration 011: Stok & Satın Alma Modülü
-- ============================================================

-- ------------------------------------------------------------
-- 1. SATIN TALİPLERİ TABLOSU (Purchase Orders)
-- ------------------------------------------------------------
-- Tedarikçi ile ilişkili satın talepleri/istemleri
-- Status: pending → confirmed → received → cancelled
CREATE TABLE IF NOT EXISTS `purchase_orders` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `po_no` VARCHAR(30) NOT NULL UNIQUE,
    `customer_id` INT UNSIGNED DEFAULT NULL,
    `supplier_name` VARCHAR(255) NOT NULL,
    `supplier_contact` VARCHAR(100) DEFAULT NULL,
    `supplier_phone` VARCHAR(20) DEFAULT NULL,
    `supplier_email` VARCHAR(150) DEFAULT NULL,
    `status` ENUM('pending', 'confirmed', 'received', 'cancelled') NOT NULL DEFAULT 'pending',
    `order_date` DATE NOT NULL,
    `expected_delivery` DATE DEFAULT NULL,
    `delivery_address` TEXT DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `total_vat` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `grand_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_po_no` (`po_no`),
    INDEX `idx_po_status` (`status`),
    INDEX `idx_po_customer` (`customer_id`),
    INDEX `idx_po_created` (`created_at`),
    CONSTRAINT `fk_po_customer` FOREIGN KEY (`customer_id`)
        REFERENCES `customers`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 2. SATIN TALİP KALEMLERİ TABLOSU (Purchase Order Items)
-- ------------------------------------------------------------
-- PO satırları: ürün, miktar, fiyat
CREATE TABLE IF NOT EXISTS `purchase_order_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `po_id` INT UNSIGNED NOT NULL,
    `product_id` INT UNSIGNED DEFAULT NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `stock_code` VARCHAR(50) DEFAULT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `discount_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `vat_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    `line_subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `line_vat` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `sort_order` INT NOT NULL DEFAULT 0,
    INDEX `idx_po_item` (`po_id`),
    INDEX `idx_po_item_product` (`product_id`),
    CONSTRAINT `fk_po_item_po` FOREIGN KEY (`po_id`)
        REFERENCES `purchase_orders`(`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_po_item_product` FOREIGN KEY (`product_id`)
        REFERENCES `products`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 3. STOK HAREKETLERİ TABLOSU (Stock Movements)
-- ------------------------------------------------------------
-- Tüm stok hareketleri: alım, satış, adjustment, transfer
CREATE TABLE IF NOT EXISTS `stock_movements` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `movement_type` ENUM('purchase', 'sale', 'adjustment', 'transfer', 'return') NOT NULL DEFAULT 'purchase',
    `reference_type` ENUM('purchase_order', 'order', 'adjustment', 'transfer', 'return') NOT NULL,
    `reference_id` INT UNSIGNED NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `stock_code` VARCHAR(50) NOT NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 0,
    `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `total_cost` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `reason` VARCHAR(255) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_movement_product` (`product_id`),
    INDEX `idx_movement_type` (`movement_type`),
    INDEX `idx_movement_reference` (`reference_type`, `reference_id`),
    INDEX `idx_movement_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 4. STOK AYARLARI TABLOSU (Stock Settings)
-- ------------------------------------------------------------
-- Düşük stok uyarı eşikleri ve varsayılan peril
CREATE TABLE IF NOT EXISTS `stock_settings` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `min_stock_alert` INT NOT NULL DEFAULT 5,
    `notify_low_stock` TINYINT(1) NOT NULL DEFAULT 1,
    `default_currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 5. VARSAYILAN AYARLAR
-- ------------------------------------------------------------
INSERT INTO `stock_settings` (`min_stock_alert`, `notify_low_stock`, `default_currency`) VALUES
(5, 1, 'TRY');

-- ------------------------------------------------------------
-- 6. TETİKLEİCİ: Sipariş oluşturulduğunda stok hareketi oluştur
-- ------------------------------------------------------------
-- NOT: Buradaki trigger tanimi bozuktu (govde tek fiziksel satirdaydi, satir
-- sonlari literal \n kacisi olarak yazilmisti) ve bu yuzden hic olusmadi.
-- Tanimlar crm/sql/migrate_016_stock_audit_triggers.sql dosyasina tasindi.
