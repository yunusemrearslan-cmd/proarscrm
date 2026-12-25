-- proars_crm migrate_103: add resent_at timestamp to mail_outbox
-- Re-runnable MariaDB migration.

ALTER TABLE `mail_outbox`
    ADD COLUMN IF NOT EXISTS `resent_at` DATETIME NULL DEFAULT NULL AFTER `created_at`;
