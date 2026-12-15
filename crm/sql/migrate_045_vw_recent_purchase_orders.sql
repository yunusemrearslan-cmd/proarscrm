-- migrate_045: recent‑PO view
CREATE OR REPLACE VIEW vw_recent_purchase_orders
SQL SECURITY INVOKER AS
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
