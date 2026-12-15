-- ============================================================
-- Proars CRM - Migration 056: Service Invoice Items
-- Links service forms to invoice drafts with labour and parts lines
-- ============================================================

CREATE TABLE IF NOT EXISTS `service_invoice_items` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `invoice_id` INT UNSIGNED NOT NULL,
  `service_form_id` INT UNSIGNED NOT NULL,
  `item_type` ENUM('labour', 'part') NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `quantity` INT NOT NULL DEFAULT 1,
  `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `currency` VARCHAR(5) NOT NULL DEFAULT 'TRY',
  `line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `match_status` ENUM('matched', 'unmatched') NOT NULL DEFAULT 'unmatched',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
      ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_svc_inv_inv` (`invoice_id`),
  INDEX `idx_svc_inv_svc` (`service_form_id`),
  INDEX `idx_svc_inv_match` (`match_status`),
  CONSTRAINT `fk_svc_inv_item_inv`
    FOREIGN KEY (`invoice_id`)
    REFERENCES `invoices`(`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_svc_inv_item_svc`
    FOREIGN KEY (`service_form_id`)
    REFERENCES `service_forms`(`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Index for quick lookup of uninvoiced service forms
CREATE INDEX IF NOT EXISTS idx_service_forms_invoiced
  ON service_forms(status, customer_id, created_at)
  WHERE status = 'invoiced';
