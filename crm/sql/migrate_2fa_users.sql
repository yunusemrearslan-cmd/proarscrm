-- proars_crm migrate_2fa: add 2FA fields to portal_users table
-- Added via separate PHP script after initial table creation

-- TOTP secret (base32, 32 chars)
ALTER TABLE `portal_users`
    ADD COLUMN IF NOT EXISTS `totp_secret` VARCHAR(32) NULL DEFAULT NULL AFTER `full_name`;

-- TOTP last verified at
ALTER TABLE `portal_users`
    ADD COLUMN IF NOT EXISTS `totp_verified_at` DATETIME NULL DEFAULT NULL AFTER `totp_secret`;

-- Failed attempt counter
ALTER TABLE `portal_users`
    ADD COLUMN IF NOT EXISTS `totp_failed_attempts` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `totp_verified_at`;

-- Lock until timestamp (locked after 5 failed attempts for 15 minutes)
ALTER TABLE `portal_users`
    ADD COLUMN IF NOT EXISTS `totp_locked_until` DATETIME NULL DEFAULT NULL AFTER `totp_failed_attempts`;

-- Encrypted/hashed backup recovery codes (JSON array of password_hash values)
ALTER TABLE `portal_users`
    ADD COLUMN IF NOT EXISTS `backup_codes` TEXT NULL DEFAULT NULL AFTER `totp_locked_until`;
