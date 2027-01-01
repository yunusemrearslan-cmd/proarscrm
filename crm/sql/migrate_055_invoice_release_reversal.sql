-- migration_055 – Invoice payment release reversal
-- -------------------------------------------------
-- 1️⃣  Add three columns to the invoices table so we can record
--     who released it, when, and why.  If the columns already exist
--     the ALTER is a no‑op.
-- -------------------------------------------------
ALTER TABLE `invoices`
    ADD COLUMN IF NOT EXISTS `released_by`   INT UNSIGNED NULL AFTER `paid_at`,
    ADD COLUMN IF NOT EXISTS `released_at`   DATETIME NULL AFTER `released_by`,
    ADD COLUMN IF NOT EXISTS `release_reason` VARCHAR(100) NULL AFTER `released_at`;

-- -------------------------------------------------
-- 2️⃣  Optional: keep a history log of every release/unrelease
--     action.  This table is small and can be indexed later if needed.
-- -------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoice_payment_releases` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `released_at` DATETIME NOT NULL,
    `reason` VARCHAR(100) NOT NULL,
    INDEX `idx_inv` (`invoice_id`),
    INDEX `idx_user` (`user_id`),
    CONSTRAINT `fk_release_inv` FOREIGN KEY (`invoice_id`)
        REFERENCES `invoices`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_release_user` FOREIGN KEY (`user_id`)
        REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- rollback
-- DROP TABLE IF EXISTS `invoice_payment_releases`;
-- ALTER TABLE `invoices` DROP COLUMN `released_by`, `released_at`, `release_reason`;
