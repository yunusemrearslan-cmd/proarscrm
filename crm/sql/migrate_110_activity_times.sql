-- -----------------------------------------------------------
-- 110 – Aktivitelere başlangıç/bitiş saati ekle (takvim görünümü)
-- -----------------------------------------------------------
-- Aktivite tarihi zaten due_date (DATE) kolonunda tutulur. Takvim
-- görünümünde saatli etkinlik gösterebilmek için isteğe bağlı
-- start_time / end_time kolonları eklenir. Mevcut kayıtlar NULL kalır
-- (saatsiz etkinlik). MariaDB yeniden çalıştırılabilir.
-- Run:
--   php crm/sql/run_migration.php crm/sql/migrate_110_activity_times.sql
-- -----------------------------------------------------------

ALTER TABLE activities
    ADD COLUMN IF NOT EXISTS start_time TIME NULL DEFAULT NULL AFTER due_date,
    ADD COLUMN IF NOT EXISTS end_time TIME NULL DEFAULT NULL AFTER start_time;
