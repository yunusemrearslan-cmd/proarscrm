-- mail_accounts.error_count sütununu ekler (senkron hata sayacı).
-- Bu sürüm .sql olduğu için run_migration.php --all tarafından otomatik uygulanır.
-- Sütun zaten varsa hiçbir şey yapmaz.
SET @has_error_count := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'mail_accounts' AND column_name = 'error_count'
);
SET @ddl := IF(@has_error_count = 0,
    'ALTER TABLE `mail_accounts` ADD COLUMN IF NOT EXISTS `error_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `last_status`',
    'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
