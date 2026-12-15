<?php
/** 5 adımlı teslim alma akışı kontrolü: gerçek HTTP POST + DB doğrulaması. */
$base = 'http://127.0.0.1:8085';
$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$jar = tempnam(sys_get_temp_dir(), 'ck');
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%-5s %-46s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}
function req(string $url, ?array $post = null): array {
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $pos = strpos($raw, "\r\n\r\n");
    return [$code, $pos === false ? $raw : substr($raw, $pos + 4)];
}
function token(string $body): string { return preg_match('/name="csrf_token" value="([^"]+)"/', $body, $m) ? $m[1] : ''; }

req("$base/crm/index.php", ['username' => 'qa_temp', 'password' => 'QaTemp!2026']);

$product = $pdo->query("SELECT id, stock_code, name, stock_quantity FROM products WHERE stock_quantity IS NOT NULL ORDER BY id LIMIT 1")->fetch();
$stockBefore = (int)$product['stock_quantity'];
$poNo = 'QA-RCV-' . date('His');
$pdo->prepare("INSERT INTO purchase_orders (po_no, supplier_name, order_date, expected_delivery, status, currency, total_amount, total_vat, grand_total, created_at, updated_at) VALUES (?, 'QA Tedarikci', CURDATE(), CURDATE(), 'confirmed', 'TRY', 1400, 0, 1400, NOW(), NOW())")->execute([$poNo]);
$poId = (int)$pdo->lastInsertId();
$ins = $pdo->prepare("INSERT INTO purchase_order_items (po_id, product_id, stock_code, product_name, quantity, received_quantity, unit_price, line_total, currency, sort_order) VALUES (?, ?, ?, ?, ?, 0, ?, ?, 'TRY', ?)");
$ins->execute([$poId, $product['id'], $product['stock_code'], $product['name'], 10, 100, 1000, 1]);
$line1 = (int)$pdo->lastInsertId();
$ins->execute([$poId, $product['id'], $product['stock_code'], $product['name'], 4, 100, 400, 2]);
$line2 = (int)$pdo->lastInsertId();

// 1) Form açılıyor mu
[$c, $body] = req("$base/crm/modules/purchase/receive.php?id=$poId");
check('1) Teslim alma formu açılıyor', $c === 200 && strpos($body, 'line_qty[') !== false, "HTTP $c");

// 2) Kısmi teslim: 10 satırdan 6
[$c] = req("$base/crm/modules/purchase/receive.php", ['csrf_token' => token($body), 'action' => 'receive', 'po_id' => $poId, 'goods_receipt_no' => '', 'line_qty' => [$line1 => 6, $line2 => 0]]);
$po = $pdo->query("SELECT status, goods_receipt_no FROM purchase_orders WHERE id = $poId")->fetch();
$r1 = (int)$pdo->query("SELECT received_quantity FROM purchase_order_items WHERE id = $line1")->fetchColumn();
$stockMid = (int)$pdo->query("SELECT stock_quantity FROM products WHERE id = {$product['id']}")->fetchColumn();
check('2) Kısmi teslim kaydedildi', $c === 302 && $r1 === 6 && $po['status'] === 'confirmed', "HTTP $c · alinan=$r1 · durum={$po['status']} · irsaliye=" . ($po['goods_receipt_no'] ?: '-'));
check('   Kısmi teslimde stok değişmedi', $stockMid === $stockBefore, "stok $stockBefore → $stockMid");

// 3) Kalanı teslim al: 4 + 4
[$c, $body] = req("$base/crm/modules/purchase/receive.php?id=$poId");
[$c] = req("$base/crm/modules/purchase/receive.php", ['csrf_token' => token($body), 'action' => 'receive', 'po_id' => $poId, 'goods_receipt_no' => '', 'line_qty' => [$line1 => 4, $line2 => 4]]);
$po = $pdo->query("SELECT status, goods_receipt_no FROM purchase_orders WHERE id = $poId")->fetch();
check('3) Tam teslim: durum received', $c === 302 && $po['status'] === 'received', "HTTP $c · durum={$po['status']}");
check('   İrsaliye numarası yazıldı', (bool)preg_match('/^GRN-\d{8}-\d{3}$/', (string)$po['goods_receipt_no']), (string)$po['goods_receipt_no']);

// 4) Stok ve stok hareketi
$stockAfter = (int)$pdo->query("SELECT stock_quantity FROM products WHERE id = {$product['id']}")->fetchColumn();
$mv = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(quantity),0) q FROM stock_movements WHERE reference_type = 'purchase_order' AND reference_id = $poId")->fetch();
check('4) Stok sipariş miktarı kadar arttı', $stockAfter === $stockBefore + 14, "stok $stockBefore → $stockAfter (+14)");
check('   Stok hareketi yazıldı', (int)$mv['c'] === 2 && (int)$mv['q'] === 14, "{$mv['c']} hareket · toplam {$mv['q']} adet");

// 5) invoices.po_id bağlantısı (mükerrer fatura kontrolünün kullandığı JOIN)
$custId  = (int)$pdo->query("SELECT id FROM customers ORDER BY id LIMIT 1")->fetchColumn();
$orderId = (int)$pdo->query("SELECT id FROM orders ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO invoices (invoice_no, order_id, po_id, customer_id, issue_date, invoice_date, due_date, total_amount, status, created_at, updated_at) VALUES (?, ?, ?, ?, CURDATE(), CURDATE(), CURDATE(), 1400, 'draft', NOW(), NOW())")->execute(['QA-INV-' . date('His'), $orderId, $poId, $custId]);
$joined = $pdo->query("SELECT i.invoice_no, po.po_no FROM invoices i JOIN purchase_orders po ON i.po_id = po.id WHERE i.po_id = $poId")->fetch();
check('5) invoices.po_id JOIN çalışıyor', (bool)$joined, $joined ? $joined['invoice_no'] . ' → ' . $joined['po_no'] : 'eşleşme yok');

// Temizlik: test kayıtları ve stok geri alınır
$pdo->exec("DELETE FROM invoices WHERE po_id = $poId");
$pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'purchase_order' AND reference_id = $poId");
$pdo->exec("UPDATE products SET stock_quantity = $stockBefore WHERE id = {$product['id']}");
$pdo->exec("DELETE FROM purchase_order_items WHERE po_id = $poId");
$pdo->exec("DELETE FROM purchase_orders WHERE id = $poId");
@unlink($jar);
echo "\nSonuç: $pass geçti, $fail başarısız\n";
exit($fail === 0 ? 0 : 1);
