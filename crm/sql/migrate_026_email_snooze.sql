-- ============================================================
-- Proars CRM - email snooze (026)
-- Adds snooze_until column to mail_messages for snooze feature.
-- ============================================================

ALTER TABLE `mail_messages`
    ADD COLUMN IF NOT EXISTS `snooze_until` DATETIME NULL DEFAULT NULL AFTER `folder_before_trash`,
    ADD INDEX IF NOT EXISTS `idx_mail_messages_snooze` (`snooze_until`);

-- Ensure existing rows have NULL snooze_until (already default).
UPDATE `mail_messages` SET `snooze_until` = NULL WHERE `snooze_until` IS NULL;
