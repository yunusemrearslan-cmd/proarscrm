-- 018: Üç yönlü eşleştirme ve ödeme serbest bırakma alanları.
-- three_way_match.php bu kolonlara yazıyor; şemada yoktu (motor SUB-STEP 2e'de
-- "Unknown column" ile duruyordu). Ödeme tarihi için yeni kolon eklenmez:
-- mevcut invoices.paid_at kullanılır. Filtre sorgusu invoices üzerinden
-- yapılmadığı için (invoice_items JOIN) ek index eklenmez.
-- MariaDB 10.0+ ADD COLUMN destekler: yeniden çalıştırılabilir.

ALTER TABLE invoices
    ADD COLUMN match_status VARCHAR(32) NULL AFTER status,
    ADD COLUMN payment_status VARCHAR(16) NOT NULL DEFAULT 'pending' AFTER match_status;
