-- ============================================================
-- 015 — Purchase invoice matching (table only)
-- ------------------------------------------------------------
-- Creates the invoice_items table. The receive trigger is defined in
-- migration 086 and only copies ordered values. Match status is set by
-- modules/purchase/workflow/three_way_match.php.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoice_items` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT UNSIGNED NOT NULL,
    `po_item_id` INT UNSIGNED DEFAULT NULL,
    `product_id` INT UNSIGNED DEFAULT NULL,
    `stock_code` VARCHAR(50) DEFAULT NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `ordered_quantity` INT NOT NULL DEFAULT 1,
    `ordered_unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `ordered_currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `ordered_line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `invoiced_quantity` INT NOT NULL DEFAULT 1,
    `invoiced_unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `invoiced_currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
    `invoiced_line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `quantity_variance` INT NOT NULL DEFAULT 0,
    `amount_variance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `match_status` ENUM('matched', 'partial', 'unmatched', 'overpayment')
        NOT NULL DEFAULT 'unmatched',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_invoice_item_inv` (`invoice_id`),
    INDEX `idx_invoice_item_po_item` (`po_item_id`),
    INDEX `idx_invoice_item_match` (`match_status`),
    CONSTRAINT `fk_invoice_item_inv`
        FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`)
            ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_invoice_item_po_item`
        FOREIGN KEY (`po_item_id`) REFERENCES
            `purchase_order_items`(`id`)
            ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;