-- ============================================================
-- Proars CRM - add related_id to notification_queue (151)
-- ============================================================
SET @nq_related_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'notification_queue'
      AND COLUMN_NAME = 'related_id'
);
SET @nq_related_col_ddl := IF(
    @nq_related_col_exists = 0,
    'ALTER TABLE `notification_queue` ADD COLUMN `related_id` BIGINT UNSIGNED NULL AFTER `recipients_json`',
    'DO 0'
);
PREPARE stmt FROM @nq_related_col_ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @nq_idx_exists := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'notification_queue'
      AND INDEX_NAME = 'idx_nq_related'
);
SET @nq_idx_ddl := IF(
    @nq_idx_exists = 0,
    'CREATE INDEX `idx_nq_related` ON `notification_queue` (`event`, `related_id`, `created_at`)',
    'DO 0'
);
PREPARE stmt FROM @nq_idx_ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
