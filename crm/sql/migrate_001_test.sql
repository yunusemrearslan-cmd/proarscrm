-- ============================================================
-- Proars CRM - Migration 001: Test Migration
-- ============================================================

-- Test table for migration rollback verification
CREATE TABLE IF NOT EXISTS `test_migration_001` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL DEFAULT '',
    `value` VARCHAR(50) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Insert a test row
INSERT INTO `test_migration_001` (`name`, `value`) VALUES ('Test', 'migration');
