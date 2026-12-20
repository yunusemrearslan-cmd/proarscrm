-- ============================================================
-- Proars CRM - Revizyon tablosuna dual-currency sütunları ekle
-- ============================================================

ALTER TABLE `quote_revisions`
    ADD COLUMN IF NOT EXISTS `second_currency` VARCHAR(5) NULL AFTER `currency`,
    ADD COLUMN IF NOT EXISTS `exchange_rate` DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER `second_currency`;
