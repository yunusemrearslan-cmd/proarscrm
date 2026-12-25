-- ============================================================
-- Proars CRM - Migration 013: Satın Alma Analitiği & Maliyet Tasarrufu
-- ============================================================
-- mysql CLI ile çalıştırın:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_013_purchasing_analytics.sql
-- Dosya yeniden çalıştırılabilir (idempotent): görünümler CREATE OR REPLACE,
-- index'ler DROP IF EXISTS + CREATE, ayarlar INSERT IGNORE, trigger DROP IF EXISTS.
-- ============================================================

-- ------------------------------------------------------------
-- 1. SATIN ALIM ÖZETİ GÖRÜNÜMÜ (Purchasing Summary)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_purchasing_summary AS
SELECT
    po.status,
    COUNT(po.id) AS total_orders,
    SUM(po.grand_total) AS total_spent,
    po.currency,
    COUNT(DISTINCT po.customer_id) AS unique_customers,
    COUNT(DISTINCT po.supplier_name) AS unique_suppliers
FROM purchase_orders po
WHERE po.deleted_at IS NULL
GROUP BY po.status, po.currency;

-- ------------------------------------------------------------
-- 3. SATIN ALIM MALİYET TASARRUFU ANALİZİ (Cost Savings Analysis)
--    Yalnızca teslim alınmış PO'lar gerçekleşen harcamadır.
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_purchasing_cost_savings AS
SELECT
    po.supplier_name,
    po.currency,
    COUNT(po.id) AS order_count,
    SUM(po.grand_total) AS total_spent,
    AVG(po.grand_total) AS avg_order_value,
    ROUND(SUM(po.grand_total) * 0.10, 2) AS potential_savings_10pct,
    ROUND(SUM(po.grand_total) * 0.15, 2) AS potential_savings_15pct,
    MAX(po.updated_at) AS last_order_date
FROM purchase_orders po
WHERE po.status = 'received'
  AND po.deleted_at IS NULL
GROUP BY po.supplier_name, po.currency;

-- ------------------------------------------------------------
-- 5. ÜRÜNLERE GÖRE SATIN ALIM (Purchasing by Product)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_purchasing_by_product AS
SELECT
    poi.product_name,
    poi.stock_code,
    SUM(poi.quantity) AS total_quantity_ordered,
    SUM(poi.line_total) AS total_spent,
    COUNT(DISTINCT po.id) AS order_count,
    po.currency
FROM purchase_order_items poi
JOIN purchase_orders po ON poi.po_id = po.id
WHERE po.deleted_at IS NULL
GROUP BY poi.product_name, poi.stock_code, po.currency;

-- ------------------------------------------------------------
-- 6. AYLIK SATIN ALIM ANALİZİ (Monthly Purchasing Analysis)
-- ------------------------------------------------------------
CREATE OR REPLACE VIEW vw_monthly_purchasing_analysis AS
SELECT
    YEAR(po.order_date) AS purchase_year,
    MONTH(po.order_date) AS purchase_month,
    po.currency,
    COUNT(po.id) AS orders_count,
    SUM(po.grand_total) AS monthly_total
FROM purchase_orders po
WHERE po.status = 'received'
  AND po.deleted_at IS NULL
GROUP BY YEAR(po.order_date), MONTH(po.order_date), po.currency;

-- ------------------------------------------------------------
-- 7. INDEX'LER (yeniden çalıştırılabilir)
-- ------------------------------------------------------------
DROP INDEX IF EXISTS idx_po_status_currency ON purchase_orders;
CREATE INDEX IF NOT EXISTS idx_po_status_currency ON purchase_orders(status, currency);

DROP INDEX IF EXISTS idx_po_supplier_status ON purchase_orders;
CREATE INDEX IF NOT EXISTS idx_po_supplier_status ON purchase_orders(supplier_name, status);

DROP INDEX IF EXISTS idx_po_order_date ON purchase_orders;
CREATE INDEX IF NOT EXISTS idx_po_order_date ON purchase_orders(order_date);

-- ------------------------------------------------------------
-- 8. VARSAYILI ANALİTİK AYARLARI
--    settings kolonları: setting_key / setting_value / setting_group
-- ------------------------------------------------------------
INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES
('cost_savings_target_pct', '15', 'purchasing'),
('dashboard_refresh_interval', '300', 'purchasing');

-- ------------------------------------------------------------
-- 9. TETİKLEYİCİ: Stok ayarları değiştiğinde denetim kaydı
-- ------------------------------------------------------------
-- Gövde tek bir INSERT olduğu için BEGIN/END ve DELIMITER gerekmez;
-- böylece trigger PDO::exec() ile de (tek ifade olarak) oluşturulabilir.
DROP TRIGGER IF EXISTS tr_stock_settings_after_update;

CREATE TRIGGER tr_stock_settings_after_update
AFTER UPDATE ON stock_settings
FOR EACH ROW
INSERT INTO audit_log (table_name, record_id, action, new_values, created_at)
VALUES ('stock_settings', OLD.id, 'update',
        CONCAT('min_stock_alert:', NEW.min_stock_alert, ',notify_low_stock:', NEW.notify_low_stock), NOW());
