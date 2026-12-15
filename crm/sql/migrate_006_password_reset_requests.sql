-- ============================================================
-- Proars CRM - Migration 006: Şifre Sıfırlama İstek Günlüğü
-- forgot_password.php aynı kullanıcı / IP için saatlik limitte
-- kaç mail gönderildiğini bu tablodan sayar.
-- Güvenle tekrar çalıştırılabilir.
-- ============================================================

CREATE TABLE IF NOT EXISTS `password_reset_requests` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_prr_user_created` (`user_id`, `created_at`),
    INDEX `idx_prr_ip_created` (`ip_address`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
