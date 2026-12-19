<?php
/**
 * Proars CRM - Portal veri erişimi
 *
 * Tüm sorgular oturumdaki customer_id ile sınırlanır; portal kullanıcısı
 * başka müşterinin kaydını hiçbir koşulda okuyamaz.
 */

/**
 * Müşterinin teklifleri (taslak yok)
 */
function portalQuoteList(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare("SELECT id, quote_no, quote_date, validity_date, status, grand_total, currency
                           FROM quotes
                           WHERE customer_id = ? AND deleted_at IS NULL
                           ORDER BY quote_date DESC, id DESC");
    $stmt->execute([$customerId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Teklif detayı + kalemleri (yalnızca müşterinin kendi teklifi)
 */
function portalQuote(PDO $pdo, int $quoteId, int $customerId): ?array
{
    $stmt = $pdo->prepare("SELECT id, quote_no, quote_date, validity_date, status, subtotal, total_vat, grand_total,
                                  currency, second_currency, grand_total_second, exchange_rate, show_dual
                           FROM quotes
                           WHERE id = ? AND customer_id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$quoteId, $customerId]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quote) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT product_name, quantity, unit_price, vat_rate, line_subtotal, line_vat, line_total
                           FROM quote_items WHERE quote_id = ? ORDER BY id");
    $stmt->execute([$quoteId]);
    $quote['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return $quote;
}

/**
 * Müşterinin siparişleri (durum ve arama filtresiyle)
 */
function portalOrderList(PDO $pdo, int $customerId, string $status = '', string $search = ''): array
{
    $sql = "SELECT id, order_no, status, total_amount, total_currency, order_date, due_date
            FROM orders WHERE customer_id = ?";
    $params = [$customerId];
    $status = trim($status);
    if ($status !== '') {
        $sql .= ' AND status = ?';
        $params[] = $status;
    }
    $search = trim($search);
    if ($search !== '') {
        $sql .= ' AND order_no LIKE ?';
        $params[] = '%' . $search . '%';
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY order_date DESC, id DESC');
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Müşterinin ticket'ları (durum ve tarih filtresiyle)
 */
function portalTicketList(PDO $pdo, int $customerId, string $status = '', string $dateFrom = '', string $dateTo = ''): array
{
    $sql = "SELECT t.id, t.ticket_no, t.subject, t.status, t.created_at, u.full_name AS assignee
            FROM tickets t
            LEFT JOIN users u ON u.id = t.assigned_user_id
            WHERE t.customer_id = ?";
    $params = [$customerId];
    $status = trim($status);
    if ($status !== '') {
        $sql .= ' AND t.status = ?';
        $params[] = $status;
    }
    $dateFrom = trim($dateFrom);
    if ($dateFrom !== '') {
        $sql .= ' AND DATE(t.created_at) >= ?';
        $params[] = $dateFrom;
    }
    $dateTo = trim($dateTo);
    if ($dateTo !== '') {
        $sql .= ' AND DATE(t.created_at) <= ?';
        $params[] = $dateTo;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY t.created_at DESC, t.id DESC');
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Müşterinin sözleşmeleri
 */
function portalContractList(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare("SELECT id, contract_no, title, contract_type, start_date, end_date, amount, currency, status
                           FROM contracts
                           WHERE customer_id = ?
                           ORDER BY end_date ASC");
    $stmt->execute([$customerId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Panel özeti: açık teklif, sipariş, yürürlükteki sözleşme, yenileme yakın
 */
function portalSummary(PDO $pdo, int $customerId): array
{
    $warn = contractWarningDays();

    $stmt = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM quotes WHERE customer_id = ? AND status = 'pending') AS open_quotes,
        (SELECT COUNT(*) FROM quotes WHERE customer_id = ? AND status = 'approved') AS approved_quotes,
        (SELECT COUNT(*) FROM orders WHERE customer_id = ?) AS orders,
        (SELECT COUNT(*) FROM contracts WHERE customer_id = ? AND status = 'active') AS active_contracts");
    $stmt->execute([$customerId, $customerId, $customerId, $customerId]);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $contracts = portalContractList($pdo, $customerId);
    $expiring = 0;
    $nextEnd = null;
    foreach ($contracts as $contract) {
        $status = contractStatus($contract, $warn);
        if ($status['key'] === 'expiring') {
            $expiring++;
        }
        if ($status['key'] !== 'cancelled' && ($nextEnd === null || $contract['end_date'] < $nextEnd)) {
            $nextEnd = $contract['end_date'];
        }
    }

    return [
        'open_quotes'      => (int)($summary['open_quotes'] ?? 0),
        'approved_quotes'  => (int)($summary['approved_quotes'] ?? 0),
        'orders'           => (int)($summary['orders'] ?? 0),
        'active_contracts' => (int)($summary['active_contracts'] ?? 0),
        'expiring_contracts' => $expiring,
        'next_contract_end'  => $nextEnd,
    ];
}

/**
 * Teklif durum rozeti (sipariş durumları için orderStatusLabel/Badge kullanılır)
 */
function portalQuoteStatus(string $status): array
{
    $map = [
        'pending'   => ['Onay bekliyor', 'warning text-dark'],
        'approved'  => ['Onaylandı', 'success'],
        'rejected'  => ['Reddedildi', 'danger'],
        'cancelled' => ['İptal', 'secondary'],
    ];

    return $map[$status] ?? [$status !== '' ? ucfirst($status) : '-', 'secondary'];
}

/**
 * Portalda rol bazlı izin matrisi
 *
 * @param PDO $pdo
 * @param string $roleKey
 * @return array<string, array<string, bool>>
 */
function portalRolePermissions(PDO $pdo, string $roleKey): array
{
    $cache = &$GLOBALS['__portal_role_permission_cache'];
    if (!is_array($cache)) {
        $cache = [];
    }
    $cacheKey = spl_object_id($pdo) . ':' . $roleKey;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $perms = portalDefaultRolePermissions();

    try {
        $stmt = $pdo->prepare("SELECT module_key, capability_key, allowed FROM portal_role_capabilities WHERE role_key = ?");
        $stmt->execute([$roleKey]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $moduleKey = (string)$row['module_key'];
            $capability = (string)$row['capability_key'];
            if (isset($perms[$moduleKey][$capability])) {
                $perms[$moduleKey][$capability] = (int)$row['allowed'] === 1;
            }
        }
    } catch (Throwable $e) {
        // Tablo yoksa varsayılanlarla devam et
    }

    // Panel görüntüleme her rolde zorunludur (giriş sonrası kilitlenmeyi önler)
    $perms['dashboard']['view'] = true;

    return $cache[$cacheKey] = $perms;
}
