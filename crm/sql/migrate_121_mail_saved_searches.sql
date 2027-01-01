-- -----------------------------------------------------------
-- 121 - E-posta: kayıtlı aramalar
--  * Kullanıcı bazlı gelişmiş arama filtrelerini saklar.
-- MariaDB yeniden çalıştırılabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_121_mail_saved_searches.sql
-- -----------------------------------------------------------

CREATE TABLE IF NOT EXISTS `mail_saved_searches` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT(10) UNSIGNED NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `filters` TEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_mail_saved_search_user_name` (`user_id`, `name`),
    KEY `idx_mail_saved_search_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
