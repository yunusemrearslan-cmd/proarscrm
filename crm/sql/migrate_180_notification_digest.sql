-- ============================================================
-- Proars CRM - Notification digest mode (180)
-- Adds users.digest_mode and the per-user digest queue table.
-- ============================================================
ALTER TABLE `users`
  ADD COLUMN `digest_mode` ENUM('none','hourly','daily') NOT NULL DEFAULT 'none' AFTER `updated_at`;

CREATE TABLE IF NOT EXISTS `notification_digest_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `email` varchar(150) NOT NULL,
  `recipient_name` varchar(100) DEFAULT NULL,
  `event` varchar(60) NOT NULL,
  `data_json` mediumtext DEFAULT NULL,
  `context` varchar(50) DEFAULT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ndq_user_pending` (`user_id`,`sent_at`,`created_at`),
  KEY `idx_ndq_related` (`related_type`,`related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
