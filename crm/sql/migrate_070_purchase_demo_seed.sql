-- migrate_070: Idempotent demo seed for dashboard population
-- Run this against proars_crm DB. Uses INSERT IGNORE so it's safe to re-run.
-- Demo POs keyed on IDs 9999, 10000, 10001 with known invoice numbers for testing.
-- customer_id is NULL so the seed also works on a fresh database without customers.

-- Insert 3 demo POs with explicit IDs so line items can reference them
INSERT IGNORE INTO purchase_orders (id, po_no, customer_id, supplier_name, supplier_contact, supplier_phone, supplier_email, status, order_date, expected_delivery, delivery_address, notes, currency, total_amount, total_vat, grand_total, approval_threshold, approval_status, approved_by, approved_at, goods_receipt_no, created_at, updated_at, deleted_at)
VALUES
  (9999, 'PO-2026-001', NULL, 'Arena Bilgisayar', 'Ahmet Yılmaz', '555-0101', 'ahmet@arenabilgisayar.com', 'received', '2026-01-15', '2026-01-20', 'İstanbul, Merter', 'Laptop ve monitor seti', 'TRY', 149000.00, 29800.00, 178800.00, 5000.00, 'approved', 1, '2026-01-15 10:00:00', 'GR-2026-001', '2026-01-15 10:00:00', '2026-01-15 10:00:00', NULL),
  (10000, 'PO-2026-002', NULL, 'Index Grup', 'Mehmet Kara', '555-0202', 'mehmet@indexgrup.com', 'pending_approval', '2026-02-10', '2026-02-15', 'Ankara, Şehitler', 'Sunucu ve depolama çözümü', 'USD', 10800.00, 2160.00, 12960.00, 3000.00, 'pending_approval', NULL, NULL, NULL, '2026-02-10 14:30:00', NULL, NULL),
  (10001, 'PO-2026-003', NULL, 'Ertek Teknoloji', 'Ayşe Demir', '555-0303', 'ayse@ertekteknoloji.com', 'cancelled', '2026-03-01', '2026-03-05', 'İzmir, Bornova', 'Proje iptal edildi', 'TRY', 2090.00, 418.00, 2508.00, 1000.00, 'cancelled', NULL, NULL, NULL, '2026-03-01 09:15:00', NULL, NULL);

-- Insert line items for each PO
INSERT IGNORE INTO purchase_order_items (po_id, product_name, quantity, unit_price, currency, line_total, sort_order)
VALUES
  (9999, 'Laptop gaming', 2, 45000.00, 'TRY', 90000.00, 1),
  (9999, 'Monitor 24 inch', 1, 24000.00, 'TRY', 24000.00, 2),
  (9999, 'Mouse ergonomik', 3, 1500.00, 'TRY', 4500.00, 3),
  (10000, 'Sunucu rackmount', 1, 8500.00, 'USD', 8500.00, 1),
  (10000, 'HDD 4TB', 4, 450.00, 'USD', 1800.00, 2),
  (10000, 'SSD 1TB', 2, 600.00, 'USD', 1200.00, 3),
  (10001, 'Laptop slim', 1, 1800.00, 'TRY', 1800.00, 1),
  (10001, 'Docking station', 1, 290.00, 'TRY', 290.00, 2);

-- Insert demo invoices keyed on PO IDs (so invoice search in PO list works)
INSERT IGNORE INTO invoices (id, po_id, invoice_no, total_amount, total_vat, status, created_at, updated_at, due_date, paid_at, notes)
VALUES
  (9998, 9999, 'INV-2026-001', 178800.00, 29800.00, 'paid', '2026-01-20 10:00:00', '2026-01-25 14:30:00', '2026-02-15', '2026-01-22', 'Laptop ve monitor seti fatürası'),
  (9999, 10000, 'INV-2026-002', 12960.00, 2160.00, 'pending', '2026-02-15 14:30:00', '2026-02-15 14:30:00', '2026-03-15', NULL, 'Sunucu ve depolama çözümü fatürası - hâlâ bekliyor'),
  (10000, 10001, 'INV-2026-003', 2508.00, 418.00, 'cancelled', '2026-03-01 09:15:00', '2026-03-01 09:15:00', '2026-03-10', NULL, 'Proje iptal edildi fatürası iptal');