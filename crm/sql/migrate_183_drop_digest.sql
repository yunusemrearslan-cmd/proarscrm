-- ============================================================
-- Proars CRM - Drop notification digest mode (183)
-- Removes users.digest_mode column and notification_digest_queue table.
-- ============================================================

-- Drop the digest_mode column from users table
ALTER TABLE `users`
  DROP COLUMN `digest_mode`;

-- Drop the notification_digest_queue table
DROP TABLE IF EXISTS `notification_digest_queue`;

-- Backfill mail_sync_uid_failures from legacy mail_sync_retries rows.
-- Keeps active failure visibility after upgrade (old rows remain visible).
CREATE TABLE IF NOT EXISTS `mail_sync_uid_failures` (
  `account_id` int(10) unsigned NOT NULL,
  `folder` varchar(100) NOT NULL,
  `imap_uid` bigint(20) unsigned NOT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `last_failed_at` datetime DEFAULT NULL,
  `skipped_at` datetime DEFAULT NULL,
  PRIMARY KEY (`account_id`,`folder`,`imap_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO mail_sync_uid_failures (account_id, folder, imap_uid, attempts, last_error, last_failed_at, skipped_at)
SELECT r.account_id, r.folder, r.imap_uid, r.attempts, r.last_error, r.updated_at,
       CASE WHEN r.attempts >= 3 THEN r.updated_at ELSE NULL END
FROM mail_sync_retries r
LEFT JOIN mail_sync_uid_failures f
  ON f.account_id = r.account_id AND f.folder = r.folder AND f.imap_uid = r.imap_uid
WHERE f.account_id IS NULL;
