-- ============================================================
-- Proars CRM - Migration 043: calendar_subscriptions.revoked_at
-- Çalıştırma: php crm/sql/run_migration.php crm/sql/migrate_043_calendar_subscriptions_revoked_at.sql
-- ============================================================
-- Neden: migration 041 kolonu tanımlıyor ama canlı tablo farklı bir yoldan
-- oluştuğu için `revoked_at` yok. Sonuç:
--   * ics_generator.php  -> "Unknown column 'revoked_at'" (takvim aboneliği 500)
--   * manage_tokens.php  -> INSERT/UPDATE revoked_at ile çalışıyor, o da kırık
-- Bu dosya kolonu yalnızca yoksa ekler; yeniden çalıştırılabilir.
-- ============================================================

SET NAMES utf8mb4;

-- MariaDB 10.4+ destekler; information_schema/PREPARE koruması gerekmez.
ALTER TABLE `calendar_subscriptions`
    ADD COLUMN IF NOT EXISTS `revoked_at` DATETIME NULL AFTER `last_used_at`;
