-- ============================================================
-- migrate_047: vw_vendor_risk — ödeme gecikmesi bileşeni
-- ============================================================
-- Sorun: risk skoru yalnızca harcama kademesi + açık PO sayısından
-- hesaplanıyordu; vadesi geçmiş faturası olan bir tedarikçi, harcaması
-- düşükse "risk yok" görünüyordu. Ödeme kartı aynı tedarikçi için
-- "30+ gün gecikme" diyebiliyordu; iki kart çelişiyordu.
--
-- Çözüm: skora ödeme gecikmesi bileşeni eklendi (en çok 3 puan):
--   30+ gün gecikmiş fatura varsa  +3
--   yalnızca vadesi geçmiş fatura varsa  +1.5
-- Ayrıca kartın gerekçeyi gösterebilmesi için iki kolon eklendi:
--   overdue_invoice_count : vadesi geçmiş (her iki bayrak) fatura sayısı
--   payment_flag          : '30_days_overdue' | 'overdue' | ''
--
-- Tedarikçi kimliği değişmedi: tüm hesaplar vw_vendor_summary.vendor_name
-- (= purchase_orders.supplier_name) üzerinden yapılır; ödeme görünümü de
-- aynı anahtarla bağlanır. Böylece dört görünüm tek kimlik kullanır.
--
-- Dosya yeniden çalıştırılabilir: CREATE OR REPLACE VIEW.
-- 014'ün 5. bölümü de aynı tanımla güncellendi; iki dosya sırası ne olursa
-- olsun sonuç aynı görünüm olur.
-- ============================================================

-- Görünüm içindeki metin karşılaştırmaları kolonun collation'ı ile eşleşmeli;
-- aksi hâlde MariaDB "Illegal mix of collations" verir (014 de bu satırı kullanır).
SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

CREATE OR REPLACE VIEW vw_vendor_risk AS
SELECT
    TRIM(REGEXP_REPLACE(v.vendor_name, '[[:space:]]+', ' ')) AS vendor_name,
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
    SELECT vendor_name,
           SUM(payment_reminder_flag COLLATE utf8mb4_turkish_ci = '30_days_overdue') AS overdue_30,
           SUM(payment_reminder_flag COLLATE utf8mb4_turkish_ci = 'overdue')         AS overdue_any,
           COUNT(DISTINCT CASE
               WHEN payment_reminder_flag COLLATE utf8mb4_turkish_ci IN ('overdue', '30_days_overdue') THEN invoice_id
           END) AS overdue_invoice_count
    FROM vw_vendor_payment_history
    GROUP BY vendor_name
) pay ON pay.vendor_name COLLATE utf8mb4_turkish_ci = v.vendor_name COLLATE utf8mb4_turkish_ci;
