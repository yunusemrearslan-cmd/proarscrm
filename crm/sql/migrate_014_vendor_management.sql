-- ============================================================
-- Proars CRM - Migration 014: Vendor Management & Performance
-- ============================================================
-- mysql CLI ile çalıştırın:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_014_vendor_management.sql
-- Dosya yeniden çalıştırılabilir: görünümler CREATE OR REPLACE,
-- index'ler DROP IF EXISTS + CREATE, ayarlar INSERT IGNORE, trigger DROP IF EXISTS.
--
-- Şema notları (gerçek kolonlar):
--   invoices : invoice_no, status(draft|sent|paid|partial|overdue|cancelled),
--              issue_date, due_date, paid_at, total_amount, order_id
--   PO <-> fatura bağlantısı: invoice_items.po_item_id -> purchase_order_items.po_id
--   (invoices.order_id siparişe bağlanır, PO'ya değil)
--
-- Tedarikçi kimliği: 014 görünümlerinin tamamı vendor'ı tek kaynaktan,
-- purchase_orders.supplier_name'den türetir. customers tablosu yalnızca
-- iletişim alanlarını zenginleştirmek için ada göre LEFT JOIN edilir; satır
-- üretmez. (Eskiden vw_vendor_summary/risk customer_id üzerinden gidiyordu;
-- müşteri kaydı olmayan tedarikçi risk kartında hiç görünmüyordu.)
-- ============================================================

-- Bağlantıyı şemanın charset/collation'ı ile eşitle; aksi halde mysql CLI
-- latin1 ile bağlanıp görünüm içindeki Türkçe sabitleri bozuyor.
SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. TEDARİKÇİ ÖZETİ (Vendor Summary)
--    Kimlik: purchase_orders.supplier_name (tek kaynak).
--    Görünüm müşteri tablosuna bağlanmaz: vendor_id, vergi ve iletişim
--    kolonları yoktur. Tek kimlik purchase_orders.supplier_name'dir.
--    Soft-delete edilmiş PO'lar 013 görünümleriyle tutarlı olarak sayılmaz.
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_summary AS
SELECT
    COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
    po.currency AS currency,
    COUNT(po.id) AS total_purchase_orders,
    SUM(CASE WHEN po.status IN ('pending', 'confirmed') THEN 1 ELSE 0 END) AS open_po_count,
    SUM(CASE WHEN po.status = 'received' THEN 1 ELSE 0 END) AS received_po_count,
    SUM(CASE WHEN po.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_po_count,
    SUM(CASE WHEN po.status = 'received' THEN po.grand_total ELSE 0 END) AS total_spent,
    AVG(CASE WHEN po.status = 'received' THEN po.grand_total ELSE NULL END) AS avg_order_value,
    MAX(po.updated_at) AS last_po_date
FROM purchase_orders po
WHERE po.deleted_at IS NULL
GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'), po.currency;

-- ------------------------------------------------------------
-- 2. AÇIK PO'LAR (Outstanding POs)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_outstanding_pos AS
SELECT
    po.id AS po_id,
    po.po_no AS po_number,
    po.status AS po_status,
    po.order_date AS po_date,
    po.expected_delivery AS expected_delivery_date,
    po.currency AS currency,
    po.grand_total AS po_total,
    po.supplier_name AS vendor_name,
    (SELECT COUNT(*) FROM purchase_order_items poi WHERE poi.po_id = po.id) AS item_count,
    (SELECT SUM(poi.line_total) FROM purchase_order_items poi WHERE poi.po_id = po.id) AS items_total,
    DATEDIFF(CURDATE(), po.order_date) AS days_since_order,
    CASE
        WHEN po.status = 'pending' AND DATEDIFF(CURDATE(), po.order_date) > 30 THEN 'Yüksek - 30+ gün'
        WHEN po.status = 'pending' AND DATEDIFF(CURDATE(), po.order_date) > 14 THEN 'Orta - 15-30 gün'
        WHEN po.status = 'confirmed' THEN 'Onay Bekliyor'
        WHEN po.status = 'pending_approval' THEN 'Onay Bekliyor'
        ELSE 'Açık'
    END AS priority_status
FROM purchase_orders po
WHERE po.status IN ('pending', 'pending_approval', 'confirmed')
ORDER BY
    CASE
        WHEN po.status = 'pending' AND DATEDIFF(CURDATE(), po.order_date) > 30 THEN 1
        WHEN po.status = 'pending' AND DATEDIFF(CURDATE(), po.order_date) > 14 THEN 2
        WHEN po.status = 'confirmed' THEN 3
        ELSE 4
    END,
    po.order_date ASC;

-- ------------------------------------------------------------
-- 3. TEDARİKÇİ PERFORMANSI (Vendor Performance)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_performance AS
SELECT
    COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
    po.currency AS currency,
    COUNT(po.id) AS total_orders,
    ROUND(
        COUNT(CASE WHEN po.status = 'received' THEN 1 END)
        / NULLIF(COUNT(po.id), 0)
        * 100
    , 2) AS completion_rate_pct,
    SUM(CASE WHEN po.status = 'received' THEN po.grand_total ELSE 0 END) AS total_spent,
    AVG(CASE WHEN po.status = 'received' THEN po.grand_total ELSE NULL END) AS avg_order_value,
    ROUND(
        COUNT(CASE
            WHEN po.status IN ('pending', 'confirmed')
            AND DATEDIFF(CURDATE(), po.order_date) > 30
            THEN 1
        END)
        / NULLIF(COUNT(po.id), 0)
        * 100
    , 2) AS delay_rate_pct,
    MAX(po.order_date) AS last_order_date,
    COUNT(CASE WHEN po.status = 'received'
        AND po.order_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
        THEN 1 END) AS recent_received_count,
    ROUND(AVG(CASE WHEN po.status = 'received' THEN DATEDIFF(po.updated_at, po.order_date) ELSE NULL END), 2) AS avg_cycle_time_days
FROM purchase_orders po
WHERE po.deleted_at IS NULL
GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'), po.currency
ORDER BY total_spent DESC;

-- ------------------------------------------------------------
-- 4. TEDARİKÇİ ÖDEME GEÇMİŞİ (Vendor Payment History)
--    PO -> PO kalemi -> fatura kalemi -> fatura zinciri üzerinden bağlanır.
--    Aynı fatura birden fazla kalemle eşleşebileceği için GROUP BY ile tekilleştirilir.
--    Para birimi (invoices.total_currency) 046 ile eklendi; kart tutarı
--    (durum + PB) bazında toplar. Bu tanım 046 ile birebir aynıdır, böylece
--    dosyalar sırası ne olursa olsun sonuç aynı görünüm olur (014'ü tekrar
--    çalıştırmak 046'nın eklediği kolonu düşürmez).
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_payment_history AS
SELECT po.id                                                  AS po_id,
       po.po_no                                               AS po_number,
       po.status                                              AS po_status,
       po.order_date                                          AS po_date,
       COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
       inv.id                                                 AS invoice_id,
       inv.invoice_no                                         AS invoice_number,
       inv.total_amount                                       AS invoice_amount,
       inv.total_currency                                     AS currency,
       CASE WHEN inv.payment_status IS NOT NULL THEN inv.payment_status ELSE inv.status END AS payment_status,
       inv.paid_at                                            AS payment_date,
       TO_DAYS(inv.issue_date) - TO_DAYS(po.order_date)        AS days_to_invoice,
       TO_DAYS(COALESCE(inv.paid_at, CURDATE())) - TO_DAYS(inv.issue_date) AS days_to_payment,
       CASE
           WHEN inv.status = 'paid' THEN 'paid'
           WHEN inv.status = 'overdue' THEN '30_days_overdue'
           WHEN inv.status = 'cancelled' THEN 'cancelled'
           WHEN inv.status IN ('draft', 'sent', 'partial') AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN '30_days_overdue'
           WHEN inv.status IN ('draft', 'sent', 'partial') AND inv.due_date < CURDATE() THEN 'overdue'
           ELSE 'pending'
       END                                                    AS payment_reminder_flag
FROM purchase_orders po
JOIN purchase_order_items poi ON poi.po_id = po.id
JOIN invoice_items ii         ON ii.po_item_id = poi.id
JOIN invoices inv             ON inv.id = ii.invoice_id
WHERE po.deleted_at IS NULL
GROUP BY po.id, po.po_no, po.status, po.order_date,
         COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'),
         inv.id, inv.invoice_no, inv.total_amount, inv.total_currency,
         inv.status, inv.paid_at, inv.issue_date, inv.due_date
ORDER BY CASE
             WHEN inv.status IN ('overdue', 'draft', 'sent', 'partial') AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN 1
             WHEN inv.status IN ('draft', 'sent', 'partial') THEN 2
             ELSE 3
         END,
         po.order_date DESC;

-- ------------------------------------------------------------
-- 5. TEDARİKÇİ RİSKİ (Vendor Risk)
--    Skor üç bileşenden hesaplanır: total_spent (harcama kademesi, en çok 7)
--    + open_po_count (açık PO, en çok 3) + ödeme gecikmesi (en çok 3).
--    Ödeme bileşeni 047 ile eklendi: yalnızca harcamaya bakan skor, vadesi
--    geçmiş faturası olan tedarikçiyi "risk yok" gösteriyordu. Ödeme görünümü
--    aynı anahtarla (vendor_name = purchase_orders.supplier_name) bağlanır;
--    böylece dört görünüm tek tedarikçi kimliği kullanır.
--    Tanım 047 ile birebir aynıdır; iki dosya sırası ne olursa olsun sonuç
--    aynı görünüm olur.
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_risk AS
SELECT
    TRIM(REGEXP_REPLACE(v.vendor_name, '[[:space:]]+', ' ')) AS vendor_name,
 v.currency AS currency,
    v.total_purchase_orders,
    v.total_spent,
    v.open_po_count,
    CASE
        WHEN v.total_spent > 100000 THEN 3
        WHEN v.total_spent > 50000 THEN 2
        WHEN v.total_spent > 0 THEN 1
        ELSE 0
    END AS financial_exposure_level,
    -- 0-10 ölçeği: harcama kademesi (en çok 7) + açık PO (en çok 3)
    -- + ödeme gecikmesi (en çok 3)
    ROUND(LEAST(10,
        (CASE
            WHEN v.total_spent > 100000 THEN 7
            WHEN v.total_spent > 50000  THEN 5
            WHEN v.total_spent > 10000  THEN 3
            WHEN v.total_spent > 0      THEN 1.5
            ELSE 0
        END)
        + LEAST(v.open_po_count * 1.0, 3)
        + CASE
            WHEN COALESCE(pay.overdue_30, 0) > 0 THEN 3
            WHEN COALESCE(pay.overdue_any, 0) > 0 THEN 1.5
            ELSE 0
          END
    ), 1) AS risk_score_10,
    COALESCE(pay.overdue_invoice_count, 0) AS overdue_invoice_count,
    CASE
        WHEN COALESCE(pay.overdue_30, 0) > 0 THEN '30_days_overdue'
        WHEN COALESCE(pay.overdue_any, 0) > 0 THEN 'overdue'
        ELSE ''
    END AS payment_flag
FROM vw_vendor_summary v
    LEFT JOIN (
        SELECT COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
               po.currency AS currency,
               SUM(payment_reminder_flag = '30_days_overdue') AS overdue_30,
               SUM(payment_reminder_flag = 'overdue')         AS overdue_any,
               COUNT(DISTINCT CASE
                   WHEN payment_reminder_flag IN ('overdue', '30_days_overdue') THEN invoice_id
               END) AS overdue_invoice_count
        FROM vw_vendor_payment_history
        JOIN purchase_orders po ON vw_vendor_payment_history.po_id = po.id
        GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'), po.currency
    ) pay ON pay.vendor_name = v.vendor_name AND pay.currency = v.currency;

-- ------------------------------------------------------------
-- 6. INDEX'LER (yeniden çalıştırılabilir)
-- ------------------------------------------------------------
DROP INDEX IF EXISTS idx_vendor_performance ON purchase_orders;
CREATE INDEX IF NOT EXISTS idx_vendor_performance ON purchase_orders(supplier_name, status, order_date);

DROP INDEX IF EXISTS idx_outstanding_pos ON purchase_orders;
CREATE INDEX IF NOT EXISTS idx_outstanding_pos ON purchase_orders(status, order_date);

-- idx_payment_history: invoices(order_id, status, issue_date)
-- invoices_ibfk_1 (order_id → orders.id) bu indexin ilk kolonuna dayanır, bu
-- yüzden DROP + CREATE yapılmaz (ERROR 1553). MariaDB 10.4
-- "CREATE INDEX" destekler: tek ifade, yeniden çalıştırılabilir,
-- FK'ye dokunmaz. (Bu dosyanın ilk sürümündeki information_schema +
-- PREPARE/EXECUTE koruması gereksizdi.)
CREATE INDEX IF NOT EXISTS idx_payment_history ON invoices(order_id, status, issue_date);


-- ------------------------------------------------------------
-- 7. TEDARİKÇİ AYARLARI
--    ayarlar dosyaya kaydedildi; okumak içinayar_oku() gibi bir yardımcı fonksiyon gerekir.
-- ------------------------------------------------------------
-- 8. DENETİM TETİKLEYİCİSİ
-- ------------------------------------------------------------
-- Gövde tek bir INSERT olduğu için BEGIN/END ve DELIMITER gerekmez;
-- böylece trigger PDO::exec() ile de (tek ifade olarak) oluşturulabilir.
DROP TRIGGER IF EXISTS tr_vendor_info_after_update;

CREATE TRIGGER tr_vendor_info_after_update
AFTER UPDATE ON customers
FOR EACH ROW
INSERT INTO audit_log (table_name, record_id, action, new_values, created_at)
VALUES ('customers', OLD.id, 'update',
        CONCAT('company_name:', NEW.company_name, ',contact_person:', COALESCE(NEW.contact_person, '')), NOW());
