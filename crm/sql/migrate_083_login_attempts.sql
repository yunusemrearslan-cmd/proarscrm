-- migrate_083: login attempt log
-- Failed logins are counted per IP in a short window.
-- CREATE IF NOT EXISTS makes this file safe to run again.

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `username` VARCHAR(255) DEFAULT NULL,
    `success` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_login_ip_created` (`ip_address`, `created_at`),
    INDEX `idx_login_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
