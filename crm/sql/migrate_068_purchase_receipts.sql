-- migrate_068: Purchase order receipt tracking
-- Allows multiple receipts per PO with timestamps, replacing the single
-- goods_receipt_no overwrite pattern.
-- Idempotent: CREATE TABLE IF NOT EXISTS + INSERT IGNORE for existing rows.

-- -----------------------------------------------------------
-- 1. NEW TABLE: purchase_order_receipts
-- -----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `purchase_order_receipts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_id` int(10) unsigned NOT NULL,
  `received_at` datetime NOT NULL,
  `goods_receipt_no` varchar(64) DEFAULT NULL,
  `received_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `po_id` (`po_id`),
  CONSTRAINT `purchase_order_receipts_ibfk_1` FOREIGN KEY (`po_id`)
    REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- -----------------------------------------------------------
-- 2. MIGRATE EXISTING goods_receipt_no INTO THE NEW TABLE
--    (one row per PO that had a receipt number; preserves backward compat)
-- -----------------------------------------------------------
INSERT IGNORE INTO `purchase_order_receipts` (`po_id`, `received_at`, `goods_receipt_no`)
SELECT `id`, `approved_at`, `goods_receipt_no`
FROM `purchase_orders`
WHERE `goods_receipt_no` IS NOT NULL AND `approved_at` IS NOT NULL;

-- -----------------------------------------------------------
-- 3. KALICI: purchase_orders.goods_receipt_no artık tek başına kullanılmaz;
--    son receipt No'ü okumak için alt tablo sorgulanır.
--    (İsterseniz burada goods_receipt_no'yu NULL yapabilirsiniz; eski
--   sorgulara dönük uyum sağlar.)
-- -----------------------------------------------------------
-- ALTER TABLE `purchase_orders` DROP COLUMN `goods_receipt_no`;
-- (Aktif sürümde kalması istenirse bu satırı yorum satırı bırakın.)