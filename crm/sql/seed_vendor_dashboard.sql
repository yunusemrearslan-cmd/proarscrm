-- ============================================================
-- Proars CRM - Tedarikçi panosu demo verisi (seed)
-- ============================================================
-- Amaç: vw_vendor_summary / vw_vendor_performance / vw_outstanding_pos /
-- vw_vendor_risk görünümlerini gerçekçi PO ve PO kalemleriyle doğrulamak.
--
-- Çalıştırma:
--   php crm/sql/run_migration.php crm/sql/seed_vendor_dashboard.sql
--
-- Dosya yeniden çalıştırılabilir: her PO po_no ile, her kalem
-- (po_id, product_name) ile korunur; ikinci çalıştırma satır eklemez.
--
-- Kapsam (5 tedarikçi, 9 PO, 15 kalem):
--   Netkim Bilişim A.Ş.        TRY  received + 2 pending  -> risk Yüksek (7.0)
--   Ege Endüstriyel Tedarik    TRY  received + cancelled -> risk Orta (3.0)
--   Anadolu Ofis Malzemeleri   TRY  confirmed + pending  -> risk Düşük (2.0)
--   Datastore Teknoloji Ltd.   USD  received            -> risk Düşük (1.5)
--   Pasif Tedarikçi Ltd.       TRY  yalnız cancelled     -> boş durum örneği
--
-- Boş durum (empty state) kontrolü:
--   - Pasif Tedarikçi: harcama 0, açık PO 0, tamamlanma %0, ödeme geçmişi yok.
--   - Yeni tedarikçilerin faturası yok: vw_vendor_payment_history boş döner,
--     vw_vendor_risk.payment_flag = '' ve overdue_invoice_count = 0 olur.
--   - Olmayan tedarikçi filtresi 0 satır döndürür; sayfa "Kayıt bulunamadı" gösterir.
--
-- Temizlik:
--   DELETE FROM purchase_orders
--    WHERE notes LIKE 'Demo veri — tedarikçi panosu doğrulaması%';
--   (Kalemler ON DELETE CASCADE ile silinir.)
-- ============================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- 1. SATIN TALEPLERİ
-- ------------------------------------------------------------

-- Netkim Bilişim A.Ş. — teslim alınmış, TRY
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2001', 'Netkim Bilişim A.Ş.', 'Murat Kaya', '0216 555 10 20', 'siparis@netkim.example',
       'received', '2026-10-02', '2026-10-16', 'TRY',
       69900.00, 13980.00, 83880.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-10-02 09:30:00', '2026-10-17 11:00:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2001');

-- Netkim Bilişim A.Ş. — bekleyen, TRY (38 gün -> Yüksek öncelik)
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2003', 'Netkim Bilişim A.Ş.', 'Murat Kaya', '0216 555 10 20', 'siparis@netkim.example',
       'pending', '2026-11-02', '2026-12-08', 'TRY',
       26000.00, 5200.00, 31200.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-11-02 10:15:00', '2026-11-02 10:15:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2003');

-- Netkim Bilişim A.Ş. — bekleyen, TRY (46 gün -> Yüksek öncelik, 2. açık PO)
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2004', 'Netkim Bilişim A.Ş.', 'Murat Kaya', '0216 555 10 20', 'siparis@netkim.example',
       'pending', '2026-10-25', '2026-11-08', 'TRY',
       12600.00, 2520.00, 15120.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-10-25 14:40:00', '2026-10-25 14:40:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2004');

-- Datastore Teknoloji Ltd. — teslim alınmış, USD
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2002', 'Datastore Teknoloji Ltd.', 'Serkan Aksoy', '0216 777 40 50', 'orders@datastore.example',
       'received', '2026-09-20', '2026-10-04', 'USD',
       5334.00, 0.00, 5334.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-09-20 08:20:00', '2026-10-05 09:10:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2002');

-- Anadolu Ofis Malzemeleri — onaylanmış, TRY (açık)
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2010', 'Anadolu Ofis Malzemeleri', 'Elif Demir', '0212 444 30 40', 'satin.alma@anadoluofis.example',
       'confirmed', '2026-11-18', '2026-12-02', 'TRY',
       20000.00, 4000.00, 24000.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-11-18 13:05:00', '2026-11-18 13:05:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2010');

-- Anadolu Ofis Malzemeleri — bekleyen, TRY (15 gün -> Orta öncelik)
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2011', 'Anadolu Ofis Malzemeleri', 'Elif Demir', '0212 444 30 40', 'satin.alma@anadoluofis.example',
       'pending', '2026-11-25', '2026-12-09', 'TRY',
       7000.00, 1400.00, 8400.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-11-25 16:30:00', '2026-11-25 16:30:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2011');

-- Ege Endüstriyel Tedarik — teslim alınmış, TRY
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2020', 'Ege Endüstriyel Tedarik', 'Hakan Yılmaz', '0232 333 20 10', 'tedarik@egeendustri.example',
       'received', '2026-08-18', '2026-09-01', 'TRY',
       33000.00, 6600.00, 39600.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-08-18 09:00:00', '2026-09-02 10:40:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2020');

-- Ege Endüstriyel Tedarik — iptal, TRY
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2021', 'Ege Endüstriyel Tedarik', 'Hakan Yılmaz', '0232 333 20 10', 'tedarik@egeendustri.example',
       'cancelled', '2026-09-05', NULL, 'TRY',
       2500.00, 500.00, 3000.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-09-05 11:20:00', '2026-09-06 09:15:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2021');

-- Pasif Tedarikçi Ltd. — yalnız iptal edilmiş PO (boş durum örneği)
INSERT INTO purchase_orders
    (po_no, supplier_name, supplier_contact, supplier_phone, supplier_email,
     status, order_date, expected_delivery, currency,
     total_amount, total_vat, grand_total, notes, created_at, updated_at)
SELECT 'PO-2026-2090', 'Pasif Tedarikçi Ltd.', 'Ayşe Kaya', '0224 111 22 33', 'info@pasifted.example',
       'cancelled', '2026-10-01', NULL, 'TRY',
       1000.00, 200.00, 1200.00,
       'Demo veri — tedarikçi panosu doğrulaması (silinebilir)',
       '2026-10-01 10:00:00', '2026-10-02 10:00:00'
WHERE NOT EXISTS (SELECT 1 FROM purchase_orders WHERE po_no = 'PO-2026-2090');

-- ------------------------------------------------------------
-- 2. PO KALEMLERİ
-- ------------------------------------------------------------

-- PO-2026-2001 (received, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Cisco Catalyst 1000 24P Switch', 'NET-CAT1000', 2, 2, 18500.00, 'TRY',
       20.00, 37000.00, 7400.00, 44400.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2001'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Cisco Catalyst 1000 24P Switch');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Samsung 870 EVO 1TB SSD', 'SSD-870-1T', 10, 10, 2150.00, 'TRY',
       20.00, 21500.00, 4300.00, 25800.00, 2
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2001'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Samsung 870 EVO 1TB SSD');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Kingston 16GB DDR4 3200 MHz', 'RAM-K16-3200', 12, 12, 950.00, 'TRY',
       20.00, 11400.00, 2280.00, 13680.00, 3
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2001'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Kingston 16GB DDR4 3200 MHz');

-- PO-2026-2003 (pending, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'TP-Link Omada EAP670 AX5400', 'AP-EAP670', 8, 0, 3250.00, 'TRY',
       20.00, 26000.00, 5200.00, 31200.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2003'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'TP-Link Omada EAP670 AX5400');

-- PO-2026-2004 (pending, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Yedek Güç Kaynağı (UPS) 1500VA', 'UPS-1500', 3, 0, 4200.00, 'TRY',
       20.00, 12600.00, 2520.00, 15120.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2004'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Yedek Güç Kaynağı (UPS) 1500VA');

-- PO-2026-2002 (received, USD)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Dell PowerEdge R450 Sunucu', 'SRV-R450', 1, 1, 4200.00, 'USD',
       0.00, 4200.00, 0.00, 4200.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2002'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Dell PowerEdge R450 Sunucu');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Ubiquiti UniFi 6 Pro AP', 'AP-U6PRO', 6, 6, 189.00, 'USD',
       0.00, 1134.00, 0.00, 1134.00, 2
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2002'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Ubiquiti UniFi 6 Pro AP');

-- PO-2026-2010 (confirmed, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Xerox A4 Fotokopi Kağıdı 80g', 'OFS-A4-80', 40, 0, 320.00, 'TRY',
       20.00, 12800.00, 2560.00, 15360.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2010'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Xerox A4 Fotokopi Kağıdı 80g');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Canon PG-145 Kartuş', 'OFS-PG145', 15, 0, 480.00, 'TRY',
       20.00, 7200.00, 1440.00, 8640.00, 2
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2010'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Canon PG-145 Kartuş');

-- PO-2026-2011 (pending, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Arşiv Klasörü A4', 'OFS-KLS-A4', 100, 0, 45.00, 'TRY',
       20.00, 4500.00, 900.00, 5400.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2011'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Arşiv Klasörü A4');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Tükenmez Kalem (mavi)', 'OFS-KALEM-M', 200, 0, 12.50, 'TRY',
       20.00, 2500.00, 500.00, 3000.00, 2
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2011'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Tükenmez Kalem (mavi)');

-- PO-2026-2020 (received, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'SICK W12 Fotoelektrik Sensör', 'SN-SICK-W12', 25, 25, 780.00, 'TRY',
       20.00, 19500.00, 3900.00, 23400.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2020'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'SICK W12 Fotoelektrik Sensör');

INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Alüminyum Profil 40x40 (6 m)', 'PRF-4040', 30, 30, 450.00, 'TRY',
       20.00, 13500.00, 2700.00, 16200.00, 2
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2020'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Alüminyum Profil 40x40 (6 m)');

-- PO-2026-2021 (cancelled, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Endüstriyel Ethernet Kablosu CAT6 (100 m)', 'KBL-CAT6-100', 10, 0, 250.00, 'TRY',
       20.00, 2500.00, 500.00, 3000.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2021'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Endüstriyel Ethernet Kablosu CAT6 (100 m)');

-- PO-2026-2090 (cancelled, TRY)
INSERT INTO purchase_order_items
    (po_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
     vat_rate, line_subtotal, line_vat, line_total, sort_order)
SELECT po.id, 'Danışmanlık Hizmeti (demo)', 'HIZ-DEMO', 1, 0, 1000.00, 'TRY',
       20.00, 1000.00, 200.00, 1200.00, 1
FROM purchase_orders po
WHERE po.po_no = 'PO-2026-2090'
  AND NOT EXISTS (SELECT 1 FROM purchase_order_items x WHERE x.po_id = po.id AND x.product_name = 'Danışmanlık Hizmeti (demo)');
