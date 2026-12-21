<?php
if (defined('INCLUDES_PATH')) { @require_once INCLUDES_PATH . 'audit.php'; }
/**
 * Purchase save helpers.
 *
 * Loaded before save.php dispatch. Keeping the item ID on an edit prevents
 * invoice_items.po_item_id from being nulled by the ON DELETE SET NULL FK.
 */

if (!function_exists('purchaseParseItems')) {
    function purchaseParseItems($items, string $currency = 'TRY'): array
    {
        $rows = [];
        $totalAmount = 0.0;
        $totalVat = 0.0;
        $grandTotal = 0.0;

        foreach ((array)$items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $quantity = (float)($item['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $productId = (int)($item['product_id'] ?? 0);
            $productName = trim((string)($item['product_name'] ?? ''));
            $stockCode = trim((string)($item['stock_code'] ?? ''));
            if ($productName === '') {
                $productName = $stockCode !== '' ? $stockCode : 'Ürün';
            }

            $unitPrice = (float)($item['unit_price'] ?? 0);
            $discountRate = (float)($item['discount_rate'] ?? 0);
            $vatRate = (float)($item['vat_rate'] ?? 0);
            $rowCurrency = strtoupper(trim((string)($item['currency'] ?? $currency))) ?: $currency;

            $gross = $unitPrice * $quantity;
            $discountAmount = round($gross * ($discountRate / 100), 2);
            $lineSubtotal = round($gross - $discountAmount, 2);
            $lineVat = round($lineSubtotal * ($vatRate / 100), 2);
            $lineTotal = round($lineSubtotal + $lineVat, 2);

            $rows[] = [
                'id'              => (int)($item['item_id'] ?? 0),
                'product_id'      => $productId > 0 ? $productId : null,
                'product_name'    => $productName,
                'stock_code'      => $stockCode !== '' ? $stockCode : null,
                'quantity'        => $quantity,
                'unit_price'      => $unitPrice,
                'currency'        => $rowCurrency,
                'discount_rate'   => $discountRate,
                'discount_amount' => $discountAmount,
                'vat_rate'        => $vatRate,
                'line_subtotal'   => $lineSubtotal,
                'line_vat'        => $lineVat,
                'line_total'      => $lineTotal,
                'sort_order'      => (int)($item['sort_order'] ?? $index),
            ];

            $totalAmount += $lineSubtotal;
            $totalVat += $lineVat;
            $grandTotal += $lineTotal;
        }

        return [
            'rows'          => $rows,
            'total_amount'  => round($totalAmount, 2),
            'total_vat'     => round($totalVat, 2),
            'grand_total'   => round($grandTotal, 2),
        ];
    }
}

if (!function_exists('purchaseInsertItems')) {
    function purchaseInsertItems(PDO $pdo, int $poId, array $rows): void
    {
        $stmt = $pdo->prepare(
            "INSERT INTO purchase_order_items
                (po_id, product_id, product_name, stock_code, quantity, received_quantity,
                 unit_price, currency, discount_rate, discount_amount, vat_rate,
                 line_subtotal, line_vat, line_total, sort_order)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach ($rows as $row) {
            $stmt->execute([
                $poId,
                $row['product_id'] ?? null,
                (string)($row['product_name'] ?? ''),
                $row['stock_code'] ?? null,
                (float)($row['quantity'] ?? 0),
                (float)($row['unit_price'] ?? 0),
                (string)($row['currency'] ?? 'TRY'),
                (float)($row['discount_rate'] ?? 0),
                (float)($row['discount_amount'] ?? 0),
                (float)($row['vat_rate'] ?? 0),
                (float)($row['line_subtotal'] ?? 0),
                (float)($row['line_vat'] ?? 0),
                (float)($row['line_total'] ?? 0),
                (int)($row['sort_order'] ?? 0),
            ]);
        }
    }
}

/**
 * Edit sırasında satırları silip yeniden yaratmak yerine mevcut satırları
 * günceller. Böylece invoice_items.po_item_id bağı korunur. Faturası bağlı
 * bir satırın silinmesi engellenir; aksi halde eşleşme zinciri kopar.
 */
if (!function_exists('purchaseSyncItems')) {
    function purchaseSyncItems(PDO $pdo, int $poId, array $rows): void
    {
        $existingStmt = $pdo->prepare(
            'SELECT id, sort_order FROM purchase_order_items WHERE po_id = ? ORDER BY sort_order ASC, id ASC'
        );
        $existingStmt->execute([$poId]);
        $existingRows = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
        $existingIds = [];
        $existingBySort = [];
        foreach ($existingRows as $existingRow) {
            $existingId = (int)$existingRow['id'];
            $existingIds[$existingId] = true;
            $sortKey = (int)$existingRow['sort_order'];
            if (!isset($existingBySort[$sortKey])) {
                $existingBySort[$sortKey] = $existingId;
            }
        }

        // Eski form sürümleri item_id göndermiyorsa, sıra numarasıyla eşleştir.
        $hasSubmittedId = false;
        foreach ($rows as $row) {
            if ((int)($row['id'] ?? 0) > 0) {
                $hasSubmittedId = true;
                break;
            }
        }
        if (!$hasSubmittedId && $existingIds) {
            $claimed = [];
            foreach ($rows as &$row) {
                $sortKey = (int)($row['sort_order'] ?? 0);
                $candidate = $existingBySort[$sortKey] ?? 0;
                if ($candidate > 0 && !isset($claimed[$candidate])) {
                    $row['id'] = $candidate;
                    $claimed[$candidate] = true;
                }
            }
            unset($row);
        }

        $keptIds = [];
        foreach ($rows as $row) {
            $rowId = (int)($row['id'] ?? 0);
            if ($rowId > 0 && !isset($existingIds[$rowId])) {
                throw new RuntimeException('Satın talep satırı bu siparişe ait değil. Sayfayı yenileyip tekrar deneyin.');
            }
            if ($rowId > 0 && isset($keptIds[$rowId])) {
                throw new RuntimeException('Aynı satın talep satırı birden fazla kez gönderildi.');
            }
            if ($rowId > 0) {
                $keptIds[$rowId] = true;
            }
        }

        $removedIds = array_values(array_diff(array_keys($existingIds), array_keys($keptIds)));
        if ($removedIds) {
            $in = implode(', ', array_fill(0, count($removedIds), '?'));
            $linkedStmt = $pdo->prepare(
                "SELECT DISTINCT po_item_id FROM invoice_items WHERE po_item_id IN ($in)"
            );
            $linkedStmt->execute($removedIds);
            $linkedIds = array_map('intval', $linkedStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($linkedIds) {
                throw new RuntimeException('Fatura ile eşleşmiş satın talep satırı silinemez. Önce fatura eşleşmesini kaldırın.');
            }
        }

        $updateStmt = $pdo->prepare(
            "UPDATE purchase_order_items
                SET product_id = ?, product_name = ?, stock_code = ?, quantity = ?,
                    unit_price = ?, currency = ?, discount_rate = ?, discount_amount = ?,
                    vat_rate = ?, line_subtotal = ?, line_vat = ?, line_total = ?,
                    sort_order = ?
              WHERE id = ? AND po_id = ?"
        );
        $newRows = [];
        foreach ($rows as $row) {
            $rowId = (int)($row['id'] ?? 0);
            if ($rowId <= 0) {
                $newRows[] = $row;
                continue;
            }

            // received_quantity bilerek korunur: kısmi teslim geçmişi kaybolmaz.
            $updateStmt->execute([
                $row['product_id'] ?? null,
                (string)($row['product_name'] ?? ''),
                $row['stock_code'] ?? null,
                (float)($row['quantity'] ?? 0),
                (float)($row['unit_price'] ?? 0),
                (string)($row['currency'] ?? 'TRY'),
                (float)($row['discount_rate'] ?? 0),
                (float)($row['discount_amount'] ?? 0),
                (float)($row['vat_rate'] ?? 0),
                (float)($row['line_subtotal'] ?? 0),
                (float)($row['line_vat'] ?? 0),
                (float)($row['line_total'] ?? 0),
                (int)($row['sort_order'] ?? 0),
                $rowId,
                $poId,
            ]);
        }

        if ($newRows) {
            purchaseInsertItems($pdo, $poId, $newRows);
        }

        if ($removedIds) {
            $in = implode(', ', array_fill(0, count($removedIds), '?'));
            $deleteStmt = $pdo->prepare(
                "DELETE FROM purchase_order_items WHERE po_id = ? AND id IN ($in)"
            );
            $deleteStmt->execute([$poId, ...$removedIds]);
            foreach ($removedIds as $rid) {
                auditLog('crm.purchase', 'purchase_order_items', (int)$rid, 'delete', ['po_id' => $poId]);
            }
        }
    }
}

if (!function_exists('purchaseSupplierName')) {
    function purchaseSupplierName(PDO $pdo, int $supplierId, int $customerId): string
    {
        $id = $supplierId > 0 ? $supplierId : $customerId;
        if ($id <= 0) {
            return 'Bilinmiyor';
        }
        $stmt = $pdo->prepare('SELECT company_name, first_name, last_name FROM customers WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return 'Bilinmiyor';
        }
        $name = trim((string)($row['company_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
        }
        return $name !== '' ? $name : 'Bilinmiyor';
    }
}
