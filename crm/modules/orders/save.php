<?php
/** 
 * Proars CRM - Sipariş Kaydetme İşlemci 
 * Sipariş kaydetme, durum güncelleme 
 */ 
require_once __DIR__ . '/../../config/app.php'; 
startSecureSession(); 
require_once INCLUDES_PATH . 'auth_check.php'; 
require_once INCLUDES_PATH . 'mailer.php'; 

$pdo = getDBConnection(); 

$module = $_POST['module'] ?? ''; 
if ($module !== 'orders') { 
    redirect(BASE_URL . 'index.php'); 
} 

if (!validateCSRFToken()) { 
    setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger'); 
    redirect(BASE_URL . 'modules/orders/index.php'); 
} 

// Get form data 
$id = intval($_POST['id'] ?? 0); 
$quoteId = intval($_POST['quote_id'] ?? 0); 
$orderNo = $_POST['order_no'] ?? ''; 
$customerId = intval($_POST['customer_id'] ?? 0); 
$orderDate = $_POST['order_date'] ?? date('Y-m-d'); 
$dueDate = $_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days')); 
$status = $_POST['status'] ?? 'pending'; 

// --- Closed-enum validation for status --- 
$orderStatuses = ['pending', 'confirmed', 'shipped', 'delivered', 'cancelled']; 
if (!in_array($status, $orderStatuses, true)) { 
    setFlashMessage('Geçersiz sipariş durumu.', 'danger'); 
    redirect(BASE_URL . 'modules/orders/form.php'); 
} 
// ------------------------------------------ 
$notes = $_POST['notes'] ?? ''; 

if ($id > 0) { 
    // Existing order - update 
    $stmt = $pdo->prepare("SELECT id, quote_id, status, customer_id FROM orders WHERE id = ?"); 
    $stmt->execute([$id]); 
    $order = $stmt->fetch(); 

    if (!$order) { 
        setFlashMessage('Sipariş bulunamadı.', 'danger'); 
        redirect(BASE_URL . 'modules/orders/index.php'); 
    } 

    $previousStatus = $order['status'] ?? 'pending'; 
    $userId = (int)($_SESSION['user_id'] ?? 0) ?: null; 
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null; 
    $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null; 

    try { 
    $pdo->beginTransaction(); 

    $updateStmt = $pdo->prepare("UPDATE orders SET status = ?, notes = ?, due_date = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?"); 
    $updateStmt->execute([$status, $notes, $dueDate, $id]); 

    # Log field-level changes for price/discount traceability 
    $auditStmt = $pdo->prepare("INSERT INTO audit_log (user_id, module_key, table_name, record_id, action, new_values, old_values, ip_address, user_agent, created_at) VALUES (?, 'orders', 'orders', ?, 'status_update', ?, ?, ?, ?, NOW())"); 
    $auditStmt->execute([$userId, $id, json_encode(["status" => $status]), json_encode(["status" => $previousStatus]), $ipAddress, $userAgent]); 

    setFlashMessage("Sipariş #$orderNo güncellendi.", 'success'); 

    // Send notification email if status changed to shipped or delivered 
    if ($status !== $previousStatus && in_array($status, ['shipped', 'delivered', 'confirmed'])) { 
        try { 
            $customerEmailStmt = $pdo->prepare("SELECT email FROM customers WHERE id = ?"); 
            $customerEmailStmt->execute([$order['customer_id']]); 
            $customerEmail = $customerEmailStmt->fetchColumn(); 

            if ($customerEmail) { 
                $subject = 'ProARS - Sipariş Durum Güncellemesi'; 
                $htmlBody = '<h3>Sipariş Durumu Güncellendi</h3>' 
                    . '<p><strong>Sipariş No:</strong> ' . e($orderNo) . '</p>' 
                    . '<p><strong>Yeni Durum:</strong> ' . e(ucfirst($status)) . '</p>'; 

                if ($status === 'shipped') { 
                    $htmlBody .= '<p><strong>Tahmini Kargo Takip:</strong> Siparişiniz shipped durumunda. Lütfen kargo şirketi takip numaranızı izleyin.</p>'; 
                } elseif ($status === 'delivered') { 
                    $htmlBody .= '<p>Siparişiniz teslim edildi. Tercih ettiğiniz ürünler size ulaştı.</p>'; 
                } 

                $ok = sendMailWithSettings($pdo, [ 
                    'to'           => $customerEmail, 
                    'subject'      => $subject, 
                    'body'         => $htmlBody, 
                    'alt_body'     => 'ProARS - Sipariş Durum Güncellemesi: ' . $orderNo . '. Yeni Durum: ' . $status, 
                    'context'      => 'order_status_update', 
                    'related_type' => 'order', 
                    'related_id'   => (int)$id, 
                ]); 

                if (!$ok) { 
                    setFlashMessage('Sipariş durumu güncellendi, ancak bilgilendirme e-postası gönderilemedi.', 'warning'); 
                } 
            } 
        } catch (Throwable $e) { 
            error_log('[order_status_email] Hata: ' . $e->getMessage()); 

        // Stock reservation: allocate stock when order is confirmed 
        // When order status changes to 'confirmed', reserve the ordered quantity 
        // When order is shipped/delivered, the reserved quantity is subtracted from stock_quantity 
        // When order is cancelled, the reserved quantity is released back to available stock 
        if ($status === 'confirmed' && $previousStatus !== 'confirmed') { 
            // Get order items with product IDs AND all needed fields for stock movement records
            $reserveStmt = $pdo->prepare("SELECT oi.product_id, oi.quantity, oi.product_code, oi.product_name, oi.unit_price, oi.unit_currency FROM order_items oi WHERE oi.order_id = ?"); 
            $reserveStmt->execute([$id]); 
            $orderItems = $reserveStmt->fetchAll(PDO::FETCH_ASSOC); 

            foreach ($orderItems as $item) { 
                $productId = (int)$item['product_id']; 
                $reserveQty = (int)$item['quantity']; 

                // Increase reserved quantity 
                $pdo->prepare("UPDATE products SET reserved_quantity = reserved_quantity + ? WHERE id = ?") 
                    ->execute([$reserveQty, $productId]); 

                // Write stock movement record for audit trail (reservation) 
                // stock_movements has 12 columns: movement_type, reference_type, reference_id, product_id, stock_code, product_name, quantity, unit_cost, total_cost, currency, reason, notes
                $movementStmt = $pdo->prepare("INSERT INTO stock_movements (movement_type, reference_type, reference_id, product_id, stock_code, product_name, quantity, unit_cost, total_cost, currency, reason, notes) VALUES ('reservation', 'order', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"); 
                $movementStmt->execute([$id, $productId,
                    $item['product_code'] ?? '', $item['product_name'] ?? '',
                    $reserveQty, (float)$item['unit_price'] ?? 0,
                    ((float)$item['unit_price'] ?? 0) * (int)$item['quantity'],
                    $item['unit_currency'] ?? 'TRY',
                    'Siparis onaylandigina gore stok ayrildi',
                    'Siparis ' . $status . ' durumunda stok ayrildi, qty:' . $reserveQty
                ]); 
            } 
        } 

        // Release reserved stock on cancellation 
        if ($previousStatus !== null && $previousStatus === 'confirmed' && $status !== 'confirmed' && $status !== 'shipped' && $status !== 'delivered') { 
            // Get order items with all needed fields 
            $releaseStmt = $pdo->prepare("SELECT oi.product_id, oi.quantity, oi.product_code, oi.product_name, oi.unit_price, oi.unit_currency FROM order_items oi WHERE oi.order_id = ?"); 
            $releaseStmt->execute([$id]); 
            $orderItems = $releaseStmt->fetchAll(PDO::FETCH_ASSOC); 

            foreach ($orderItems as $item) { 
                $productId = (int)$item['product_id']; 
                $releaseQty = (int)$item['quantity']; 

                // Decrease reserved quantity (release) 
                $pdo->prepare("UPDATE products SET reserved_quantity = reserved_quantity - ? WHERE id = ? AND reserved_quantity >= ?") 
                    ->execute([$releaseQty, $productId, $releaseQty]); 

                // Increase available stock back 
                $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?") 
                    ->execute([$releaseQty, $productId]); 

                // Write stock movement record for audit trail (release) 
                $movementStmt = $pdo->prepare("INSERT INTO stock_movements (movement_type, reference_type, reference_id, product_id, stock_code, product_name, quantity, unit_cost, total_cost, currency, reason, notes) VALUES ('release', 'order', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"); 
                $movementStmt->execute([$id, $productId,
                    $item['product_code'] ?? '', $item['product_name'] ?? '',
                    $releaseQty, (float)$item['unit_price'] ?? 0,
                    ((float)$item['unit_price'] ?? 0) * (int)$item['quantity'],
                    $item['unit_currency'] ?? 'TRY',
                    'Siparis iptal edildi, stok serbest bitti',
                    'Siparis iptal edildiginde stok serbest bitti, qty:' . $releaseQty
                ]); 
            } 
        } 

            setFlashMessage('Sipariş durumu güncellendi, e-posta gönderilirken hata oluştu.', 'warning'); 
        } 
    } 

    // Outbound stock movement: reduce product stock when order is shipped or delivered 
    // Prevent overselling by checking stock before deduction 
    if ($status !== $previousStatus && in_array($status, ['shipped', 'delivered', 'confirmed'])) { 
        // Get all order items with product IDs AND all needed fields for stock deduction and stock movement records 
        $itemStmt = $pdo->prepare("SELECT oi.product_id, oi.quantity, oi.product_code, oi.product_name, oi.unit_price, oi.unit_currency FROM order_items oi WHERE oi.order_id = ?"); 
        $itemStmt->execute([$id]); 
        $orderItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC); 

        $canFulfill = true; 
        $stockErrors = []; 

        // Check stock and calculate new quantities 
        foreach ($orderItems as $item) { 
            $productId = (int)$item['product_id']; 
            $orderedQty = (int)$item['quantity']; 
            $currentStock = (int)($item['stock_quantity'] ?? 0); 
            // Note: stock_quantity is on the products table, not order_items. We need to join or get it separately.
            // For now, let's query products table for stock.
            $prodStmt = $pdo->prepare("SELECT stock_quantity FROM products WHERE id = ?"); 
            $prodStmt->execute([$productId]); 
            $prodRow = $prodStmt->fetch(); 
            $currentStock = (int)($prodRow['stock_quantity'] ?? 0); 
            $newStock = $currentStock - $orderedQty; 

            // Block if stock would go negative (overselling prevention) 
            if ($newStock < 0) { 
                $canFulfill = false; 
                $stockErrors[] = [ 
                    'product_id' => $productId, 
                    'requested' => $orderedQty, 
                    'available' => $currentStock, 
                    'shortfall' => abs($newStock) 
                ]; 
            } 
        } 

        // If all items have sufficient stock, deduct from products 
        if ($canFulfill) { 
            foreach ($orderItems as $item) { 
                $productId = (int)$item['product_id']; 
                $orderedQty = (int)$item['quantity']; 
                $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?") 
                    ->execute([$orderedQty, $productId]); 
                // Write stock movement record for audit trail 
                $movementStmt = $pdo->prepare("INSERT INTO stock_movements (movement_type, reference_type, reference_id, product_id, stock_code, product_name, quantity, unit_cost, total_cost, currency, reason, notes) VALUES ('sale', 'order', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"); 
                $movementStmt->execute([$id, $productId,
                    $item['product_code'] ?? '', $item['product_name'] ?? '',
                    $item['quantity'], 
                    (float)$item['unit_price'] ?? 0,
                    ((float)$item['unit_price'] ?? 0) * (int)$item['quantity'],
                    $item['unit_currency'] ?? 'TRY',
                    'Siparis tamamlandigina ulasti',
                    'Siparis ' . $status . ' indirildi, qty:' . (int)$item['quantity'] . ' stok dusuldu'
                ]); 
            } 
            setFlashMessage('Stock updated: Order ' . $status . ' qty reduced from stock_quantity.', 'success'); 
        } else { 
            // Roll back the whole update so status, audit and stock stay in sync. 
            if ($pdo->inTransaction()) { 
                $pdo->rollBack(); 
            } 
            $errorDetail = $stockErrors[0] ?? 'Bilinmeyen hata'; 
            setFlashMessage('Stok yetersiz: Urun ID ' . $errorDetail['product_id'] . ', ' . $errorDetail['requested'] . ' adet istendi ama sadece ' . $errorDetail['available'] . ' adet stok var. (Eksik: ' . $errorDetail['shortfall'] . ' adet). Sipari kaydedilemedi.', 'danger'); 
            redirect(BASE_URL . 'modules/orders/index.php'); 
        } 
    } 

    $pdo->commit(); 
    } catch (Throwable $e) { 
        if ($pdo->inTransaction()) { 
            $pdo->rollBack(); 
        } 
        error_log('[order_save] Hata: ' . $e->getMessage()); 
        setFlashMessage('Sipariş kaydedilirken bir hata oluştu.', 'danger'); 
        redirect(BASE_URL . 'modules/orders/index.php'); 
    } 

    redirect(BASE_URL . 'modules/orders/index.php'); 
    } elseif ($quoteId > 0 && $id === 0) { 
    // Create order from quote (one-click via form submission). 
    // A quote may produce more than one order; each order gets its own number. 
    // Get quote details 
    $qStmt = $pdo->prepare("SELECT q.*, c.company_name FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id WHERE q.id = ? AND q.deleted_at IS NULL"); 
    $qStmt->execute([$quoteId]); 
    $quote = $qStmt->fetch(); 

    if (!$quote) { 
        setFlashMessage('Teklif bulunamadı.', 'danger'); 
        redirect(BASE_URL . 'modules/quotes/index.php'); 
    } 

    $orderCurrency = strtoupper(trim((string)($quote['currency'] ?? 'TRY'))); 
    if (!array_key_exists($orderCurrency, CURRENCIES)) { 
        $orderCurrency = 'TRY'; 
    } 

    // Load quote lines. Amounts live on quote_items; products has no vat_rate. 
    $itemStmt = $pdo->prepare("SELECT qi.* FROM quote_items qi WHERE qi.quote_id = ? ORDER BY qi.sort_order ASC, qi.id ASC"); 
    $itemStmt->execute([$quoteId]); 

    $itemsData = []; 
    while ($item = $itemStmt->fetch()) { 
        $unitPrice = (float)($item['unit_price'] ?? 0); 
        $quantity = (float)($item['quantity'] ?? 1); 
        $discountRate = (float)($item['discount_rate'] ?? 0); 
        $discountAmount = array_key_exists('discount_amount', $item) 
            ? (float)$item['discount_amount'] 
            : 0.0; 
        $vatRate = (float)($item['vat_rate'] ?? 0); 
        $lineCurrency = strtoupper(trim((string)($item['currency'] ?? $orderCurrency))); 
        if (!array_key_exists($lineCurrency, CURRENCIES)) { 
            $lineCurrency = $orderCurrency; 
        } 
        $lineRate = isset($item['exchange_rate']) ? (float)$item['exchange_rate'] : 1.0; 
        if ($lineRate <= 0) { 
            $lineRate = 1.0; 
        } 

        $lineSubtotal = array_key_exists('line_subtotal', $item) 
            ? (float)$item['line_subtotal'] 
            : round($unitPrice * $quantity, 2); 
        if (!array_key_exists('discount_amount', $item) && $discountRate > 0) { 
            $discountAmount = round($lineSubtotal * $discountRate / 100, 2); 
        } 
        $discountedSubtotal = max(0.0, $lineSubtotal - $discountAmount); 

        $lineVat = array_key_exists('line_vat', $item) 
            ? (float)$item['line_vat'] 
            : round($discountedSubtotal * $vatRate / 100, 2); 

        $lineTotal = array_key_exists('line_total', $item) 
            ? (float)$item['line_total'] 
            : round($discountedSubtotal + $lineVat, 2); 

        $unitPriceBase = array_key_exists('unit_price_base', $item) 
            ? (float)$item['unit_price_base'] 
            : round($unitPrice * $lineRate, 4); 
        $lineTotalBase = array_key_exists('line_total_base', $item) 
            ? (float)$item['line_total_base'] 
            : round($lineTotal * $lineRate, 2); 

        $itemsData[] = [ 
            'quote_item_id' => (int)$item['id'], 
            'product_id' => !empty($item['product_id']) ? (int)$item['product_id'] : null, 
            'product_name' => (string)($item['product_name'] ?? ''), 
            'product_code' => (string)($item['stock_code'] ?? ''), 
            'quantity' => $quantity, 
            'unit_price' => $unitPrice, 
            'unit_price_base' => $unitPriceBase, 
            'currency' => $lineCurrency, 
            'exchange_rate' => $lineRate, 
            'discount_rate' => $discountRate, 
            'discount_amount' => $discountAmount, 
            'vat_rate' => $vatRate, 
            'line_subtotal' => $lineSubtotal, 
            'line_vat' => $lineVat, 
            'line_total' => $lineTotal, 
            'line_total_base' => $lineTotalBase, 
            'line_rate' => $lineRate, 
            'sort_order' => (int)($item['sort_order'] ?? 0), 
        ]; 
    } 

    // Preserve the quote's stored rate/second-currency snapshot instead of 
    // recalculating totals from lines when the quote already has stored totals. 
    $hasStoredQuoteTotals = array_key_exists('subtotal', $quote) 
        && (abs((float)$quote['subtotal']) > 0.0001 || abs((float)($quote['grand_total'] ?? 0)) > 0.0001 || abs((float)($quote['total_vat'] ?? 0)) > 0.0001); 

    $quoteSubtotal = (float)($quote['subtotal'] ?? 0); 
    $quoteDiscount = (float)($quote['total_discount'] ?? 0); 
    $quoteVat = (float)($quote['total_vat'] ?? 0); 
    $quoteGrand = (float)($quote['grand_total'] ?? 0); 

    $subtotal = 0.0; 
    $totalVat = 0.0; 
    foreach ($itemsData as $item) { 
        $subtotal += round($item['line_subtotal'] * $item['line_rate'], 2) 
            - round($item['discount_amount'] * $item['line_rate'], 2); 
        $totalVat += round($item['line_vat'] * $item['line_rate'], 2); 
    } 
    $subtotal = max(0.0, round($subtotal, 2)); 
    $totalVat = round($totalVat, 2); 
    $grandTotal = round($subtotal + $totalVat, 2); 

    if ($hasStoredQuoteTotals) { 
        $subtotal = max(0.0, round($quoteSubtotal - $quoteDiscount, 2)); 
        $totalVat = round($quoteVat, 2); 
        $grandTotal = $quoteGrand > 0 ? round($quoteGrand, 2) : round($subtotal + $totalVat, 2); 
    } 

    $orderSecondCurrency = !empty($quote['second_currency']) ? strtoupper(trim((string)$quote['second_currency'])) : null; 
    if ($orderSecondCurrency === $orderCurrency) { 
        $orderSecondCurrency = null; 
    } 
    $orderExchangeRate = isset($quote['exchange_rate']) ? (float)$quote['exchange_rate'] : 1.0; 
    if ($orderExchangeRate <= 0 || !is_finite($orderExchangeRate)) { 
        $orderExchangeRate = 1.0; 
    } 
    $orderRateDate = !empty($quote['rate_date']) ? $quote['rate_date'] : null; 
    $orderRateSource = in_array(($quote['rate_source'] ?? ''), ['manual', 'tcmb'], true) 
        ? $quote['rate_source'] 
        : 'manual'; 
    $orderShowDual = $orderSecondCurrency !== null ? (int)($quote['show_dual'] ?? 1) : 0; 

    if ($orderSecondCurrency !== null) { 
        $subtotalSecond = array_key_exists('subtotal_second', $quote) 
            ? (float)$quote['subtotal_second'] 
            : round($quoteSubtotal * $orderExchangeRate, 2); 
        $totalVatSecond = array_key_exists('total_vat_second', $quote) 
            ? (float)$quote['total_vat_second'] 
            : round($totalVat * $orderExchangeRate, 2); 
        $grandTotalSecond = array_key_exists('grand_total_second', $quote) 
            ? (float)$quote['grand_total_second'] 
            : round($grandTotal * $orderExchangeRate, 2); 
        $discountSecond = round($quoteDiscount * $orderExchangeRate, 2); 
        $totalAmountSecond = max(0.0, round($subtotalSecond - $discountSecond, 2)); 
    } else { 
        $subtotalSecond = 0.0; 
        $totalAmountSecond = 0.0; 
        $totalVatSecond = 0.0; 
        $grandTotalSecond = 0.0; 
    } 

    // Create order. The sequence gives a unique number; the retry covers a 
    // number that was entered manually between generation and insert. 
    $insertStmt = $pdo->prepare("INSERT INTO orders 
        (order_no, quote_id, customer_id, status, total_amount, total_vat, total_currency, 
         second_currency, exchange_rate, rate_date, rate_source, show_dual, 
         subtotal_second, total_amount_second, total_vat_second, grand_total, grand_total_second, 
         order_date, due_date, notes) 
        VALUES (?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $orderId = 0; 
    $orderNo = generateOrderNumber($pdo); 
    $pdo->beginTransaction(); 
    try { 
        for ($attempt = 0; $attempt < 5; $attempt++) { 
            try { 
                $insertStmt->execute([ 
                    $orderNo, $quoteId, $quote['customer_id'], $subtotal, $totalVat, $orderCurrency, 
                    $orderSecondCurrency, $orderExchangeRate, $orderRateDate, $orderRateSource, $orderShowDual, 
                    $subtotalSecond, $totalAmountSecond, $totalVatSecond, $grandTotal, $grandTotalSecond, 
                    $orderDate, $dueDate, $notes, 
                ]); 
                $orderId = (int)$pdo->lastInsertId(); 
                break; 
            } catch (PDOException $e) { 
                if (!isDuplicateKeyError($e)) { 
                    throw $e; 
                } 
                $orderNo = generateOrderNumber($pdo); 
            } 
        } 

        if ($orderId <= 0) { 
            throw new RuntimeException('Sipariş numarası oluşturulamadı.'); 
        } 
        // Copy quote items to order items, including the stored rate snapshot. 
        $itemInsert = $pdo->prepare("INSERT INTO order_items 
            (order_id, quote_item_id, product_id, product_name, product_code, quantity, 
             unit_price, unit_price_base, unit_currency, exchange_rate, discount_rate, discount_amount, vat_rate, 
             line_total, line_total_base, sort_order) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($itemsData as $item) { 
            $itemInsert->execute([ 
                $orderId, 
                $item['quote_item_id'], 
                $item['product_id'], 
                $item['product_name'], 
                $item['product_code'], 
                $item['quantity'], 
                $item['unit_price'], 
                $item['unit_price_base'], 
                $item['currency'], 
                $item['exchange_rate'], 
                $item['discount_rate'], 
                $item['discount_amount'], 
                $item['vat_rate'], 
                $item['line_total'], 
                $item['line_total_base'], 
                $item['sort_order'], 
            ]); 
        } 

        // Update quote status to approved 
        $updateQuote = $pdo->prepare("UPDATE quotes SET status = 'approved' WHERE id = ?"); 
        $updateQuote->execute([$quoteId]); 

        $pdo->commit(); 
        setFlashMessage("Sipariş otomatik oluşturuldu: $orderNo. Teklif onaylandı ve sipariş oluşturuldu.", 'success'); 
        redirect(BASE_URL . 'modules/orders/index.php?id=' . $orderId . '&quote_id=' . $quoteId); 
    } catch (Throwable $e) { 
        if ($pdo->inTransaction()) { 
            $pdo->rollBack(); 
        } 
        error_log('Sipariş oluşturma hatası: ' . $e->getMessage()); 
        setFlashMessage('Sipariş oluşturulurken hata oluştu.', 'danger'); 
        redirect(BASE_URL . 'modules/quotes/index.php?id=' . $quoteId); 
    } 

} else { 
    // Direct order save (editing existing) 
    setFlashMessage('Geçersiz işlem.', 'danger'); 
    redirect(BASE_URL . 'modules/orders/index.php'); 
}