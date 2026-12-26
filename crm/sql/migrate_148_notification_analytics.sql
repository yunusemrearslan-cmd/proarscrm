-- ============================================================
-- Proars CRM - notification analytics (148)
-- ============================================================
CREATE TABLE IF NOT EXISTS `notification_analytics` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event` VARCHAR(60) NOT NULL,
    `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `stat_date` DATE NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_na_event_date` (`event`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
