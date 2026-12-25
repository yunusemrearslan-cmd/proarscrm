-- 017: Satın alma teslim alma (receive) akışının yazdığı irsaliye numarası.
-- purchase/save.php "receive" dalı goods_receipt_no kolonuna yazar; kolon
-- yoksa akış uyarı ile duruyordu (durum "pending" kalıyor, stok hareketi yok).
-- MariaDB 10.0+ ADD COLUMN IF NOT EXISTS destekler: yeniden çalıştırılabilir.

ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS goods_receipt_no VARCHAR(64) NULL AFTER approved_at;
