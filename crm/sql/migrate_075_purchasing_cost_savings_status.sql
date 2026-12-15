-- migrate_075: Add status dimension to vw_purchasing_cost_savings
-- Change the view to include status in GROUP BY, removing the hardcoded WHERE status='received'
-- so the filtering can be done dynamically via the dashboard filters.
-- The view will still work correctly when no status filter is applied (shows all statuses),
-- and when a status filter is applied (shows only that status).

-- Drop the existing view if it exists
DROP VIEW IF EXISTS vw_purchasing_cost_savings;

-- Create the updated view with status in the GROUP BY
CREATE VIEW vw_purchasing_cost_savings AS
SELECT
    po.supplier_name AS supplier_name,
    po.currency AS currency,
    po.status AS status,
    COUNT(DISTINCT po.id) AS order_count,
    SUM(po.grand_total) AS total_spent,
    AVG(po.grand_total) AS avg_order_value,
    ROUND(SUM(po.grand_total) * 0.10, 2) AS potential_savings_10pct,
    ROUND(SUM(po.grand_total) * 0.15, 2) AS potential_savings_15pct,
    MAX(po.updated_at) AS last_order_date
FROM purchase_orders po
WHERE po.deleted_at IS NULL
-- Note: status filtering is handled by the dashboard layer, not the view WHERE clause
-- This allows the dashboard to show received-only by default, or filter by any status
GROUP BY po.supplier_name, po.currency, po.status;