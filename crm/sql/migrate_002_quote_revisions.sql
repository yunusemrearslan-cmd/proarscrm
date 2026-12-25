-- ============================================================
-- Proars CRM - Teklif Revizyon Geçmişi (v2)
-- MariaDB 10.4+ üzerinde güvenle tekrar tekrar çalıştırılabilir.
-- Veri silmez/değiştirmez; yalnızca kolon + tablo ekler.
-- ============================================================

-- quotes: güncel revizyon numarası
-- MariaDB 10.4+ destekler; information_schema/PREPARE koruması gerekmez.
ALTER TABLE `quotes`
    ADD COLUMN IF NOT EXISTS `revision_no` INT UNSIGNED NOT NULL DEFAULT 0;

-- Revizyon anlık görüntüleri (snapshot JSON)
CREATE TABLE IF NOT EXISTS `quote_revisions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `quote_id` INT UNSIGNED NOT NULL,
    `revision_no` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NULL,
    `status` VARCHAR(50) NULL,
    `currency` VARCHAR(5) NULL,
    `grand_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `item_count` INT NOT NULL DEFAULT 0,
    `snapshot` LONGTEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_quote_revision` (`quote_id`, `revision_no`),
    KEY `idx_qr_quote` (`quote_id`),
    CONSTRAINT `fk_qr_quote` FOREIGN KEY (`quote_id`)
        REFERENCES `quotes`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
