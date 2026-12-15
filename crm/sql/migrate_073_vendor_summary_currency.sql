-- ============================================================
-- Proars CRM - Migration 073: vw_vendor_summary currency dimension
-- ============================================================
-- Ensures vendor spend is never mixed across currencies.
-- Each vendor-currency pair becomes its own row.
-- ============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 1. GÜNCELLEME (view'i CREATE OR REPLACE)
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