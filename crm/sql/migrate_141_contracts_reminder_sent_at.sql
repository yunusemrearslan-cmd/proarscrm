-- ============================================================
-- 141 - Sözleşme hatırlatma izi
-- ------------------------------------------------------------
-- reminder_mailer.php sözleşmelerde c.reminder_sent_at sütununu
-- okuyor ve yazıyor. Sütun yoksa hatırlatma adımı hata veriyordu.
-- quotes tablosundaki aynı sütunla aynı tip: DATETIME NULL.
-- Idempotent.
-- ============================================================

ALTER TABLE `contracts`
    ADD COLUMN IF NOT EXISTS `reminder_sent_at` DATETIME DEFAULT NULL AFTER `auto_renew`;
