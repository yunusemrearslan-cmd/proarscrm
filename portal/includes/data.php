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
            FROM orders WHERE customer_id = ? AND deleted_at IS NULL";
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
 * Sipariş işlem kataloğu: portalda yapılabilecek durum geçişleri
 * @return array<string, array{capability: string, from: string[], to: string, label: string, class: string, confirm: string}>
 */
function portalOrderActionMeta(): array
{
    return [
        'approve' => [
            'capability' => 'approve',
            'from'       => ['pending'],
            'to'         => 'confirmed',
            'label'      => 'Onayla',
            'class'      => 'btn-outline-success',
            'confirm'    => '',
        ],
        'deliver' => [
            'capability' => 'update',
            'from'       => ['shipped'],
            'to'         => 'delivered',
            'label'      => 'Teslim aldım',
            'class'      => 'btn-outline-primary',
            'confirm'    => '',
        ],
        'cancel' => [
            'capability' => 'manage',
            'from'       => ['pending', 'confirmed'],
            'to'         => 'cancelled',
            'label'      => 'İptal et',
            'class'      => 'btn-outline-danger',
            'confirm'    => 'Sipariş iptal edilsin mi?',
        ],
    ];
}

/**
 * Müşterinin tek bir siparişi (silinmişler hariç)
 */
function portalOrder(PDO $pdo, int $orderId, int $customerId): ?array
{
    $stmt = $pdo->prepare("SELECT id, order_no, status
                           FROM orders
                           WHERE id = ? AND customer_id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$orderId, $customerId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Sipariş satırı için yetkili ve duruma uygun işlem düğmeleri
 * @param array<string, mixed> $order
 * @param array<string, bool> $capabilities approve/update/manage yetkileri
 */
function portalOrderActionButtons(array $order, array $capabilities): string
{
    $orderId = (int)($order['id'] ?? 0);
    $status = (string)($order['status'] ?? '');
    if ($orderId <= 0) {
        return '';
    }

    $forms = [];
    foreach (portalOrderActionMeta() as $action => $meta) {
        if (!($capabilities[$meta['capability']] ?? false) || !in_array($status, $meta['from'], true)) {
            continue;
        }
        $confirm = $meta['confirm'] !== ''
            ? ' onsubmit="return confirm(\'' . e((string)$meta['confirm']) . '\')"'
            : '';
        $forms[] = '<form method="POST" action="orders.php" class="d-inline"' . $confirm . '>'
            . csrfField()
            . '<input type="hidden" name="order_id" value="' . $orderId . '">'
            . '<input type="hidden" name="order_action" value="' . e($action) . '">'
            . '<button type="submit" class="btn btn-sm ' . e($meta['class']) . '">' . e($meta['label']) . '</button>'
            . '</form>';
    }

    if (!$forms) {
        return '';
    }

    return '<div class="portal-order-actions">' . implode('', $forms) . '</div>';
}

/**
 * Müşterinin ticket'ları (durum ve tarih filtresiyle)
 */
function portalTicketList(PDO $pdo, int $customerId, string $status = '', string $dateFrom = '', string $dateTo = ''): array
{
    // Ensure MySQL session timezone matches PHP default timezone for date comparisons.
    try {
        $tz = date_default_timezone_get();
        $dt = new DateTime('now', new DateTimeZone($tz));
        $offset = $dt->format('P');
        $pdo->exec("SET SESSION time_zone = '" . $offset . "'");
    } catch (Throwable $e) {
        error_log('portalTicketList timezone sync failed: ' . $e->getMessage());
    }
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
        (SELECT COUNT(*) FROM orders WHERE customer_id = ? AND deleted_at IS NULL) AS orders,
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
