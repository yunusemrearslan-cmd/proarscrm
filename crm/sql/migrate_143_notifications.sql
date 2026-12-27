-- ============================================================
-- Proars CRM - in-app notifications (143)
-- ============================================================
CREATE TABLE IF NOT EXISTS `notifications` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`       INT(10) UNSIGNED NOT NULL,
    `event`         VARCHAR(60) NOT NULL,
    `title`         VARCHAR(255) NOT NULL,
    `body`          TEXT NULL,
    `related_type`  VARCHAR(50) NULL,
    `related_id`    INT(10) UNSIGNED NULL,
    `is_read`       TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notifications_user_read` (`user_id`, `is_read`),
    KEY `idx_notifications_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
