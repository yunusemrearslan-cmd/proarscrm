-- ============================================================
-- Proars CRM - Drop notification digest mode (183)
-- Removes users.digest_mode column and notification_digest_queue table.
-- ============================================================

-- Drop the digest_mode column from users table
ALTER TABLE `users`
  DROP COLUMN `digest_mode`;

-- Drop the notification_digest_queue table
DROP TABLE IF EXISTS `notification_digest_queue`;
