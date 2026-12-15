-- ============================================================
-- Proars CRM - Migration 074: vw_vendor_performance currency dimension
-- ============================================================
-- Ensures vendor performance metrics are never mixed across currencies.
-- Each vendor-currency pair becomes its own row.
-- ============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. GÜNCELLEME (view'i CREATE OR REPLACE)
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