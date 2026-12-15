-- ============================================================
-- migrate_078: tedarikçi adı normalizasyonu (trim + boşluk sadeleştirme)
-- ============================================================
-- Aynı tedarikçi farklı boşluklarla kaydedilirse ('Arena Bilgisayar' ve
-- 'Arena Bilgisayar ') dört kart onu iki ayrı tedarikçi sayıyordu.
--
-- Tüm tedarikçi görünümleri artık aynı ifadeyi kullanır:
--   COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor')
-- Bu ifade baş/son boşluğu atar, satır içindeki çoklu boşlukları (sekme ve
-- satır sonu dahil) tek boşluğa indirir. Boş ad 'Bilinmiyor' olur.
-- Küçük/büyük harf bilerek değiştirilmez (iki farklı firma birleşmesin).
--
-- Sıra: ödeme geçmişi -> özet -> performans -> risk.
-- vw_vendor_risk adı iki normalize kaynaktan aldığı için sonda kurulur.
-- Dosya yeniden çalıştırılabilir: CREATE OR REPLACE VIEW.
-- ============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. vw_vendor_payment_history — normalize vendor_name
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_payment_history AS
SELECT po.id                                                  AS po_id,
       po.po_no                                               AS po_number,
       po.status                                              AS po_status,
       po.order_date                                          AS po_date,
       COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor')
                                                              AS vendor_name,
       inv.id                                                 AS invoice_id,
       inv.invoice_no                                         AS invoice_number,
       inv.total_amount                                       AS invoice_amount,
       inv.total_currency                                     AS currency,
       CASE
           WHEN inv.payment_status IS NOT NULL THEN inv.payment_status
           ELSE inv.status
       END                                                    AS payment_status,
       inv.paid_at                                            AS payment_date,
       TO_DAYS(inv.issue_date) - TO_DAYS(po.order_date)       AS days_to_invoice,
       TO_DAYS(COALESCE(inv.paid_at, CURDATE())) - TO_DAYS(inv.issue_date) AS days_to_payment,
       CASE
           WHEN inv.paid_at IS NULL THEN TO_DAYS(CURDATE()) - TO_DAYS(inv.issue_date)
           ELSE NULL
       END                                                    AS days_since_issue,
       CASE
           WHEN inv.status = 'paid' THEN 'paid'
           WHEN inv.status = 'overdue' THEN '30_days_overdue'
           WHEN inv.status = 'cancelled' THEN 'cancelled'
           WHEN inv.status IN ('draft', 'sent', 'partial')
               AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN '30_days_overdue'
           WHEN inv.status IN ('draft', 'sent', 'partial') AND inv.due_date < CURDATE() THEN 'overdue'
           ELSE 'pending'
       END                                                    AS payment_reminder_flag
FROM (((purchase_orders po
       JOIN purchase_order_items poi ON poi.po_id = po.id)
      JOIN invoice_items ii ON ii.po_item_id = poi.id)
     JOIN invoices inv ON inv.id = ii.invoice_id)
WHERE po.deleted_at IS NULL
GROUP BY po.id, po.po_no, po.status, po.order_date,
         COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'),
         inv.id, inv.invoice_no, inv.total_amount, inv.total_currency,
         inv.status, inv.paid_at, inv.issue_date, inv.due_date
ORDER BY CASE
           WHEN inv.status IN ('overdue', 'draft', 'sent', 'partial') AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN 1
           WHEN inv.status IN ('draft', 'sent', 'partial') THEN 2
           ELSE 3
       END, po.order_date DESC;

-- ------------------------------------------------------------
-- 2. vw_vendor_summary — normalize vendor_name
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
GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'),
         po.currency;

-- ------------------------------------------------------------
-- 3. vw_vendor_performance — normalize vendor_name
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
GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'),
         po.currency
ORDER BY total_spent DESC;

-- ------------------------------------------------------------
-- 4. vw_vendor_risk — normalize kaynaklardan beslenir
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_vendor_risk AS
SELECT
    TRIM(REGEXP_REPLACE(v.vendor_name, '[[:space:]]+', ' ')) AS vendor_name,
    v.currency AS currency,
    v.total_purchase_orders,
    v.total_spent,
    v.open_po_count,
    v.received_po_count,
    v.cancelled_po_count,
    CASE
        WHEN v.open_po_count > 0 THEN 'Açık (pending/confirmed)'
        WHEN v.received_po_count > 0 AND v.open_po_count = 0 THEN 'Teslim Alındı'
        WHEN v.cancelled_po_count > 0 AND v.open_po_count = 0 AND v.received_po_count = 0 THEN 'İptal'
        ELSE 'Bilinmiyor'
    END AS po_status,
    CASE
        WHEN v.total_spent > 100000 THEN 3
        WHEN v.total_spent > 50000 THEN 2
        WHEN v.total_spent > 0 THEN 1
        ELSE 0
    END AS financial_exposure_level,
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
    SELECT vendor_name,
           currency,
           SUM(payment_reminder_flag = '30_days_overdue') AS overdue_30,
           SUM(payment_reminder_flag = 'overdue')         AS overdue_any,
           COUNT(DISTINCT CASE
               WHEN payment_reminder_flag IN ('overdue', '30_days_overdue') THEN invoice_id
           END) AS overdue_invoice_count
    FROM vw_vendor_payment_history
    GROUP BY vendor_name, currency
) pay ON pay.vendor_name = v.vendor_name AND pay.currency = v.currency;
