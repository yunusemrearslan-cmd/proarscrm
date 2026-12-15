-- ============================================================
-- Proars CRM - Migration 004: Şifre Sıfırlama Jetonları
-- forgot_password.php / reset_password.php tarafından kullanılır.
-- Güvenle tekrar çalıştırılabilir.
-- ============================================================

CREATE TABLE IF NOT EXISTS `password_resets` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_resets_user` (`user_id`),
    UNIQUE KEY `uq_resets_token` (`token_hash`),
    INDEX `idx_resets_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
