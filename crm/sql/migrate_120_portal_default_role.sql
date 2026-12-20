-- ============================================================
-- 120 - Yeni portal kullanıcıları için varsayılan rol: viewer
-- ------------------------------------------------------------
-- Mevcut portal kullanıcılarının rolleri değiştirilmez; yalnızca
-- role sütunu belirtilmeden oluşturulan yeni kayıtlar viewer olur.
-- ============================================================

SET @portal_users_role_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'portal_users'
      AND COLUMN_NAME = 'role'
);
SET @sql_portal_users_role_modify := IF(
    @portal_users_role_col_exists > 0,
    "ALTER TABLE `portal_users` MODIFY COLUMN `role` VARCHAR(30) NOT NULL DEFAULT 'viewer'",
    'DO 0'
);
PREPARE stmt_portal_users_role_modify FROM @sql_portal_users_role_modify;
EXECUTE stmt_portal_users_role_modify;
DEALLOCATE PREPARE stmt_portal_users_role_modify;
