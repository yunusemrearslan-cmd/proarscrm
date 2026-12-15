<?php
/**
 * Panoyu gerçekçi veriyle doğrulamak için 5 PO + kalemler + 5 bağlı fatura ekler.
 * Kayıtlar notes alanında "Demo veri" ile işaretlenir; silme: seed_cleanup.php
 */
require __DIR__ . '/../crm/config/app.php';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$MARK = 'Demo veri — pano doğrulaması (silinebilir)';

function calc(int $qty, float $price, float $discPct, float $vatPct): array
{
    $gross = $qty * $price;
    $disc  = round($gross * $discPct / 100, 2);
    $net   = round($gross - $disc, 2);
    $vat   = round($net * $vatPct / 100, 2);
    return ['disc' => $disc, 'net' => $net, 'vat' => $vat, 'total' => round($net + $vat, 2)];
}

$defs = [
    [
        'po_no' => 'PO-2026-1201', 'supplier' => 'Netkim Bilişim A.Ş.', 'status' => 'confirmed',
        'currency' => 'TRY', 'order_date' => '2026-09-12', 'expected' => '2026-09-26',
        'items' => [
            ['name' => 'Cisco Catalyst 1000 24P Switch', 'stock' => 'NET-CAT1000', 'qty' => 2,  'price' => 18500.00, 'disc' => 0,  'vat' => 20],
            ['name' => 'Samsung 870 EVO 1TB SSD', 'stock' => 'SSD-870-1T', 'qty' => 10, 'price' => 2150.00,  'disc' => 0,  'vat' => 20],
            ['name' => 'Kingston 16GB DDR4 3200 MHz', 'stock' => 'RAM-K16-3200', 'qty' => 12, 'price' => 950.00, 'disc' => 0, 'vat' => 20],
        ],
    ],
    [
        'po_no' => 'PO-2026-1215', 'supplier' => 'Anadolu Ofis Malzemeleri', 'status' => 'pending',
        'currency' => 'TRY', 'order_date' => '2026-10-05', 'expected' => '2026-10-19',
        'items' => [
            ['name' => 'Xerox A4 Fotokopi Kağıdı 80g', 'stock' => 'OFS-A4-80', 'qty' => 40, 'price' => 320.00, 'disc' => 0, 'vat' => 20],
            ['name' => 'Canon PG-145 Kartuş', 'stock' => 'OFS-PG145', 'qty' => 15, 'price' => 480.00, 'disc' => 0, 'vat' => 20],
        ],
    ],
    [
        'po_no' => 'PO-2026-1233', 'supplier' => 'Datastore Teknoloji Ltd.', 'status' => 'pending',
        'currency' => 'USD', 'order_date' => '2026-11-20', 'expected' => '2026-12-04',
        'items' => [
            ['name' => 'Dell PowerEdge R450 Sunucu', 'stock' => 'SRV-R450', 'qty' => 1, 'price' => 4200.00, 'disc' => 0, 'vat' => 0],
            ['name' => 'Ubiquiti UniFi 6 Pro AP', 'stock' => 'AP-U6PRO', 'qty' => 6, 'price' => 189.00, 'disc' => 0, 'vat' => 0],
        ],
    ],
    [
        'po_no' => 'PO-2026-1188', 'supplier' => 'Ege Endüstriyel Tedarik', 'status' => 'confirmed',
        'currency' => 'TRY', 'order_date' => '2026-08-18', 'expected' => '2026-09-01',
        'items' => [
            ['name' => 'SICK W12 Fotoelektrik Sensör', 'stock' => 'SN-SICK-W12', 'qty' => 25, 'price' => 780.00, 'disc' => 0, 'vat' => 20],
            ['name' => 'Alüminyum Profil 40x40 (6 m)', 'stock' => 'PRF-4040', 'qty' => 30, 'price' => 450.00, 'disc' => 0, 'vat' => 20],
        ],
    ],
    [
        'po_no' => 'PO-2026-1240', 'supplier' => 'Netkim Bilişim A.Ş.', 'status' => 'confirmed',
        'currency' => 'TRY', 'order_date' => '2026-11-28', 'expected' => '2026-12-12',
        'items' => [
            ['name' => 'TP-Link Omada EAP670 AX5400', 'stock' => 'AP-EAP670', 'qty' => 8, 'price' => 3250.00, 'disc' => 0, 'vat' => 20],
        ],
    ],
];

// Fatura tanımları: po_no → fatura (tutarı PO genel toplamıyla eşleşir)
$invDefs = [
    'PO-2026-1201' => ['no' => 'NTK-2026-0417', 'status' => 'paid',    'issue' => '2026-09-15', 'due' => '2026-10-15', 'paid' => '2026-10-10'],
    'PO-2026-1215' => ['no' => 'AND-2026-2231', 'status' => 'draft',   'issue' => '2026-10-07', 'due' => '2026-10-22', 'paid' => null],
    'PO-2026-1233' => ['no' => 'DST-2026-0088', 'status' => 'sent',    'issue' => '2026-11-21', 'due' => '2026-12-16', 'paid' => null],
    'PO-2026-1188' => ['no' => 'EGE-2026-0912', 'status' => 'overdue', 'issue' => '2026-08-20', 'due' => '2026-09-20', 'paid' => null],
    'PO-2026-1240' => ['no' => 'NTK-2026-0502', 'status' => 'partial', 'issue' => '2026-11-29', 'due' => '2026-11-21', 'paid' => null],
];

$ids = ['pos' => [], 'items' => [], 'invoices' => [], 'invoice_items' => []];

$pdo->beginTransaction();
try {
    $poStmt = $pdo->prepare(
        'INSERT INTO purchase_orders
            (po_no, customer_id, supplier_name, status, order_date, expected_delivery,
             currency, total_amount, total_vat, grand_total, approval_threshold, notes, created_at, updated_at)
         VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, 100000, ?, NOW(), NOW())'
    );
    $itemStmt = $pdo->prepare(
        'INSERT INTO purchase_order_items
            (po_id, product_id, product_name, stock_code, quantity, received_quantity, unit_price, currency,
             discount_rate, discount_amount, vat_rate, line_subtotal, line_vat, line_total, sort_order)
         VALUES (?, NULL, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $invStmt = $pdo->prepare(
        'INSERT INTO invoices
            (invoice_no, order_id, po_id, customer_id, status, match_status, total_amount, total_vat,
             grand_total, total_currency, issue_date, invoice_date, due_date, paid_at, notes, created_at, updated_at)
         VALUES (?, 1, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $invItemStmt = $pdo->prepare(
        'INSERT INTO invoice_items
            (invoice_id, po_item_id, product_name, stock_code, ordered_quantity, ordered_unit_price,
             ordered_currency, ordered_line_total, invoiced_quantity, invoiced_unit_price,
             invoiced_currency, invoiced_line_total, quantity_variance, amount_variance, match_status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW(), NOW())'
    );

    foreach ($defs as $def) {
        $net = 0.0; $vat = 0.0; $total = 0.0; $lines = [];
        foreach ($def['items'] as $it) {
            $c = calc($it['qty'], $it['price'], $it['disc'], $it['vat']);
            $net += $c['net']; $vat += $c['vat']; $total += $c['total'];
            $lines[] = [$it, $c];
        }
        $poStmt->execute([
            $def['po_no'], $def['supplier'], $def['status'], $def['order_date'], $def['expected'],
            $def['currency'], round($net, 2), round($vat, 2), round($total, 2), $MARK,
        ]);
        $poId = (int)$pdo->lastInsertId();
        $ids['pos'][] = $poId;

        $order = 0; $firstItemId = 0;
        foreach ($lines as [$it, $c]) {
            $itemStmt->execute([
                $poId, $it['name'], $it['stock'], $it['qty'], $it['price'], $def['currency'],
                $it['disc'], $c['disc'], $it['vat'], $c['net'], $c['vat'], $c['total'], ++$order,
            ]);
            $itemId = (int)$pdo->lastInsertId();
            $ids['items'][] = $itemId;
            if ($firstItemId === 0) { $firstItemId = $itemId; }
        }

        $iv = $invDefs[$def['po_no']];
        $invStmt->execute([
            $iv['no'], $poId, $iv['status'], 'matched', round($net, 2), round($vat, 2), round($total, 2),
            $def['currency'], $iv['issue'], $iv['issue'], $iv['due'], $iv['paid'], $MARK,
        ]);
        $invoiceId = (int)$pdo->lastInsertId();
        $ids['invoices'][] = $invoiceId;

        $pi = $pdo->prepare('SELECT * FROM purchase_order_items WHERE id = ?');
        $pi->execute([$firstItemId]);
        $item = $pi->fetch(PDO::FETCH_ASSOC);
        $invItemStmt->execute([
            $invoiceId, $firstItemId, $item['product_name'], $item['stock_code'],
            (int)$item['quantity'], $item['unit_price'], $item['currency'], $item['line_total'],
            (int)$item['quantity'], $item['unit_price'], $item['currency'], $item['line_total'], 'matched',
        ]);
        $ids['invoice_items'][] = (int)$pdo->lastInsertId();

        printf("%-14s %-28s %-9s %s → PO #%d, genel toplam %s\n",
            $def['po_no'], $def['supplier'], $def['status'], $def['currency'], $poId, number_format($total, 2, ',', '.'));
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    fwrite(STDERR, "HATA: " . $e->getMessage() . "\n");
    exit(1);
}

file_put_contents(__DIR__ . '/seed_ids.json', json_encode($ids, JSON_PRETTY_PRINT));
printf("\nEklenen: %d PO, %d kalem, %d fatura, %d fatura kalemi\n",
    count($ids['pos']), count($ids['items']), count($ids['invoices']), count($ids['invoice_items']));
