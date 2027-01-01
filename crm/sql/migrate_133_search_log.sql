-- ============================================================
-- 133 — Search performance monitoring log
-- ============================================================
-- Tracks search queries for performance monitoring and analytics.
-- Records search term, result count, execution time, and user.
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `search_log` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `user_id` int(11) NOT NULL DEFAULT 0,
    `search_query` varchar(255) NOT NULL,
    `result_count` int(11) NOT NULL DEFAULT 0,
    `execution_time_ms` int(11) NOT NULL DEFAULT 0,
    `created_at` timestamp NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_search_log_user` (`user_id`),
    KEY `idx_search_log_query` (`search_query`),
    KEY `idx_search_log_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;