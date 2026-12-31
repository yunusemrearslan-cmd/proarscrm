-- ============================================================
-- Proars CRM - Email sync health history (182)
-- Stores every processed IMAP sync result so admins can see
-- per-account success/failure rates over time.
-- ============================================================
CREATE TABLE IF NOT EXISTS `mail_sync_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account_id` int(10) unsigned NOT NULL,
  `ok` tinyint(1) NOT NULL DEFAULT 0,
  `new_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `error_message` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_msr_account_created` (`account_id`,`created_at`),
  KEY `idx_msr_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
