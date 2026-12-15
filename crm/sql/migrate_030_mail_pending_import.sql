-- -----------------------------------------------------------------
-- 030 – Mail pending import queue
-- -----------------------------------------------------------------
-- E-postalar müşteri kaydıyla eşleşmediğinde (from_email yok) çağrılara
-- dönüştürülmeden önce inceleme/kaydetmek için basit bir kuyruk tablosu.
-- mailFetchAccount döndürdüğü 'pending' statüsü ile yönetilir.
-- -----------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `mail_pending_import` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id`       VARCHAR(255) NOT NULL,
  `from_email`       VARCHAR(190) NOT NULL,
  `subject`          VARCHAR(500) NOT NULL DEFAULT '',
  `body_text`        MEDIUMTEXT NOT NULL,
  `received_at`      DATETIME NULL DEFAULT NULL,
  `status`           ENUM('pending','reviewed','processed') NOT NULL DEFAULT 'pending',
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at`     DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pending_message_id` (`message_id`),
  KEY `idx_pending_email` (`from_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- -----------------------------------------------------------------
-- İstatistik sütunu mail_fetch_account içinde eklenmesi
-- (zaten var ama burada tanımlayalım)
-- -----------------------------------------------------------------

ALTER TABLE mail_fetch_account_stats ADD COLUMN IF NOT EXISTS pending INT UNSIGNED NOT NULL DEFAULT 0;
-- (eğer tablo yoksa yorum satırı olarak bırakılabilir; migration yalnızca var olanı düzeltir)
