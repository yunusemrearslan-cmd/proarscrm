-- ============================================================
-- 142 - Portal RBAC geçmişi IP adresi
-- ------------------------------------------------------------
-- Portal rol ve yetki değişikliklerinde değiştirenin ve geri alanın
-- IP adresini saklar. Denetim izi yönetim ekranında gösterilir.
-- ============================================================

ALTER TABLE `portal_rbac_history`
    ADD COLUMN IF NOT EXISTS `ip_address` VARCHAR(45) NULL DEFAULT NULL AFTER `changed_by_name`,
    ADD COLUMN IF NOT EXISTS `reverted_by_ip` VARCHAR(45) NULL DEFAULT NULL AFTER `reverted_by_name`,
    ADD KEY IF NOT EXISTS `idx_prh_ip` (`ip_address`);
