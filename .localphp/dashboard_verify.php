<?php
/**
 * Salt-okunur doğrulama: panonun her bölümü, bağımsız SQL ile hesaplanan
 * beklenen değerlerle karşılaştırılır. Hiçbir şey yazmaz.
 *
 * Kullanım: php .localphp/dashboard_verify.php
 */
require __DIR__ . '/../crm/config/app.php';
require __DIR__ . '/../crm/modules/purchase/dashboard_data.php';

$pdo = getDBConnection();
$payload = purchaseDashboardPayload($pdo, '', '', '');

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    if (!$ok) { $fails++; }
    printf("  [%s] %s%s\n", $ok ? 'OK  ' : 'FAIL', $name, $detail !== '' ? ' — ' . $detail : '');
}

/** İki satır kümesini anahtar kolonlarına göre karşılaştırır. */
function sameRows(array $actual, array $expected, array $keyCols, array $numCols): array
{
    $norm = static function (array $rows) use ($keyCols, $numCols): array {
        $out = [];
        foreach ($rows as $r) {
            $k = implode('|', array_map(static fn($c) => (string)($r[$c] ?? ''), $keyCols));
            $vals = [];
            foreach ($numCols as $c) { $vals[$c] = round((float)($r[$c] ?? 0), 2); }
            $out[$k] = $vals;
        }
        ksort($out);
        return $out;
    };
    $a = $norm($actual);
    $e = $norm($expected);
    $diff = [];
    foreach ($e as $k => $v) {
        if (!isset($a[$k])) { $diff[] = "eksik: {$k}"; continue; }
        foreach ($v as $c => $val) {
            if (abs($a[$k][$c] - $val) > 0.01) { $diff[] = "{$k}.{$c}: pano={$a[$k][$c]} beklenen={$val}"; }
        }
    }
    foreach ($a as $k => $v) {
        if (!isset($e[$k])) { $diff[] = "fazla: {$k}"; }
    }
    return $diff;
}

echo "=== 1. Özet (status × para birimi) ===\n";
$exp = $pdo->query("SELECT status, currency, COUNT(*) total_orders, SUM(grand_total) total_spent
                      FROM purchase_orders WHERE deleted_at IS NULL
                     GROUP BY status, currency")->fetchAll();
$d = sameRows($payload['summary'], $exp, ['status', 'currency'], ['total_orders', 'total_spent']);
check('summary satırları ve tutarları', $d === [], implode('; ', array_slice($d, 0, 3)));
check('summary satır sayısı', count($payload['summary']) === count($exp), count($payload['summary']) . ' vs ' . count($exp));

echo "\n=== 2. KPI (para birimi bazında) ===\n";
$expKpi = [];
foreach ($pdo->query("SELECT currency, COUNT(*) c, SUM(grand_total) s FROM purchase_orders WHERE deleted_at IS NULL GROUP BY currency") as $r) {
    $expKpi[strtoupper($r['currency'])] = ['c' => (int)$r['c'], 's' => round((float)$r['s'], 2)];
}
$okKpi = true;
foreach ($payload['kpis'] as $k) {
    $code = strtoupper((string)$k['currency']);
    if (!isset($expKpi[$code])) { $okKpi = false; continue; }
    if ($expKpi[$code]['c'] !== (int)$k['order_count'] || abs($expKpi[$code]['s'] - (float)$k['total_spent']) > 0.01) { $okKpi = false; }
}
check('kpi PO sayısı ve harcaması', $okKpi, count($payload['kpis']) . ' PB');
check('kpi en fazla 3 para birimi', count($payload['kpis']) <= 3);

echo "\n=== 3. Konsolide harcama ===\n";
$cons = $payload['consolidated'];
$sumConv = 0.0; $okConv = true;
foreach ($cons['converted'] as $c) {
    if (abs($c['spent'] * $c['rate'] - $c['converted']) > 0.02) { $okConv = false; }
    $sumConv += $c['converted'];
}
check('dönüşüm aritmetiği (spent × rate)', $okConv);
check('toplam = dönüşenlerin toplamı', abs(round($sumConv, 2) - $cons['total']) <= 0.02, $cons['total'] . ' ' . $cons['base_currency']);
check('dönüşen + eksik kur = tüm PB', count($cons['converted']) + count($cons['missing']) === count($expKpi),
      count($cons['converted']) . '+' . count($cons['missing']) . ' / ' . count($expKpi));

echo "\n=== 4. Tedarikçiler ===\n";
$expSup = $pdo->query("SELECT supplier_name, currency, COUNT(*) order_count, SUM(grand_total) total_spent,
                              AVG(grand_total) avg_order_value, MAX(updated_at) last_order_date
                         FROM purchase_orders WHERE deleted_at IS NULL
                        GROUP BY supplier_name, currency ORDER BY total_spent DESC LIMIT 10")->fetchAll();
$d = sameRows($payload['supplierRows'], $expSup, ['supplier_name', 'currency'], ['order_count', 'total_spent', 'avg_order_value']);
check('supplierRows sıralama/sayı/tutar/ortalama', $d === [], implode('; ', array_slice($d, 0, 3)));
$okLast = true;
foreach ($payload['supplierRows'] as $i => $row) {
    if ((string)$row['last_order_date'] !== (string)$expSup[$i]['last_order_date']) { $okLast = false; }
}
check('supplierRows son hareket tarihi', $okLast);
check('supplierRows ≤ 10', count($payload['supplierRows']) <= 10, (string)count($payload['supplierRows']));

echo "\n=== 5. Ürünler ===\n";
$expProd = $pdo->query("SELECT poi.product_name, poi.stock_code, po.currency,
                               SUM(poi.quantity) total_quantity_ordered, SUM(poi.line_total) total_spent,
                               COUNT(DISTINCT po.id) order_count
                          FROM purchase_order_items poi JOIN purchase_orders po ON poi.po_id = po.id
                         WHERE po.deleted_at IS NULL
                         GROUP BY poi.product_name, poi.stock_code, po.currency
                         ORDER BY total_quantity_ordered DESC LIMIT 10")->fetchAll();
// product_name tek başına tekilleşmediği için anahtar üçlüsü kullanılıyor
$d = sameRows($payload['productRows'], $expProd, ['product_name', 'stock_code', 'currency'], ['total_quantity_ordered', 'total_spent', 'order_count']);
check('productRows miktar/tutar/PO sayısı', $d === [], implode('; ', array_slice($d, 0, 3)));
check('productRows ≤ 10', count($payload['productRows']) <= 10, (string)count($payload['productRows']));
$itemSum = (float)$pdo->query("SELECT SUM(poi.line_total) FROM purchase_order_items poi
                                 JOIN purchase_orders po ON poi.po_id = po.id WHERE po.deleted_at IS NULL")->fetchColumn();
$prodSum = array_sum(array_map(static fn($r) => (float)$r['total_spent'], $payload['productRows']));
check('ürün tutarı ≤ kalem toplamı (limit nedeniyle)', $prodSum <= $itemSum + 0.01,
      number_format($prodSum, 2, ',', '.') . ' / ' . number_format($itemSum, 2, ',', '.'));

echo "\n=== 6. Aylık trend ===\n";
$expMon = $pdo->query("SELECT YEAR(order_date) purchase_year, MONTH(order_date) purchase_month, currency,
                              COUNT(*) orders_count, SUM(grand_total) monthly_total
                         FROM purchase_orders WHERE deleted_at IS NULL
                        GROUP BY YEAR(order_date), MONTH(order_date), currency
                        ORDER BY purchase_year DESC, purchase_month DESC LIMIT 12")->fetchAll();
$d = sameRows($payload['monthlyRows'], $expMon, ['purchase_year', 'purchase_month', 'currency'], ['orders_count', 'monthly_total']);
check('monthlyRows dönem/PO/tutar', $d === [], implode('; ', array_slice($d, 0, 3)));

echo "\n=== 7. Açık PO'lar ===\n";
$expOpen = $pdo->query("SELECT po_no, supplier_name, status FROM purchase_orders
                         WHERE deleted_at IS NULL AND status IN ('pending','confirmed')
                         ORDER BY order_date LIMIT 10")->fetchAll();
check('openRows yalnızca pending/confirmed', array_reduce($payload['openRows'],
      static fn($c, $r) => $c && in_array($r['po_status'], ['pending', 'confirmed'], true), true));
check('openRows kayıt sayısı', count($payload['openRows']) === min(10, count($expOpen)),
      count($payload['openRows']) . ' / beklenen ' . min(10, count($expOpen)));
$okDays = true;
foreach ($payload['openRows'] as $r) {
    $expDays = (int)$pdo->query("SELECT TO_DAYS(CURDATE()) - TO_DAYS('" . $r['po_date'] . "')")->fetchColumn();
    if ((int)$r['days_since_order'] !== $expDays) { $okDays = false; }
}
check('openRows gün sayısı', $okDays);

echo "\n=== 8. Tedarikçi riski ===\n";
$okRisk = true;
foreach ($payload['riskRows'] as $r) {
    $exp = $pdo->query("SELECT COUNT(*) c, SUM(grand_total) s, SUM(status IN ('pending','confirmed')) o
                          FROM purchase_orders WHERE deleted_at IS NULL AND supplier_name = " . $pdo->quote($r['vendor_name']))->fetch();
    if ((int)$exp['o'] !== (int)$r['open_po_count'] || abs((float)$exp['s'] - (float)$r['total_spent']) > 0.01) { $okRisk = false; }
    $sp = (float)$exp['s'] > 100000 ? 7 : ((float)$exp['s'] > 50000 ? 5 : ((float)$exp['s'] > 10000 ? 3 : ((float)$exp['s'] > 0 ? 1.5 : 0)));
    $expectedScore = round(min(10, $sp + min((int)$exp['o'] * 1.0, 3) + ($r['payment_flag'] === '30_days_overdue' ? 3 : ($r['payment_flag'] === 'overdue' ? 1.5 : 0))), 1);
    if (abs($expectedScore - (float)$r['risk_score_10']) > 0.05) { $okRisk = false; }
}
check('riskRows açık PO / harcama / skor formülü', $okRisk, count($payload['riskRows']) . ' tedarikçi');
$sorted = $payload['riskRows'];
usort($sorted, static fn($a, $b) => $b['risk_score_10'] <=> $a['risk_score_10']);
check('riskRows skora göre azalan', $sorted === $payload['riskRows']);

echo "\n=== 9. Ödeme durumu ===\n";
$expPay = $pdo->query("
  SELECT flag, currency, COUNT(*) invoice_count, SUM(amount) total_amount FROM (
    SELECT DISTINCT inv.id invoice_id, inv.total_amount amount, inv.total_currency currency,
      CASE WHEN inv.status='paid' THEN 'paid'
           WHEN inv.status='overdue' THEN '30_days_overdue'
           WHEN inv.status IN ('draft','sent','partial') AND inv.due_date < CURDATE() - INTERVAL 30 DAY THEN '30_days_overdue'
           WHEN inv.status IN ('draft','sent','partial') AND inv.due_date < CURDATE() THEN 'overdue'
           ELSE 'pending' END flag
      FROM purchase_orders po
      JOIN purchase_order_items poi ON poi.po_id = po.id
      JOIN invoice_items ii ON ii.po_item_id = poi.id
      JOIN invoices inv ON inv.id = ii.invoice_id
     WHERE po.deleted_at IS NULL) x
  GROUP BY flag, currency")->fetchAll();
$d = sameRows($payload['paymentRows'],
    array_map(static fn($r) => ['payment_reminder_flag' => $r['flag']] + $r, $expPay),
    ['payment_reminder_flag', 'currency'], ['invoice_count', 'total_amount']);
check('paymentRows fatura sayısı/tutarı', $d === [], implode('; ', array_slice($d, 0, 3)));

echo "\n=== 10. Son hareketler ===\n";
$expRecent = $pdo->query("SELECT po_no, grand_total FROM purchase_orders WHERE deleted_at IS NULL
                           ORDER BY updated_at DESC, id DESC LIMIT 10")->fetchAll();
check('recentRows sırası', array_column($payload['recentRows'], 'po_no') === array_column($expRecent, 'po_no'));

echo "\n";
echo $fails === 0 ? "SONUÇ: GEÇTİ (tüm bölümler beklenen değerlerle uyuşuyor)\n" : "SONUÇ: BAŞARISIZ ({$fails} kontrol)\n";
exit($fails === 0 ? 0 : 1);
