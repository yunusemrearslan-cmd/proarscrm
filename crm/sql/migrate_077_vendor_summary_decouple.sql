-- ============================================================
-- migrate_077: vw_vendor_summary — müşteri bağını kaldır
-- ============================================================
-- vw_vendor_summary yalnızca purchase_orders satırlarından beslenir.
-- Görünümde müşteri tablosundan türeyen kolon kalmaz:
--   - vendor_id (her zaman NULL idi, müşteri kaydı varmış gibi görünüyordu)
--   - vergi / iletişim kolonları (company_name eşleşmesiyle customers'tan
--     zenginleştirilen contact/phone/email/tax alanları)
-- Tek tedarikçi kimliği purchase_orders.supplier_name'dir.
--
-- vw_vendor_risk bu kolonu seçtiği için önce düşürülür, sonra yeniden kurulur.
-- Dosya yeniden çalıştırılabilir: DROP VIEW IF EXISTS + CREATE OR REPLACE.
-- ============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. Bağımlı görünümü kaldır (vendor_id'yi seçiyordu)
-- ------------------------------------------------------------
DROP VIEW IF EXISTS vw_vendor_risk;

-- ------------------------------------------------------------
-- 2. vw_vendor_summary — müşteri bağı olmadan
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
-- 3. vw_vendor_risk — vendor_id olmadan, tanım 071 ile aynı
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
