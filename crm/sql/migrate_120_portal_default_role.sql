-- ============================================================
-- 120 - Yeni portal kullanıcıları için varsayılan rol: viewer
-- ------------------------------------------------------------
-- Mevcut portal kullanıcılarının rolleri değiştirilmez; yalnızca
-- role sütunu belirtilmeden oluşturulan yeni kayıtlar viewer olur.
-- ============================================================

ALTER TABLE `portal_users`
    MODIFY COLUMN `role` VARCHAR(30) NOT NULL DEFAULT 'viewer';
