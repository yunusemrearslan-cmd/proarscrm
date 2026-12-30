-- ============================================================
-- Proars CRM - drop unused notification_user_settings table (176)
-- ============================================================
-- The notification_user_settings table was removed from the baseline schema.
-- Quiet hours and timezone are now stored in the notification_preferences table.
-- It is no longer used by the application (no code references).
DROP TABLE IF EXISTS `notification_user_settings`;
