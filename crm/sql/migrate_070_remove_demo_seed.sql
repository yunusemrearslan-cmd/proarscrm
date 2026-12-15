-- migrate_070_remove: Remove demo seed data
-- Run after testing to clean up demo POs and invoices
-- Safe to re-run (DELETE IGNORE pattern)

-- Remove invoice records linked to demo POs
DELETE FROM invoices WHERE po_id IN (9999, 10000, 10001);

-- Remove line items first (foreign key constraint)
DELETE FROM purchase_order_items WHERE po_id IN (9999, 10000, 10001);

-- Remove demo POs
DELETE FROM purchase_orders WHERE id IN (9999, 10000, 10001);

-- Verify cleanup
SELECT COUNT(*) AS remaining_demo_pos FROM purchase_orders WHERE id >= 9999;
SELECT COUNT(*) AS remaining_demo_invoices FROM invoices WHERE po_id IN (9999, 10000, 10001);