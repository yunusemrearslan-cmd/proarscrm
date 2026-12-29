CREATE TABLE IF NOT EXISTS `notification_user_settings` (
  `user_id` int(10) unsigned NOT NULL,
  `quiet_hours_start` tinyint(4) DEFAULT NULL,
  `quiet_hours_end` tinyint(4) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migrate existing sentinel rows.
INSERT INTO `notification_user_settings` (user_id, quiet_hours_start, quiet_hours_end)
SELECT user_id, quiet_hours_start, quiet_hours_end
FROM `notification_preferences`
WHERE event = '__quiet_hours__' AND (quiet_hours_start IS NOT NULL OR quiet_hours_end IS NOT NULL)
ON DUPLICATE KEY UPDATE
  quiet_hours_start = VALUES(quiet_hours_start),
  quiet_hours_end = VALUES(quiet_hours_end);

-- Remove sentinel rows.
DELETE FROM `notification_preferences` WHERE event = '__quiet_hours__';
