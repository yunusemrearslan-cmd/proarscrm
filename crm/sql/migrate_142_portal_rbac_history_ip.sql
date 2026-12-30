-- ============================================================
-- 142 - Portal RBAC geçmişi IP adresi
-- ------------------------------------------------------------
-- Portal rol ve yetki değişikliklerinde değiştirenin ve geri alanın
-- IP adresini saklar. Denetim izi yönetim ekranında gösterilir.
-- Sütunlar ve indeks zaten varsa hiçbir şey yapmaz.
-- ============================================================

SET @prh_ip_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_rbac_history'
      AND COLUMN_NAME = 'ip_address'
);
SET @prh_ip_col_ddl := IF(
    @prh_ip_col_exists = 0,
    'ALTER TABLE `portal_rbac_history` ADD COLUMN `ip_address` VARCHAR(45) NULL DEFAULT NULL AFTER `changed_by_name`',
    'DO 0'
);
PREPARE stmt_prh_ip_col FROM @prh_ip_col_ddl;
EXECUTE stmt_prh_ip_col;
DEALLOCATE PREPARE stmt_prh_ip_col;

SET @prh_reverted_ip_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_rbac_history'
      AND COLUMN_NAME = 'reverted_by_ip'
);
SET @prh_reverted_ip_col_ddl := IF(
    @prh_reverted_ip_col_exists = 0,
    'ALTER TABLE `portal_rbac_history` ADD COLUMN `reverted_by_ip` VARCHAR(45) NULL DEFAULT NULL AFTER `reverted_by_name`',
    'DO 0'
);
PREPARE stmt_prh_reverted_ip_col FROM @prh_reverted_ip_col_ddl;
EXECUTE stmt_prh_reverted_ip_col;
DEALLOCATE PREPARE stmt_prh_reverted_ip_col;

SET @prh_ip_idx_exists := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_rbac_history'
      AND INDEX_NAME = 'idx_prh_ip'
);
SET @prh_ip_idx_ddl := IF(
    @prh_ip_idx_exists = 0,
    'CREATE INDEX `idx_prh_ip` ON `portal_rbac_history` (`ip_address`)',
    'DO 0'
);
PREPARE stmt_prh_ip_idx FROM @prh_ip_idx_ddl;
EXECUTE stmt_prh_ip_idx;
DEALLOCATE PREPARE stmt_prh_ip_idx;
