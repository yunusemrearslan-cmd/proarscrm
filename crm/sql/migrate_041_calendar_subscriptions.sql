-- Proars CRM - Migration 041: Per-user calendar feed tokens
-- Bu migration, ics_generator.php ?token=... endpoint'ini güvenli hale getirir.
-- Her kullanıcıya ait token'lar calendar_subscriptions tablosunda saklanır ve
-- ICS endpoint yalnızca oturum açmış, token'ını gelir kullanıcıya servis eder.

CREATE TABLE IF NOT EXISTS `calendar_subscriptions` (
    `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id`      INT UNSIGNED NOT NULL,
    `token`        VARBINARY(32) NOT NULL,
    `allowed_type` ENUM('activities', 'pos', 'both') NOT NULL DEFAULT 'both',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` DATETIME NULL,
    `revoked_at`  DATETIME NULL,
    UNIQUE KEY `uq_calendar_subscriptions_user_token` (`user_id`, `token`),
    KEY `idx_calendar_subscriptions_token` (`token`),
    CONSTRAINT `fk_calendar_subscriptions_user_id`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
