-- migrate_045: recent‑PO view
CREATE OR REPLACE SQL SECURITY INVOKER VIEW vw_recent_purchase_orders
AS
SELECT po.id               AS id,
       po.po_no,
       po.supplier_name,
       po.status,
       po.order_date,
       po.expected_delivery,
       po.currency,
       po.grand_total,
       po.updated_at
FROM purchase_orders po
WHERE po.deleted_at IS NULL;
