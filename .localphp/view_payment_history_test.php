<?php
/**
 * vw_vendor_payment_history doğrulaması.
 *
 * Tek bir transaction içinde geçici PO / PO kalemi / fatura / fatura kalemi
 * satırları eklenir, görünüm sorgulanır, sonra ROLLBACK edilir. Test verisi
 * 'ZZTEST Rollback Vendor' adıyla işaretlidir; commit edilmez.
 *
 * Kapsam:
 *   - iki ayrı PO'nun faturaları birbirine karışıyor mu (join doğru mu),
 *   - aynı PO + aynı fatura birden çok kalemden bağlıysa satır tekilleşiyor mu,
 *   - aynı kaleme iki fatura bağlıysa iki satır dönüyor mu,
 *   - payment_reminder_flag'in beş dalı doğru mu,
 *   - days_to_invoice / days_to_payment aritmetiği,
 *   - deleted_at dolu PO görünümden düşüyor mu.
 */
require __DIR__ . '/../crm/config/app.php';

$pdo = getDBConnection();
$vendor = 'ZZTEST Rollback Vendor';

$counts = static function () use ($pdo): array {
    $out = [];
    foreach (['purchase_orders', 'purchase_order_items', 'invoices', 'invoice_items'] as $t) {
        $out[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
    }
    return $out;
};
$before = $counts();

// Faturaların zorunlu FK'ları için mevcut kayıtlar
$orderId    = (int)$pdo->query("SELECT id FROM orders ORDER BY id LIMIT 1")->fetchColumn();
$customerId = (int)$pdo->query("SELECT id FROM customers ORDER BY id LIMIT 1")->fetchColumn();
if ($orderId <= 0 || $customerId <= 0) {
    fwrite(STDERR, "orders/customers boş: fatura FK'ları doldurulamaz.\n");
    exit(2);
}

$fails = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$fails): void {
    if (!$ok) { $fails++; }
    printf("  [%s] %s%s\n", $ok ? 'OK  ' : 'FAIL', $name, $detail !== '' ? ' — ' . $detail : '');
};

$insPo = $pdo->prepare(
    "INSERT INTO purchase_orders (po_no, supplier_name, status, order_date, currency,
        total_amount, total_vat, grand_total, created_at, updated_at, deleted_at)
     VALUES (?, ?, ?, CURDATE() - INTERVAL ? DAY, 'TRY', ?, 0, ?, NOW(), NOW(), ?)"
);
$insItem = $pdo->prepare(
    "INSERT INTO purchase_order_items (po_id, product_name, stock_code, quantity, received_quantity,
        unit_price, currency, discount_rate, discount_amount, vat_rate,
        line_subtotal, line_vat, line_total, sort_order)
     VALUES (?, ?, ?, ?, 0, ?, 'TRY', 0, 0, 0, ?, 0, ?, ?)"
);
$insInv = $pdo->prepare(
    "INSERT INTO invoices (invoice_no, order_id, po_id, customer_id, status,
        payment_status, total_amount, total_vat, total_amount_second, grand_total,
        total_currency, currency_doc, exchange_rate_doc, exchange_rate,
        issue_date, invoice_date, due_date, paid_at)
     VALUES (?, ?, ?, ?, ?, 'pending', ?, 0, ?, ?, 'TRY', 'TRY', 1, 1,
        CURDATE() - INTERVAL ? DAY, CURDATE() - INTERVAL ? DAY,
        CURDATE() + INTERVAL ? DAY, ?)"
);
$insInvItem = $pdo->prepare(
    "INSERT INTO invoice_items (invoice_id, po_item_id, product_name, ordered_quantity,
        ordered_unit_price, ordered_currency, ordered_line_total, invoiced_quantity,
        invoiced_unit_price, invoiced_currency, invoiced_line_total,
        quantity_variance, amount_variance, match_status, created_at, updated_at)
     VALUES (?, ?, ?, 1, 100, 'TRY', 100, 1, 100, 'TRY', 100, 0, 0, 'matched', NOW(), NOW())"
);

$results = [];
try {
    $pdo->beginTransaction();

    // --- PO A: 40 gün önce, teslim alınmış ---------------------------------
    $insPo->execute(['ZZTEST-PO-A', $vendor, 'received', 40, 1000, 1000, null]);
    $poA = (int)$pdo->lastInsertId();

    $insItem->execute([$poA, 'ZZTEST Kalem A1', 'ZZTEST-A1', 1, 600, 600, 600, 1]);
    $itemA1 = (int)$pdo->lastInsertId();
    $insItem->execute([$poA, 'ZZTEST Kalem A2', 'ZZTEST-A2', 1, 400, 400, 400, 2]);
    $itemA2 = (int)$pdo->lastInsertId();

    // X: ödenmiş → 'paid'
    $insInv->execute(['ZZTEST-INV-X', $orderId, $poA, $customerId, 'paid',
        600, 600, 600, 30, 30, 15, date('Y-m-d', strtotime('-20 days'))]);
    $invX = (int)$pdo->lastInsertId();

    // Y: sent, vadesi 45 gün geçmiş → '30_days_overdue'
    $insInv->execute(['ZZTEST-INV-Y', $orderId, $poA, $customerId, 'sent',
        400, 400, 400, 35, 35, -45, null]);
    $invY = (int)$pdo->lastInsertId();

    // X iki kaleme de bağlı (aynı PO+fatura → tek satır beklenir)
    $insInvItem->execute([$invX, $itemA1, 'ZZTEST Kalem A1']);
    $insInvItem->execute([$invX, $itemA2, 'ZZTEST Kalem A2']);
    // A2 kalemine ikinci fatura (aynı kalem, farklı fatura → ikinci satır)
    $insInvItem->execute([$invY, $itemA2, 'ZZTEST Kalem A2']);

    // --- PO B: 10 gün önce, onaylı ----------------------------------------
    $insPo->execute(['ZZTEST-PO-B', $vendor, 'confirmed', 10, 500, 500, null]);
    $poB = (int)$pdo->lastInsertId();
    $insItem->execute([$poB, 'ZZTEST Kalem B1', 'ZZTEST-B1', 1, 500, 500, 500, 1]);
    $itemB1 = (int)$pdo->lastInsertId();

    // Z: draft, vadesi 5 gün geçmiş → 'overdue'
    $insInv->execute(['ZZTEST-INV-Z', $orderId, $poB, $customerId, 'draft',
        200, 200, 200, 8, 8, -5, null]);
    $invZ = (int)$pdo->lastInsertId();
    // W: sent, vadesi 10 gün ileride → 'pending'
    $insInv->execute(['ZZTEST-INV-W', $orderId, $poB, $customerId, 'sent',
        200, 200, 200, 2, 2, 10, null]);
    $invW = (int)$pdo->lastInsertId();
    // V: status 'overdue', vadesi GELECEKTE → durum dalı yine '30_days_overdue'
    $insInv->execute(['ZZTEST-INV-V', $orderId, $poB, $customerId, 'overdue',
        100, 100, 100, 6, 6, 30, null]);
    $invV = (int)$pdo->lastInsertId();

    $insInvItem->execute([$invZ, $itemB1, 'ZZTEST Kalem B1']);
    $insInvItem->execute([$invW, $itemB1, 'ZZTEST Kalem B1']);
    $insInvItem->execute([$invV, $itemB1, 'ZZTEST Kalem B1']);

    // --- PO C: silinmiş, faturası var (görünümde olmamalı) ----------------
    $insPo->execute(['ZZTEST-PO-C', $vendor, 'received', 5, 300, 300, date('Y-m-d H:i:s')]);
    $poC = (int)$pdo->lastInsertId();
    $insItem->execute([$poC, 'ZZTEST Kalem C1', 'ZZTEST-C1', 1, 300, 300, 300, 1]);
    $itemC1 = (int)$pdo->lastInsertId();
    $insInv->execute(['ZZTEST-INV-C', $orderId, $poC, $customerId, 'paid',
        300, 300, 300, 5, 5, 5, date('Y-m-d', strtotime('-1 days'))]);
    $invC = (int)$pdo->lastInsertId();
    $insInvItem->execute([$invC, $itemC1, 'ZZTEST Kalem C1']);

    // --- Görünüm sorgusu ---------------------------------------------------
    $stmt = $pdo->prepare(
        "SELECT po_id, po_number, po_status, po_date, vendor_name, invoice_id, invoice_number,
                invoice_amount, currency, payment_status, payment_date,
                days_to_invoice, days_to_payment, payment_reminder_flag
           FROM vw_vendor_payment_history
          WHERE vendor_name = ?
          ORDER BY po_number, invoice_number"
    );
    $stmt->execute([$vendor]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "=== GÖRÜNÜMÜN DÖNDÜRDÜĞÜ SATIRLAR (" . count($results) . ") ===\n";
    printf("%-12s %-14s %-8s %-12s %-7s %-7s %-17s %s\n",
        'PO', 'FATURA', 'DURUM', 'TUTAR', 'gün→f', 'gün→ö', 'hatırlatma', 'ödeme tarihi');
    foreach ($results as $r) {
        printf("%-12s %-14s %-8s %-12s %-7s %-7s %-17s %s\n",
            $r['po_number'], $r['invoice_number'], (string)$r['payment_status'],
            number_format((float)$r['invoice_amount'], 2, ',', '.') . ' ' . $r['currency'],
            (string)$r['days_to_invoice'], (string)$r['days_to_payment'],
            $r['payment_reminder_flag'], (string)($r['payment_date'] ?? '-'));
    }

    // --- İddialar ----------------------------------------------------------
    $byPoInv = [];
    foreach ($results as $r) { $byPoInv[$r['po_number'] . '/' . $r['invoice_number']] = $r; }

    echo "\n=== JOIN ===\n";
    $check('satır sayısı 5 (A×2 + B×3, C hariç)', count($results) === 5, (string)count($results));
    $poAKeys = array_values(array_filter(array_keys($byPoInv), static fn($k) => str_starts_with((string)$k, 'ZZTEST-PO-A/')));
    sort($poAKeys);
    $check('PO-A faturaları yalnızca X ve Y',
        $poAKeys === ['ZZTEST-PO-A/ZZTEST-INV-X', 'ZZTEST-PO-A/ZZTEST-INV-Y'], implode(', ', $poAKeys));
    $poBKeys = array_values(array_filter(array_keys($byPoInv), static fn($k) => str_starts_with((string)$k, 'ZZTEST-PO-B/')));
    sort($poBKeys);
    $check('PO-B faturaları yalnızca V, W, Z',
        $poBKeys === ['ZZTEST-PO-B/ZZTEST-INV-V', 'ZZTEST-PO-B/ZZTEST-INV-W', 'ZZTEST-PO-B/ZZTEST-INV-Z'], implode(', ', $poBKeys));
    $check('silinmiş PO (C) görünümde yok', !isset($byPoInv['ZZTEST-PO-C/ZZTEST-INV-C']));
    $check('aynı PO+faturaya 2 kalem → tek satır (X bir kez)',
        count(array_filter($results, static fn($r) => $r['invoice_number'] === 'ZZTEST-INV-X')) === 1);
    $check('aynı kaleme 2 fatura → iki satır (A2 → X ve Y)',
        isset($byPoInv['ZZTEST-PO-A/ZZTEST-INV-X'], $byPoInv['ZZTEST-PO-A/ZZTEST-INV-Y']));
    $check('po_id ↔ po_number tutarlı', (static function (array $rows): bool {
        $map = [];
        foreach ($rows as $r) { $map[$r['po_id']] = $r['po_number']; }
        return count($map) === 2; // A ve B
    })($results));

    echo "\n=== payment_reminder_flag ===\n";
    $expectedFlags = [
        'ZZTEST-PO-A/ZZTEST-INV-X' => 'paid',
        'ZZTEST-PO-A/ZZTEST-INV-Y' => '30_days_overdue',
        'ZZTEST-PO-B/ZZTEST-INV-Z' => 'overdue',
        'ZZTEST-PO-B/ZZTEST-INV-W' => 'pending',
        'ZZTEST-PO-B/ZZTEST-INV-V' => '30_days_overdue',
    ];
    foreach ($expectedFlags as $key => $expected) {
        $actual = $byPoInv[$key]['payment_reminder_flag'] ?? '(satır yok)';
        $check("{$key} → {$expected}", $actual === $expected, 'dönen: ' . $actual);
    }

    echo "\n=== Gün aritmetiği ===\n";
    $expectedDays = [
        'ZZTEST-PO-A/ZZTEST-INV-X' => [10, 10],   // sipariş→fatura 10, fatura→ödeme 10
        'ZZTEST-PO-A/ZZTEST-INV-Y' => [5, 35],
        'ZZTEST-PO-B/ZZTEST-INV-Z' => [2, 8],
        'ZZTEST-PO-B/ZZTEST-INV-W' => [8, 2],
        'ZZTEST-PO-B/ZZTEST-INV-V' => [4, 6],
    ];
    foreach ($expectedDays as $key => [$toInv, $toPay]) {
        $row = $byPoInv[$key] ?? null;
        $check("{$key} days_to_invoice={$toInv}, days_to_payment={$toPay}",
            $row !== null && (int)$row['days_to_invoice'] === $toInv && (int)$row['days_to_payment'] === $toPay,
            $row ? 'dönen: ' . $row['days_to_invoice'] . '/' . $row['days_to_payment'] : 'satır yok');
    }

    echo "\n=== Tutar / para birimi ===\n";
    $amounts = array_map(static fn($r) => number_format((float)$r['invoice_amount'], 2, '.', ''), $results);
    sort($amounts);
    $check('fatura tutarları 100/200/200/400/600', $amounts === ['100.00', '200.00', '200.00', '400.00', '600.00'], implode(',', $amounts));
    $check('para birimi TRY', array_reduce($results, static fn($c, $r) => $c && $r['currency'] === 'TRY', true));

} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$after = $counts();
echo "\n=== ROLLBACK ===\n";
foreach ($before as $t => $n) {
    $check("{$t} sayısı değişmedi ({$n})", $after[$t] === $n, (string)$after[$t]);
}
$left = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE supplier_name = " . $pdo->quote($vendor))->fetchColumn();
$check('test tedarikçisinden satır kalmadı', $left === 0, (string)$left);

echo "\n" . ($fails === 0 ? "SONUÇ: GEÇTİ\n" : "SONUÇ: BAŞARISIZ ({$fails} kontrol)\n");
exit($fails === 0 ? 0 : 1);
