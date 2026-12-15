-- ============================================================
-- Proars CRM - Satın Alma Teslim Alma (receive) şeması (022)
--
-- 1) purchase_orders.goods_receipt_no : teslim alma (irsaliye) numarası
--    receive.php bu sütuna yazıyor; sütun yoksa UPDATE hata veriyordu.
-- 2) invoices.po_id : faturanın eşleştiği satın alma siparişi
--    (purchase/index.php fatura eşleşmesini bu sütun üzerinden yapıyor)
-- 3) purchase_order_items.received_quantity : satır bazında teslim alınan
--    miktar. Kısmi teslimde kalan miktar (quantity - received_quantity)
--    tekrar teslim alınabilir; PO yalnızca tüm satırlar tamamlanınca
--    'received' durumuna geçer.
--
-- MariaDB 10.4+ : IF NOT EXISTS sayesinde betik tekrar çalıştırılabilir.
-- ============================================================

ALTER TABLE `purchase_orders`
    ADD COLUMN IF NOT EXISTS `goods_receipt_no` VARCHAR(64) NULL AFTER `approval_status`;

ALTER TABLE `invoices`
    ADD COLUMN IF NOT EXISTS `po_id` INT(10) UNSIGNED NULL AFTER `order_id`,
    ADD INDEX IF NOT EXISTS `idx_po_id` (`po_id`);

ALTER TABLE `purchase_order_items`
    ADD COLUMN IF NOT EXISTS `received_quantity` INT(11) NOT NULL DEFAULT 0 AFTER `quantity`;
