-- ============================================================
-- 101 - Invoice payment release controls
-- ------------------------------------------------------------
-- Adds release tracking columns, release audit table and the
-- manager-approved exception table used by the web payment
-- release workflow (three-way match + duplicate invoice check).
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `invoices`
    ADD COLUMN IF NOT EXISTS `released_by` INT UNSIGNED NULL AFTER `paid_at`,
    ADD COLUMN IF NOT EXISTS `released_at` DATETIME NULL AFTER `released_by`,
    ADD COLUMN IF NOT EXISTS `release_reason` VARCHAR(255) NULL AFTER `released_at`;

CREATE TABLE IF NOT EXISTS `invoice_payment_releases` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `released_at` DATETIME NOT NULL,
    `reason` VARCHAR(255) NOT NULL DEFAULT '',
    INDEX `idx_invoice_payment_releases_invoice` (`invoice_id`),
    INDEX `idx_invoice_payment_releases_user` (`user_id`),
    CONSTRAINT `fk_invoice_payment_releases_invoice`
        FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `invoice_payment_exceptions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT UNSIGNED NOT NULL,
    `requested_by` INT UNSIGNED NOT NULL,
    `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reason` VARCHAR(255) NOT NULL,
    `three_way_status` VARCHAR(32) NULL,
    `duplicate_status` VARCHAR(64) NULL,
    `details` TEXT NULL,
    `status` ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    `reviewed_by` INT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` VARCHAR(500) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_invoice_payment_exceptions_invoice` (`invoice_id`),
    INDEX `idx_invoice_payment_exceptions_status` (`status`),
    CONSTRAINT `fk_invoice_payment_exceptions_invoice`
        FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- rollback
-- DROP TABLE IF EXISTS `invoice_payment_exceptions`;
-- DROP TABLE IF EXISTS `invoice_payment_releases`;
-- ALTER TABLE `invoices` DROP COLUMN `release_reason`, `released_at`, `released_by`;
