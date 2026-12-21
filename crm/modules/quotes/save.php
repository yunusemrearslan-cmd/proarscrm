<?php
/**
 * Proars CRM - Teklif Kaydetme Handler
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_revisions.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$pdo = getDBConnection();
$id = intval($_POST['id'] ?? 0);

if ($id > 0) {
    $activeQuote = $pdo->prepare('SELECT id FROM quotes WHERE id = ? AND deleted_at IS NULL');
    $activeQuote->execute([$id]);
    if (!$activeQuote->fetchColumn()) {
        setFlashMessage('Teklif bulunamadı veya silinmiş.', 'danger');
        redirect(BASE_URL . 'modules/quotes/index.php');
    }
}

$quote_no = trim($_POST['quote_no'] ?? '');
if ($quote_no === '') {
    $quote_no = generateQuoteNumber();
}
$customer_id = intval($_POST['customer_id'] ?? 0);
$quote_date = $_POST['quote_date'] ?? date('Y-m-d');
$validity_date = $_POST['validity_date'] ?? null;
$status = $_POST['status'] ?? 'pending';

// Çift döviz: ana para birimi + ikinci para birimi + kur anlık görüntüsü
$currency = strtoupper(trim($_POST['currency'] ?? 'TRY'));
if (!array_key_exists($currency, CURRENCIES)) {
    $currency = 'TRY';
}
$second_currency = strtoupper(trim($_POST['second_currency'] ?? ''));
if ($second_currency === '' || $second_currency === $currency) {
    $second_currency = null;
}
$exchange_rate = floatval($_POST['exchange_rate'] ?? 0);
$rate_source = in_array($_POST['rate_source'] ?? '', ['manual', 'tcmb'], true) ? $_POST['rate_source'] : 'manual';
$rate_date = !empty($_POST['rate_date']) ? $_POST['rate_date'] : null;
if (!$second_currency) {
    // Tek para birimli teklifte kur yoktur; tarayıcıdan gelen kaynak/tarih saklanmaz.
    $exchange_rate = 1;
    $rate_source = 'manual';
    $rate_date = null;
} elseif ($exchange_rate <= 0 && !$second_currency) {
    // İstemci geçerli kur göndermediyse sunucu TCMB'den çeker. Kaynak ve tarih
    // istemciden alınmaz; çekim başarısız olsa da sunucu değerleri yazılır.
    $fetchedRate = getExchangeRate($currency, $second_currency);
    $exchange_rate = ($fetchedRate !== null && $fetchedRate > 0) ? $fetchedRate : 1;
    $rate_source = 'tcmb';
    $rate_date = date('Y-m-d');
}
$show_dual = $second_currency ? 1 : 0;

// Server-side guard: reject invalid exchange rates when JavaScript is bypassed
if ($second_currency && ($exchange_rate <= 0 || !is_finite($exchange_rate))) {
    $exchange_rate = 1;
    $rate_source = 'manual';
    $rate_date = null;
}

$notes = trim($_POST['notes'] ?? '');
$content = trim($_POST['content'] ?? '');
$items = $_POST['items'] ?? [];
$footnotes = $_POST['footnotes'] ?? [];
$contact_ids = $_POST['contact_ids'] ?? [];
$document_ids = $_POST['document_ids'] ?? [];
$frontpage_id = !empty($_POST['frontpage_id']) ? intval($_POST['frontpage_id']) : null;

if (empty($customer_id)) {
    setFlashMessage('Müşteri seçimi zorunludur.', 'danger');
    redirect(BASE_URL . 'modules/quotes/form.php' . ($id ? '?id=' . $id : ''));
}

if (empty($items)) {
    setFlashMessage('En az bir ürün kalemi eklemelisiniz.', 'danger');
    redirect(BASE_URL . 'modules/quotes/form.php' . ($id ? '?id=' . $id : ''));
}

// Maliyet anlık görüntüsü: mevcut satırlarda eski snapshot korunur; yeni
// satırlarda ürünün bugünkü maliyeti kaydedilir. Maliyet ana para birimindedir.
$existingCostSnapshots = [];
if ($id > 0) {
    $stmt = $pdo->prepare("SELECT product_id, cost_price FROM quote_items
                           WHERE quote_id = ? AND product_id IS NOT NULL AND cost_price IS NOT NULL");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $row) {
        $existingCostSnapshots[(int)$row['product_id']] = (float)$row['cost_price'];
    }
}

$costSnapshots = [];
$belowCostLines = [];
$stmtProductCost = $pdo->prepare("SELECT cost_price FROM products WHERE id = ?");
foreach ($items as $item) {
    $productId = !empty($item['product_id']) ? intval($item['product_id']) : null;
    if (!$productId || array_key_exists($productId, $costSnapshots)) {
        continue;
    }

    $costPrice = $existingCostSnapshots[$productId] ?? null;
    if ($costPrice === null) {
        $stmtProductCost->execute([$productId]);
        $currentCost = $stmtProductCost->fetchColumn();
        if ($currentCost !== false && $currentCost !== null) {
            $costPrice = (float)$currentCost;
        }
    }
    $costSnapshots[$productId] = $costPrice;

    if ($costPrice === null || $costPrice <= 0) {
        continue;
    }

    $unitPrice = floatval($item['unit_price'] ?? 0);
    $discountRate = floatval($item['discount_rate'] ?? 0);
    $lineCurrency = strtoupper(trim($item['currency'] ?? $currency));
    if (!array_key_exists($lineCurrency, CURRENCIES) ||
        ($lineCurrency !== $currency && (!$second_currency || $lineCurrency !== $second_currency))) {
        $lineCurrency = $currency;
    }
    $lineRate = quoteLineFactor($lineCurrency, $currency, $second_currency, $exchange_rate);
    $discountedUnitBase = $unitPrice * $lineRate * (1 - $discountRate / 100);

    if ($discountedUnitBase + 0.0001 < $costPrice) {
        $belowCostLines[] = trim((string)($item['product_name'] ?? '')) . ' ('
            . number_format($discountedUnitBase, 2, ',', '.') . ' < '
            . number_format($costPrice, 2, ',', '.') . ')';
    }
}

if (!empty($belowCostLines)) {
    setFlashMessage('Maliyet altı fiyat: ' . implode('; ', $belowCostLines) . '. Lütfen fiyatı düzeltin.', 'danger');
    redirect(BASE_URL . 'modules/quotes/form.php' . ($id ? '?id=' . $id : ''));
}

try {
    $pdo->beginTransaction();

    if ($id > 0) {
        // Düzenleme önceki hali ezmesin: mevcut durum revizyon olarak saklanır
        ensureQuoteRevisionBaseline($pdo, $id, (int)$_SESSION['user_id']);

        // Eski kalemleri sil (toplamlar kalemlerden yeniden hesaplanır)
        $stmt = $pdo->prepare("DELETE FROM quote_items WHERE quote_id = ?");
        $stmt->execute([$id]);
        $quoteId = $id;

        // Eski yetkilileri sil
        $stmt = $pdo->prepare("DELETE FROM quote_contacts WHERE quote_id = ?");
        $stmt->execute([$id]);

        setFlashMessage('Teklif başarıyla güncellendi.', 'success');
    } else {
        // Yeni kayıt; toplamlar kalemlerden hesaplanıp sonra UPDATE edilir
        $stmt = $pdo->prepare("INSERT INTO quotes (quote_no, customer_id, user_id, frontpage_id, quote_date, validity_date, status, currency, content, notes)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$quote_no, $customer_id, $_SESSION['user_id'], $frontpage_id, $quote_date, $validity_date ?: null, $status,
                        $currency, $content, $notes]);
        $quoteId = $pdo->lastInsertId();
    }

    // Kalemleri ekle (tutarlar satır para biriminde; ana para birimine çevrilmiş karşılıkları da saklanır)
    $stmtItem = $pdo->prepare("INSERT INTO quote_items (quote_id, product_id, product_name, product_image, product_description,
                                stock_code, currency, exchange_rate, unit_price, unit_price_base, cost_price, quantity, discount_rate, discount_amount,
                                vat_rate, line_subtotal, line_vat, line_total, line_total_base, sort_order)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $baseSubtotal = 0.0;
    $baseDiscount = 0.0;
    $baseVat = 0.0;
    $baseGrand = 0.0;

    foreach ($items as $sortOrder => $item) {
        $productId = !empty($item['product_id']) ? intval($item['product_id']) : null;
        $costPrice = $productId !== null ? ($costSnapshots[$productId] ?? null) : null;
        $productName = trim($item['product_name'] ?? '');
        $productImage = trim($item['product_image'] ?? '');
        $stockCode = trim($item['stock_code'] ?? '');
        $unitPrice = floatval($item['unit_price'] ?? 0);
        $quantity = intval($item['quantity'] ?? 1);
        $discountRate = floatval($item['discount_rate'] ?? 0);
        $vatRate = floatval($item['vat_rate'] ?? 0);

        $lineCurrency = strtoupper(trim($item['currency'] ?? $currency));
        if (!array_key_exists($lineCurrency, CURRENCIES) ||
            ($lineCurrency !== $currency && (!$second_currency || $lineCurrency !== $second_currency))) {
            $lineCurrency = $currency;
        }
        $lineRate = quoteLineFactor($lineCurrency, $currency, $second_currency, $exchange_rate);

        // Ürün adı yoksa DB'den çek
        if (empty($productName) && $productId) {
            $stmtP = $pdo->prepare("SELECT name, image, description, stock_code FROM products WHERE id = ?");
            $stmtP->execute([$productId]);
            $pData = $stmtP->fetch();
            if ($pData) {
                $productName = $pData['name'];
                if (empty($productImage)) $productImage = $pData['image'] ?? '';
                if (empty($stockCode)) $stockCode = $pData['stock_code'] ?? '';
            }
        }

        $lineSubtotal = round($unitPrice * $quantity, 2);
        $discountAmount = round($lineSubtotal * $discountRate / 100, 2);
        $discountedSubtotal = $lineSubtotal - $discountAmount;
        $lineVat = round($discountedSubtotal * $vatRate / 100, 2);
        $lineTotal = round($discountedSubtotal + $lineVat, 2);
        $lineTotalBase = round($lineTotal * $lineRate, 2);

        $baseSubtotal += round($lineSubtotal * $lineRate, 2);
        $baseDiscount += round($discountAmount * $lineRate, 2);
        $baseVat += round($lineVat * $lineRate, 2);
        $baseGrand += $lineTotalBase;

        $stmtItem->execute([
            $quoteId, $productId, $productName, $productImage, null,
            $stockCode, $lineCurrency, $lineRate, $unitPrice, round($unitPrice * $lineRate, 4), $costPrice, $quantity,
            $discountRate, $discountAmount, $vatRate,
            $lineSubtotal, $lineVat, $lineTotal, $lineTotalBase, intval($item['sort_order'] ?? $sortOrder)
        ]);
    }

    // Teklif toplamları: ana para biriminde saklanır, ikinci para birimi kur ile hesaplanır
    $subtotal = round($baseSubtotal, 2);
    $total_discount = round($baseDiscount, 2);
    $total_vat = round($baseVat, 2);
    $grand_total = round($baseGrand, 2);
    $subtotal_second = $second_currency ? round($subtotal * $exchange_rate, 2) : 0;
    $total_vat_second = $second_currency ? round($total_vat * $exchange_rate, 2) : 0;
    $grand_total_second = $second_currency ? round($grand_total * $exchange_rate, 2) : 0;

    $stmtTotals = $pdo->prepare("UPDATE quotes SET subtotal = ?, total_discount = ?, total_vat = ?, grand_total = ?,
                                 second_currency = ?, exchange_rate = ?, rate_date = ?, rate_source = ?, show_dual = ?,
                                 subtotal_second = ?, total_vat_second = ?, grand_total_second = ?, currency = ?
                                 WHERE id = ?");
    $stmtTotals->execute([$subtotal, $total_discount, $total_vat, $grand_total,
                          $second_currency, $exchange_rate, $rate_date, $rate_source, $show_dual,
                          $subtotal_second, $total_vat_second, $grand_total_second, $currency, $quoteId]);

    // Dipnotları kaydet
    $stmt = $pdo->prepare("DELETE FROM quote_footnotes WHERE quote_id = ?");
    $stmt->execute([$quoteId]);
    if (!empty($footnotes)) {
        $stmtFn = $pdo->prepare("INSERT INTO quote_footnotes (quote_id, footnote_id) VALUES (?, ?)");
        foreach ($footnotes as $fnId) {
            $stmtFn->execute([$quoteId, intval($fnId)]);
        }
    }

    // Yetkilileri kaydet
    $stmt = $pdo->prepare("DELETE FROM quote_contacts WHERE quote_id = ?");
    $stmt->execute([$quoteId]);
    if (!empty($contact_ids)) {
        $stmtCt = $pdo->prepare("INSERT INTO quote_contacts (quote_id, contact_id) VALUES (?, ?)");
        foreach ($contact_ids as $cId) {
            $stmtCt->execute([$quoteId, intval($cId)]);
        }
    }

    // Belgeleri kaydet
    $stmt = $pdo->prepare("DELETE FROM quote_documents WHERE quote_id = ?");
    $stmt->execute([$quoteId]);
    if (!empty($document_ids)) {
        $stmtDoc = $pdo->prepare("INSERT INTO quote_documents (quote_id, document_id) VALUES (?, ?)");
        foreach ($document_ids as $docId) {
            $stmtDoc->execute([$quoteId, intval($docId)]);
        }
    }

    // Kaydedilen yeni hali numaralı bir revizyon olarak sakla
    $newRevision = null;
    try {
        $newRevision = createQuoteRevision($pdo, $quoteId, (int)$_SESSION['user_id']);
    } catch (Throwable $e) {
        // Revizyon yazılamazsa teklif kaydı bozulmasın
        error_log('Revizyon kaydedilemedi: ' . $e->getMessage());
    }

    $pdo->commit();

    $revSuffix = $newRevision ? ' (Rev. ' . $newRevision . ')' : '';
    if (!$id) {
        require_once INCLUDES_PATH . 'integrations.php';
        integrationDispatch('quote.created', [
            'quote_no' => $quote_no,
            'customer_id' => $customer_id,
            'durum' => $status,
            'para_birimi' => $currency,
        ]);
    }

    auditLog('crm.quotes', 'quotes', (int)$quoteId, $id ? 'update' : 'create',
        ['quote_no' => $quote_no, 'customer_id' => $customer_id, 'status' => $status, 'currency' => $currency],
        null,
        (int)($_SESSION['user_id'] ?? 0));

    setFlashMessage(($id ? 'Teklif güncellendi' : 'Yeni teklif oluşturuldu') . $revSuffix . '.', 'success');
    redirect(BASE_URL . 'modules/quotes/view.php?id=' . $quoteId);

} catch (Exception $e) {
    $pdo->rollBack();
    error_log('Teklif kaydetme hatası: ' . $e->getMessage());
    setFlashMessage('Teklif kaydedilirken bir hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/quotes/form.php' . ($id ? '?id=' . $id : ''));
}
