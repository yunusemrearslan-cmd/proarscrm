-- 019: Toplu işlemler için yumuşak silme desteği
-- Satın talep ve aktivitelerde "iptal + arşivle" akışı deleted_at ile işaretlenir;
-- listeler deleted_at IS NULL filtresiyle çalışır, kayıt veritabanında kalır.

ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER updated_at;

ALTER TABLE purchase_orders
    ADD INDEX IF NOT EXISTS idx_po_deleted (deleted_at);

ALTER TABLE activities
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER updated_at;

ALTER TABLE activities
    ADD INDEX IF NOT EXISTS idx_activity_deleted (deleted_at);
