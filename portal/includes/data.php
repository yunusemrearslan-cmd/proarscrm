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
 * Portalda modül yetkisi kontrolü
 *
 * Kullanıcının rolüne göre modül erişim yetkisini kontrol eder. * @param string $moduleKey Modül anahtarı (dashboard, quotes, orders, tickets, contracts) * @param string $capabilityKey Yetki anahtarı (view, create, update, manage) * @return bool Kullanıcının yetkisi varsa true, yoksa false */
function portalCan(string $moduleKey, string $capabilityKey): bool{
    $user = portalUser();
    if (!$user) {
        return false;
    }

    $roleKey = (string)($user['role'] ?? 'user');
    $pdo = getDBConnection();

    $perms = portalRolePermissions($pdo, $roleKey);
    return $perms[$moduleKey][$capabilityKey] ?? false;
}

/**
 * Portal yetki kontrolü — yetkisiz ise 403 döner ve çıkış yapar
 *
 * @param string $moduleKey Modül anahtarı
 * @param string $capabilityKey Yetki anahtarı
 * @return array Oturumdaki portal kullanıcı bilgileri
 */
function portalRequireAccess(string $moduleKey, string $capabilityKey): array
{
    $user = portalUser();
    if (!$user) {
        redirect('index.php');
    }

    if (!portalCan($moduleKey, $capabilityKey)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Yetkisiz Erişim | Proars Portal</title></head>'
            . '<body class="bg-light"><div class="container py-5"><div class="card shadow-sm"><div class="card-body p-4">'
            . '<h1 class="h4 text-danger"><i class="bi bi-shield-lock me-2"></i>Yetkisiz Erişim</h1>'
            . '<p class="mb-3">Bu işlem için yetkiniz bulunmuyor.</p>'
            . '<a class="btn btn-primary" href="dashboard.php">Panele Dön</a>'
            . '</div></div></div></body></html>';
        exit;
    }

    return $user;
}

/**
 * Müşterinin siparişleri
 */
function portalOrderList(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare("SELECT id, order_no, status, total_amount, total_currency, order_date, due_date
                           FROM orders
                           WHERE customer_id = ?
                           ORDER BY order_date DESC, id DESC");
    $stmt->execute([$customerId]);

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
