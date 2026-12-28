<?php
/**
 * Proars CRM - Invoice payment release controls.
 *
 * Shared by the web payment release endpoint and the CLI tools:
 *   - three-way match (PO line -> invoice line) with the existing tolerances
 *   - duplicate supplier invoice check (same invoice no, or same supplier
 *     with equal amount / same period within 30 days)
 *   - payment release only when both checks pass
 *   - manager approval for exception requests
 */
require_once __DIR__ . '/audit.php';

if (!defined('INVOICE_QTY_TOLERANCE_PCT')) {
    define('INVOICE_QTY_TOLERANCE_PCT', 5.0);
    define('INVOICE_AMT_TOLERANCE_PCT', 3.0);
    define('INVOICE_OVERPAYMENT_PCT', 0.5);
    define('INVOICE_VAT_STANDARD_PCT', 18.0);
    define('INVOICE_UNMATCHED_LIMIT_RATIO', 0.2);
    define('INVOICE_MATCH_EPSILON', 1e-6);
}

function invoiceMatchStatusMap(): array
{
    return [
        'matched'     => 'payment_released',
        'overpayment' => 'overpayment_review_required',
        'partial'     => 'partial',
        'unmatched'   => 'unmatched',
    ];
}

function invoiceMatchWithinTolerance(float $delta, float $expected, float $percent): bool
{
    return $expected > 0
        ? abs($delta) / $expected * 100 <= $percent
        : abs($delta) < INVOICE_MATCH_EPSILON;
}

function invoiceMatchItemStatus(float $qtyDelta, float $expectedQty, float $amountDelta, float $expectedAmount): string
{
    $qtyWithin = invoiceMatchWithinTolerance($qtyDelta, $expectedQty, INVOICE_QTY_TOLERANCE_PCT);
    $amountWithin = invoiceMatchWithinTolerance($amountDelta, $expectedAmount, INVOICE_AMT_TOLERANCE_PCT);

    if ($qtyWithin && $amountWithin) {
        return 'matched';
    }
    if ($amountWithin) {
        return 'partial';
    }
    return $amountDelta > 0 ? 'overpayment' : 'unmatched';
}

function invoiceMatchOverallStatus(array $counts, float $invoiceTotal, float $poTotal, float $vatRate = null): string
{
    error_log('DEBUG OM called: counts=' . json_encode($counts) . ' invoiceTotal=' . $invoiceTotal . ' poTotal=' . $poTotal . ' vatRate=' . ($vatRate ?? 'null'));
    if ($vatRate === null) {
        $vatRate = INVOICE_VAT_STANDARD_PCT;
    }

    $items = array_sum($counts);
    if ($items === 0) {
        return 'unmatched';
    }

    // Compare net with net: convert PO gross total to net using actual VAT rate.
    // invoiceTotal is net (excludes VAT); poTotal is gross (includes VAT).
    $poNet = $poTotal > 0 ? $poTotal / (1 + $vatRate / 100) : 0;
    error_log('DEBUG poNet=' . $poNet . ' poTotal=' . $poTotal . ' vatRate=' . $vatRate . ' invoiceTotal=' . $invoiceTotal);
    error_log('DEBUG overpayment check: overpayment_count=' . ($counts['overpayment'] ?? 0) . ' poNet=' . $poNet . ' invoiceTotal=' . $invoiceTotal . ' pct=' . (abs($invoiceTotal - $poNet) / max($poNet, 0.0001) * 100) . ' threshold=' . INVOICE_OVERPAYMENT_PCT);
    if ($counts['overpayment'] > 0
        || ($poNet > 0 && abs($invoiceTotal - $poNet) / $poNet * 100 >= INVOICE_OVERPAYMENT_PCT)) {
        return 'overpayment';
    }
    if ($poTotal == 0) {
        return $invoiceTotal == 0 ? 'matched' : 'unmatched';
    }
    if ($counts['unmatched'] > $items * INVOICE_UNMATCHED_LIMIT_RATIO) {
        return 'unmatched';
    }

    return $counts['matched'] === $items ? 'matched' : 'partial';
}

/**
 * Evaluate the three-way match for one invoice without writing to the database.
 */
function invoiceMatchEvaluate(PDO $pdo, int $invoiceId): array
{
    $emptyCounts = ['matched' => 0, 'partial' => 0, 'overpayment' => 0, 'unmatched' => 0];

    $invoiceStmt = $pdo->prepare(
        'SELECT i.*, po.supplier_name, po.status AS po_status, po.received_at AS po_received_at
         FROM invoices i
         LEFT JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.id = ? LIMIT 1'
    );
    $invoiceStmt->execute([$invoiceId]);
    $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        return [
            'ok' => false,
            'error' => 'Fatura bulunamadı.',
            'invoice_id' => $invoiceId,
            'eligible' => false,
            'status' => 'unmatched',
            'stored_status' => 'unmatched',
            'counts' => $emptyCounts,
            'items' => [],
            'invoice_total' => 0.0,
            'po_total' => 0.0,
            'message' => 'Fatura bulunamadı.',
        ];
    }

    // PO iptal edilmişse mutabakat yapılamaz
    if (!empty($invoice['po_status']) && strtolower($invoice['po_status']) === 'cancelled') {
        return [
            'ok' => true,
            'invoice_id' => $invoiceId,
            'eligible' => false,
            'status' => 'cancelled_po',
            'stored_status' => 'unmatched',
            'counts' => $emptyCounts,
            'items' => [],
            'invoice_total' => (float)($invoice['total_amount'] ?? 0.0),
            'po_total' => 0.0,
            'message' => 'PO iptal edilmiş, mutabakat yapılamaz.',
        ];
    }

    // PO teslim alınmadıysa mutabakat yapılamaz (received_at boşsa)
    if (empty($invoice['po_received_at'])) {
        return [
            'ok' => true,
            'invoice_id' => $invoiceId,
            'eligible' => false,
            'status' => 'po_not_received',
            'stored_status' => 'unmatched',
            'counts' => $emptyCounts,
            'items' => [],
            'invoice_total' => (float)($invoice['total_amount'] ?? 0.0),
            'po_total' => 0.0,
            'message' => 'PO teslim alınmadı (received_at boş), mutabakat yapılamaz.',
        ];
    }

    $itemsStmt = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id');
    $itemsStmt->execute([$invoiceId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        return [
            'ok' => true,
            'invoice_id' => $invoiceId,
            'eligible' => false,
            'status' => 'unmatched',
            'stored_status' => 'unmatched',
            'counts' => $emptyCounts,
            'items' => [],
            'invoice_total' => (float)($invoice['total_amount'] ?? 0.0),
            'po_total' => 0.0,
            'message' => 'Fatura kalemi bulunmuyor.',
        ];
    }

    $poItemIds = array_values(array_unique(array_map('intval', array_column($items, 'po_item_id'))));
    $poItems = [];
    $poVatRate = null;
    if ($poItemIds) {
        $placeholders = implode(',', array_fill(0, count($poItemIds), '?'));
        $stmt = $pdo->prepare("SELECT * FROM purchase_order_items WHERE id IN ($placeholders)");
        $stmt->execute($poItemIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $poItem) {
            $poItems[(int)$poItem['id']] = $poItem;
            if ($poVatRate === null && isset($poItem['vat_rate'])) {
                $poVatRate = (float)$poItem['vat_rate'];
            }
        }
    }

    $counts = $emptyCounts;
    $poTotal = 0.0;
    $countedPoLines = [];
    $itemResults = [];

    foreach ($items as $item) {
        $poItem = $poItems[(int)($item['po_item_id'] ?? 0)] ?? null;
        $qtyDelta = 0.0;
        $amountDelta = 0.0;

        if ($poItem === null) {
            $status = 'unmatched';
        } elseif (($item['invoiced_currency'] ?? 'TRY') !== ($poItem['currency'] ?? 'TRY')) {
            $status = 'unmatched';
        } else {
            $qtyDelta = (float)$item['invoiced_quantity'] - (float)$poItem['quantity'];
            $amountDelta = (float)$item['invoiced_line_total'] - (float)$poItem['line_total'];
            $status = invoiceMatchItemStatus(
                $qtyDelta,
                (float)$poItem['quantity'],
                $amountDelta,
                (float)$poItem['line_total']
            );
        }

        $counts[$status]++;
        if ($poItem !== null && !isset($countedPoLines[(int)$poItem['id']])) {
            $poTotal += (float)$poItem['line_total'];
            $countedPoLines[(int)$poItem['id']] = true;
        }

        $itemResults[] = [
            'id' => (int)$item['id'],
            'qty_delta' => $qtyDelta,
            'amount_delta' => $amountDelta,
            'status' => $status,
        ];
    }

    $finalStatus = invoiceMatchOverallStatus($counts, (float)($invoice['total_amount'] ?? 0.0), $poTotal, $poVatRate);
    $storedStatus = invoiceMatchStatusMap()[$finalStatus] ?? 'unmatched';

    return [
        'ok' => true,
        'invoice_id' => $invoiceId,
        'eligible' => $finalStatus === 'matched',
        'status' => $finalStatus,
        'stored_status' => $stored_status,
        'counts' => $counts,
        'items' => $itemResults,
        'invoice_total' => (float)($invoice['total_amount'] ?? 0.0),
        'po_total' => $poTotal,
        'message' => $finalStatus === 'matched'
            ? 'Üç yönlü mutabakat eşleşti.'
            : 'Üç yönlü mutabakat eşleşmedi (' . $finalStatus . ').',
    ];
}

/**
 * Evaluate and store the three-way match result on the invoice and its lines.
 */
function invoiceMatchPersist(PDO $pdo, int $invoiceId): array
{
    $eval = invoiceMatchEvaluate($pdo, $invoiceId);
    if (empty($eval['ok'])) {
        return $eval;
    }

    $updateItem = $pdo->prepare(
        'UPDATE invoice_items SET quantity_variance = ?, amount_variance = ?, match_status = ?, updated_at = NOW() WHERE id = ?'
    );
    foreach ($eval['items'] as $result) {
        $updateItem->execute([
            (int)round($result['qty_delta']),
            round($result['amount_delta'], 2),
            $result['status'],
            $result['id'],
        ]);
    }

    $pdo->prepare('UPDATE invoices SET match_status = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$eval['stored_status'], $invoiceId]);

    return $eval;
}

function invoiceNormalizeSupplierName(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

function invoiceDuplicatePairType(array $a, array $b): ?string
{
    $sameNo = strcasecmp(trim((string)($a['invoice_no'] ?? '')), trim((string)($b['invoice_no'] ?? ''))) === 0;
    if ($sameNo) {
        return 'duplicate_invoice_no';
    }

    $amountSame = abs((float)($a['total_amount'] ?? 0) - (float)($b['total_amount'] ?? 0)) < 0.01;
    $dateA = strtotime((string)($a['issue_date'] ?? ''));
    $dateB = strtotime((string)($b['issue_date'] ?? ''));
    $days = ($dateA !== false && $dateB !== false) ? abs($dateA - $dateB) / 86400 : 9999;

    if ($amountSame && $days <= 30) {
        return 'duplicate_amount_date';
    }
    if ($days <= 30) {
        return 'same_date_different_amount';
    }
    return null;
}

/**
 * Check one invoice against other invoices of the same supplier.
 */
function invoiceDuplicateCheckForInvoice(PDO $pdo, int $invoiceId): array
{
    $targetStmt = $pdo->prepare(
        'SELECT i.id, i.invoice_no, i.issue_date, i.total_amount, i.total_currency,
                po.supplier_name
         FROM invoices i
         JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.id = ? LIMIT 1'
    );
    $targetStmt->execute([$invoiceId]);
    $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        return ['ok' => false, 'error' => 'Fatura bulunamadı.', 'has_duplicate' => false, 'matches' => [], 'count' => 0, 'summary' => ''];
    }

    $supplierKey = invoiceNormalizeSupplierName((string)($target['supplier_name'] ?? ''));
    if ($supplierKey === '') {
        return ['ok' => true, 'has_duplicate' => false, 'matches' => [], 'count' => 0, 'summary' => 'Tedarikçi bilgisi olmadan mükerrer kontrolü yapılamadı.'];
    }

    $stmt = $pdo->prepare(
        "SELECT i.id, i.invoice_no, i.issue_date, i.total_amount, i.total_currency,
                po.supplier_name
         FROM invoices i
         JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.id <> ? AND i.po_id IS NOT NULL
           AND (i.status IS NULL OR i.status <> 'cancelled')
         ORDER BY i.issue_date, i.id"
    );
    $stmt->execute([$invoiceId]);

    $matches = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $other) {
        if (invoiceNormalizeSupplierName((string)($other['supplier_name'] ?? '')) !== $supplierKey) {
            continue;
        }
        $type = invoiceDuplicatePairType($target, $other);
        if ($type === null) {
            continue;
        }
        $dateA = strtotime((string)$target['issue_date']);
        $dateB = strtotime((string)$other['issue_date']);
        $matches[] = [
            'invoice_id' => (int)$other['id'],
            'invoice_no' => (string)$other['invoice_no'],
            'issue_date' => (string)$other['issue_date'],
            'total_amount' => (float)$other['total_amount'],
            'currency' => (string)($other['total_currency'] ?? 'TRY'),
            'supplier_name' => (string)$other['supplier_name'],
            'type' => $type,
            'days_between' => ($dateA !== false && $dateB !== false) ? (int)round(abs($dateA - $dateB) / 86400) : 0,
        ];
    }

    return [
        'ok' => true,
        'has_duplicate' => !empty($matches),
        'matches' => $matches,
        'count' => count($matches),
        'summary' => !empty($matches)
            ? count($matches) . ' mükerrer fatura şüphesi bulundu.'
            : 'Mükerrer fatura şüphesi bulunmadı.',
    ];
}

/**
 * Scan all supplier invoices for duplicate/near-duplicate pairs (CLI tool).
 */
function invoiceDuplicateCheckAll(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT i.id, i.invoice_no, i.total_amount, i.issue_date, i.due_date,
                po.supplier_name, COALESCE(i.total_currency, po.currency, 'TRY') AS currency
         FROM invoices i
         JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.po_id IS NOT NULL
           AND (i.status IS NULL OR i.status <> 'cancelled')
         ORDER BY po.supplier_name, i.issue_date, i.id"
    );
    $allInvoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $bySupplier = [];
    foreach ($allInvoices as $inv) {
        $key = invoiceNormalizeSupplierName((string)($inv['supplier_name'] ?? ''));
        if ($key === '') {
            continue;
        }
        $bySupplier[$key]['supplier'] = (string)$inv['supplier_name'];
        $bySupplier[$key]['invoices'][] = $inv;
    }

    $flags = [];
    foreach ($bySupplier as $group) {
        $invoices = $group['invoices'];
        if (count($invoices) < 2) {
            continue;
        }
        $supplier = $group['supplier'];

        for ($i = 0; $i < count($invoices); $i++) {
            for ($j = $i + 1; $j < count($invoices); $j++) {
                $invA = $invoices[$i];
                $invB = $invoices[$j];
                $type = invoiceDuplicatePairType($invA, $invB);
                if ($type === null) {
                    continue;
                }

                $amountDiff = abs((float)$invA['total_amount'] - (float)$invB['total_amount']);
                $dateA = strtotime((string)$invA['issue_date']);
                $dateB = strtotime((string)$invB['issue_date']);
                $days = ($dateA !== false && $dateB !== false) ? (int)round(abs($dateA - $dateB) / 86400) : 0;

                $flags[] = [
                    'type' => $type,
                    'supplier' => $supplier,
                    'invoice_a' => $invA['invoice_no'] . ' (' . $invA['total_amount'] . ' ' . $invA['currency'] . ', ' . $invA['issue_date'] . ')',
                    'invoice_b' => $invB['invoice_no'] . ' (' . $invB['total_amount'] . ' ' . $invB['currency'] . ', ' . $invB['issue_date'] . ')',
                    'amount' => $invA['total_amount'],
                    'currency' => $invA['currency'],
                    'days_between' => $days,
                    'amount_diff' => number_format($amountDiff, 2),
                ];
            }
        }
    }

    return ['flags' => $flags, 'count' => count($flags), 'invoice_count' => count($allInvoices)];
}

/**
 * Build the payment release decision for one invoice.
 */
function invoicePaymentControls(PDO $pdo, int $invoiceId, bool $persistMatch = false): array
{
    $invoiceStmt = $pdo->prepare(
        'SELECT i.*, po.supplier_name, po.po_no
         FROM invoices i
         LEFT JOIN purchase_orders po ON po.id = i.po_id
         WHERE i.id = ? LIMIT 1'
    );
    $invoiceStmt->execute([$invoiceId]);
    $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        return ['ok' => false, 'error' => 'Fatura bulunamadı.'];
    }

    $match = $persistMatch ? invoiceMatchPersist($pdo, $invoiceId) : invoiceMatchEvaluate($pdo, $invoiceId);
    $duplicates = invoiceDuplicateCheckForInvoice($pdo, $invoiceId);

    $pendingException = null;
    try {
        $stmt = $pdo->prepare(
            "SELECT * FROM invoice_payment_exceptions
             WHERE invoice_id = ? AND status = 'pending'
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$invoiceId]);
        $pendingException = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $pendingException = null;
    }

    $reasons = [];
    if (empty($match['eligible'])) {
        $reasons[] = 'Üç yönlü mutabakat başarısız: ' . (string)($match['status'] ?? 'unmatched');
    }
    if (!empty($duplicates['has_duplicate'])) {
        $reasons[] = 'Mükerrer fatura şüphesi: ' . (int)($duplicates['count'] ?? 0) . ' eşleşme';
    }

    $paymentStatus = strtolower(trim((string)($invoice['payment_status'] ?? 'pending')));
    $alreadyReleased = in_array($paymentStatus, ['released', 'paid'], true);
    $invoiceStatus = strtolower(trim((string)($invoice['status'] ?? '')));
    $isDraftOrCancelled = $invoiceStatus === 'draft' || $invoiceStatus === 'cancelled';

    return [
        'ok' => true,
        'invoice' => $invoice,
        'match' => $match,
        'duplicates' => $duplicates,
        'pending_exception' => $pendingException,
        'already_released' => $alreadyReleased,
        'is_draft_or_cancelled' => $isDraftOrCancelled,
        'needs_exception' => !empty($reasons),
        'reasons' => $reasons,
        'can_release_direct' => !$alreadyReleased && empty($reasons) && !$isDraftOrCancelled,
    ];
}

/**
 * Write the payment release after the checks or an approved exception.
 * When $manageTransaction is false the caller owns the transaction.
 */
function invoiceExecutePaymentRelease(
    PDO $pdo,
    int $invoiceId,
    int $userId,
    string $reason = '',
    ?int $exceptionId = null,
    bool $manageTransaction = true
): array {
    $started = false;
    try {
        if ($manageTransaction) {
            $pdo->beginTransaction();
            $started = true;
        }

        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? FOR UPDATE');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Fatura bulunamadı.'];
        }

        $paymentStatus = strtolower(trim((string)($invoice['payment_status'] ?? 'pending')));
        if (in_array($paymentStatus, ['released', 'paid'], true)) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Fatura ödemesi zaten serbest bırakılmış.'];
        }

        $note = trim($reason);
        if ($note === '') {
            $note = 'Üç yönlü mutabakat ve mükerrer fatura kontrolü geçti.';
        }
        $note = mb_substr($note, 0, 255);

        $pdo->prepare(
            "UPDATE invoices
             SET payment_status = 'released',
                 paid_at = CURDATE(),
                 released_by = ?,
                 released_at = NOW(),
                 release_reason = ?,
                 updated_at = NOW()
             WHERE id = ?"
        )->execute([$userId, $note, $invoiceId]);

        $pdo->prepare(
            "INSERT INTO payments
                (invoice_id, amount, amount_currency, payment_date, payment_method, reference, notes, created_at, updated_at)
             VALUES (?, ?, ?, CURDATE(), 'bank_transfer', ?, ?, NOW(), NOW())"
        )->execute([
            $invoiceId,
            (float)($invoice['total_amount'] ?? 0),
            (string)(($invoice['total_currency'] ?? '') ?: 'TRY'),
            'RELEASE-' . $invoiceId,
            $note,
        ]);

        $pdo->prepare(
            'INSERT INTO invoice_payment_releases (invoice_id, user_id, released_at, reason)
             VALUES (?, ?, NOW(), ?)'
        )->execute([$invoiceId, $userId, mb_substr($note, 0, 100)]);

        if ($started) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[invoice-release] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Ödeme serbest bırakılamadı: ' . $e->getMessage()];
    }

    auditLog('crm.purchase', 'invoices', $invoiceId, 'payment_release', json_encode([
        'invoice_id' => $invoiceId,
        'released_by' => $userId,
        'exception_id' => $exceptionId,
        'reason' => $note,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    if (!function_exists('notify')) {
        require_once __DIR__ . '/notifications.php';
    }
    notify('invoice.paid', [
        'id' => $invoiceId,
        'invoice_no' => (string)($invoice['invoice_no'] ?? ''),
        'recipient_ids' => [$userId],
    ], []);
    if (function_exists('resolveNotifications')) {
        resolveNotifications($pdo, 'invoice', $invoiceId);
    }

    return ['ok' => true, 'released' => true, 'invoice_id' => $invoiceId, 'message' => 'Ödeme serbest bırakıldı.'];
}

/**
 * Try to release payment. Failed checks create/reuse a pending manager exception.
 */
function invoiceReleasePayment(PDO $pdo, int $invoiceId, int $userId, string $role, string $reason = ''): array
{
    $controls = invoicePaymentControls($pdo, $invoiceId, true);
    if (empty($controls['ok'])) {
        return ['ok' => false, 'error' => $controls['error'] ?? 'Fatura bulunamadı.'];
    }
    if ($controls['already_released']) {
        return ['ok' => false, 'error' => 'Fatura ödemesi zaten serbest bırakılmış.'];
    }

    if ($controls['needs_exception']) {
        $pending = $controls['pending_exception'];
        if ($pending) {
            return [
                'ok' => false,
                'requires_approval' => true,
                'exception_id' => (int)$pending['id'],
                'error' => 'Bu fatura için yönetici onayı bekleyen bir istisna talebi zaten var.',
                'reasons' => $controls['reasons'],
            ];
        }

        $reasonText = mb_substr(implode('; ', $controls['reasons']), 0, 255);
        $details = json_encode([
            'reasons' => $controls['reasons'],
            'match_status' => $controls['match']['status'] ?? 'unmatched',
            'match_counts' => $controls['match']['counts'] ?? [],
            'duplicates' => $controls['duplicates']['matches'] ?? [],
            'note' => trim($reason),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $stmt = $pdo->prepare(
            "INSERT INTO invoice_payment_exceptions
                (invoice_id, requested_by, requested_at, reason, three_way_status, duplicate_status, details, status, created_at, updated_at)
             VALUES (?, ?, NOW(), ?, ?, ?, ?, 'pending', NOW(), NOW())"
        );
        $stmt->execute([
            $invoiceId,
            $userId,
            $reasonText,
            (string)($controls['match']['status'] ?? 'unmatched'),
            !empty($controls['duplicates']['has_duplicate']) ? 'duplicate' : 'clear',
            $details,
        ]);
        $exceptionId = (int)$pdo->lastInsertId();

        auditLog('crm.purchase', 'invoices', $invoiceId, 'payment_release_exception_request', json_encode([
            'exception_id' => $exceptionId,
            'reasons' => $controls['reasons'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'ok' => false,
            'requires_approval' => true,
            'exception_id' => $exceptionId,
            'error' => 'Üç yönlü mutabakat veya mükerrer fatura kontrolü geçmedi. Yönetici onayı için istisna talebi oluşturuldu.',
            'reasons' => $controls['reasons'],
        ];
    }

    $ownTransaction = !$pdo->inTransaction();
    return invoiceExecutePaymentRelease($pdo, $invoiceId, $userId, $reason, null, $ownTransaction);
}

/**
 * Manager decision on a pending payment release exception.
 */
function invoiceExceptionReview(PDO $pdo, int $exceptionId, int $managerId, string $role, string $decision, string $note = ''): array
{
    if (!in_array($role, ['admin', 'manager'], true)) {
        return ['ok' => false, 'error' => 'Bu işlem için yönetici veya müdür yetkisi gerekli.'];
    }
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['ok' => false, 'error' => 'Geçersiz karar.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM invoice_payment_exceptions WHERE id = ? LIMIT 1');
    $stmt->execute([$exceptionId]);
    $exception = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$exception) {
        return ['ok' => false, 'error' => 'İstisna talebi bulunamadı.'];
    }
    if (($exception['status'] ?? '') !== 'pending') {
        return ['ok' => false, 'error' => 'Bu istisna talebi zaten sonuçlandırılmış.'];
    }

    $note = mb_substr(trim($note), 0, 500);
    $started = !$pdo->inTransaction();
    try {
        if ($started) {
            $pdo->beginTransaction();
        }

        if ($decision === 'reject') {
            $pdo->prepare(
                "UPDATE invoice_payment_exceptions
                 SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), review_note = ?, updated_at = NOW()
                 WHERE id = ? AND status = 'pending'"
            )->execute([$managerId, $note, $exceptionId]);
            if ($started) {
                $pdo->commit();
            }
            auditLog('crm.purchase', 'invoices', (int)$exception['invoice_id'], 'payment_release_exception_reject', json_encode([
                'exception_id' => $exceptionId,
                'reviewed_by' => $managerId,
                'note' => $note,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return ['ok' => true, 'status' => 'rejected', 'invoice_id' => (int)$exception['invoice_id'], 'message' => 'İstisna talebi reddedildi.'];
        }

        $pdo->prepare(
            "UPDATE invoice_payment_exceptions
             SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ?, updated_at = NOW()
             WHERE id = ? AND status = 'pending'"
        )->execute([$managerId, $note, $exceptionId]);

        $releaseReason = 'Yönetici istisna onayı #' . $exceptionId . ($note !== '' ? ': ' . $note : '');
        $release = invoiceExecutePaymentRelease($pdo, (int)$exception['invoice_id'], $managerId, $releaseReason, $exceptionId, false);
        if (empty($release['ok'])) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $release;
        }

        if ($started) {
            $pdo->commit();
        }
        auditLog('crm.purchase', 'invoices', (int)$exception['invoice_id'], 'payment_release_exception_approve', json_encode([
            'exception_id' => $exceptionId,
            'reviewed_by' => $managerId,
            'note' => $note,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['ok' => true, 'status' => 'approved', 'released' => true, 'invoice_id' => (int)$exception['invoice_id'], 'message' => 'İstisna onaylandı ve ödeme serbest bırakıldı.'];
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[invoice-release] exception review: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'İstisna işlemi tamamlanamadı: ' . $e->getMessage()];
    }
}
