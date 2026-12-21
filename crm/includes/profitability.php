<?php
/**
 * Proars CRM - Müşteri kârlılığı veri katmanı
 *
 * Yeni tablo eklemeden, mevcut kayıtlardan müşteri başına net kâr üretir:
 *   Gelir   : fatura → sipariş → onaylı teklif (müşteride bulunan ilk kaynak)
 *   Maliyet : müşteriye bağlı satın alma siparişleri (KDV hariç tutar)
 *   Destek  : müşteri projelerine girilen süre × saat ücreti + çağrı başına sabit maliyet
 *   Risk    : vadesi geçen alacak × yaş katsayısı (tahsil edilememe karşılığı)
 *
 * Net kâr = Gelir − Maliyet − Destek − Risk karşılığı
 *
 * Tüm tutarlar KDV hariç ve temel para biriminde kabul edilir; faturalar
 * exchange_rate ile çevrilir, tekliflerde unit_price_base kullanılır.
 */

/**
 * Çağrı başına destek maliyeti (TL). Süre kaydı olmayan destek işlerinin
 * maliyetini temsil eder; tek varsayım noktası burasıdır.
 */
function profitTicketCost(): float
{
    return 150.0;
}

/**
 * Vadesi geçen alacak için yaş bazlı karşılık oranı.
 */
function profitRiskRate(int $daysOverdue): float
{
    if ($daysOverdue <= 0) {
        return 0.00;
    }
    if ($daysOverdue <= 30) {
        return 0.05;
    }
    if ($daysOverdue <= 60) {
        return 0.15;
    }
    if ($daysOverdue <= 90) {
        return 0.25;
    }

    return 0.40;
}

/**
 * Tarih aralığı: geçersiz/boş girişte yıl başı – bugün. Ters aralık düzeltilir.
 *
 * @return array{0: string, 1: string}
 */
function profitDateRange(array $get): array
{
    $valid = static function ($value): ?string {
        $value = trim((string)$value);
        $date = DateTime::createFromFormat('Y-m-d', $value);

        return ($date && $date->format('Y-m-d') === $value) ? $value : null;
    };

    $from = $valid($get['date_from'] ?? '') ?? date('Y-01-01');
    $to = $valid($get['date_to'] ?? '') ?? date('Y-m-d');

    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }

    return [$from, $to];
}

/**
 * Müşteri başına kârlılık satırlarını üretir.
 *
 * @return array{rows: array<int,array>, totals: array, from: string, to: string}
 */
function customerProfitability(PDO $pdo, string $from, string $to): array
{
    $grouped = static function (string $sql, array $params) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    // --- Gelir kaynakları -------------------------------------------------
    $invoiced = [];
    foreach ($grouped("SELECT customer_id, SUM(total_amount * COALESCE(NULLIF(exchange_rate, 0), 1)) AS amount
                       FROM invoices
                       WHERE customer_id IS NOT NULL AND status <> 'cancelled' AND issue_date BETWEEN ? AND ?
                       GROUP BY customer_id", [$from, $to]) as $row) {
        $invoiced[(int)$row['customer_id']] = (float)$row['amount'];
    }

    $ordered = [];
    foreach ($grouped("SELECT o.customer_id, SUM(oi.line_total_base) AS amount
                       FROM orders o
                       JOIN order_items oi ON oi.order_id = o.id
                       WHERE o.customer_id IS NOT NULL AND o.deleted_at IS NULL AND o.order_date BETWEEN ? AND ?
                       GROUP BY o.customer_id", [$from, $to]) as $row) {
        $ordered[(int)$row['customer_id']] = (float)$row['amount'];
    }

    $quoted = [];
    foreach ($grouped("SELECT q.customer_id, SUM(qi.unit_price_base * qi.quantity) AS amount
                       FROM quotes q
                       JOIN quote_items qi ON qi.quote_id = q.id
                       WHERE q.customer_id IS NOT NULL AND q.status = 'approved' AND q.deleted_at IS NULL AND q.quote_date BETWEEN ? AND ?
                       GROUP BY q.customer_id", [$from, $to]) as $row) {
        $quoted[(int)$row['customer_id']] = (float)$row['amount'];
    }

    // --- Maliyet ve destek ------------------------------------------------
    $purchaseCost = [];
    foreach ($grouped("SELECT customer_id, SUM(total_amount) AS amount, COUNT(*) AS cnt
                       FROM purchase_orders
                       WHERE customer_id IS NOT NULL AND status <> 'cancelled' AND deleted_at IS NULL AND order_date BETWEEN ? AND ?
                       GROUP BY customer_id", [$from, $to]) as $row) {
        $purchaseCost[(int)$row['customer_id']] = ['amount' => (float)$row['amount'], 'count' => (int)$row['cnt']];
    }

    $labourCost = [];
    foreach ($grouped("SELECT p.customer_id, SUM(t.hours * t.rate) AS amount, SUM(t.hours) AS hours
                       FROM time_entries t
                       JOIN projects p ON p.id = t.project_id
                       WHERE p.customer_id IS NOT NULL AND t.date BETWEEN ? AND ?
                       GROUP BY p.customer_id", [$from, $to]) as $row) {
        $labourCost[(int)$row['customer_id']] = ['amount' => (float)$row['amount'], 'hours' => (float)$row['hours']];
    }

    $tickets = [];
    foreach ($grouped("SELECT customer_id, COUNT(*) AS cnt
                       FROM tickets
                       WHERE customer_id IS NOT NULL AND deleted_at IS NULL AND created_at BETWEEN ? AND ?
                       GROUP BY customer_id", [$from . ' 00:00:00', $to . ' 23:59:59']) as $row) {
        $tickets[(int)$row['customer_id']] = (int)$row['cnt'];
    }

    // --- Kredi riski: fatura bazında kalan bakiye ve gecikme ---------------
    $risk = [];
    $stmt = $pdo->prepare("SELECT i.id, i.customer_id, i.due_date,
                                  i.total_amount * COALESCE(NULLIF(i.exchange_rate, 0), 1) AS base_total,
                                  (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.invoice_id = i.id) AS paid
                           FROM invoices i
                           WHERE i.customer_id IS NOT NULL AND i.status <> 'cancelled' AND i.issue_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    $today = new DateTimeImmutable(date('Y-m-d'));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $inv) {
        $outstanding = (float)$inv['base_total'] - (float)$inv['paid'];
        if ($outstanding <= 0.0) {
            continue;
        }
        $due = $inv['due_date'] ? new DateTimeImmutable($inv['due_date']) : null;
        $days = ($due !== null && $due < $today) ? (int)$due->diff($today)->days : 0;
        $customerId = (int)$inv['customer_id'];
        $risk[$customerId] ??= ['outstanding' => 0.0, 'provision' => 0.0];
        $risk[$customerId]['outstanding'] += $outstanding;
        $risk[$customerId]['provision'] += $outstanding * profitRiskRate($days);
    }

    // --- Müşterilere birleştir --------------------------------------------
    $customers = $pdo->query("SELECT * FROM customers WHERE deleted_at IS NULL ORDER BY company_name, first_name")->fetchAll();

    $rows = [];
    $totals = ['revenue' => 0.0, 'cogs' => 0.0, 'support' => 0.0, 'risk' => 0.0, 'net' => 0.0,
               'outstanding' => 0.0, 'hours' => 0.0, 'tickets' => 0, 'customers' => 0];

    foreach ($customers as $customer) {
        $id = (int)$customer['id'];

        if (isset($invoiced[$id])) {
            $revenue = $invoiced[$id];
            $source = 'Fatura';
        } elseif (isset($ordered[$id])) {
            $revenue = $ordered[$id];
            $source = 'Sipariş';
        } elseif (isset($quoted[$id])) {
            $revenue = $quoted[$id];
            $source = 'Onaylı teklif';
        } else {
            $revenue = 0.0;
            $source = '-';
        }

        $cogs = $purchaseCost[$id]['amount'] ?? 0.0;
        $hours = $labourCost[$id]['hours'] ?? 0.0;
        $ticketCount = $tickets[$id] ?? 0;
        $support = ($labourCost[$id]['amount'] ?? 0.0) + $ticketCount * profitTicketCost();
        $provision = $risk[$id]['provision'] ?? 0.0;
        $outstanding = $risk[$id]['outstanding'] ?? 0.0;

        $hasActivity = $revenue > 0.0 || $cogs > 0.0 || $support > 0.0 || $provision > 0.0;
        if (!$hasActivity && !(int)$customer['is_active']) {
            continue;
        }

        $net = $revenue - $cogs - $support - $provision;

        $rows[] = [
            'id'          => $id,
            'customer'    => $customer,
            'revenue'     => $revenue,
            'source'      => $source,
            'cogs'        => $cogs,
            'po_count'    => $purchaseCost[$id]['count'] ?? 0,
            'support'     => $support,
            'hours'       => $hours,
            'tickets'     => $ticketCount,
            'provision'   => $provision,
            'outstanding' => $outstanding,
            'net'         => $net,
            'margin'      => $revenue > 0.0 ? $net / $revenue * 100 : null,
        ];

        if ($hasActivity) {
            $totals['customers']++;
            $totals['revenue'] += $revenue;
            $totals['cogs'] += $cogs;
            $totals['support'] += $support;
            $totals['risk'] += $provision;
            $totals['net'] += $net;
            $totals['outstanding'] += $outstanding;
            $totals['hours'] += $hours;
            $totals['tickets'] += $ticketCount;
        }
    }

    usort($rows, static fn(array $a, array $b): int => $b['net'] <=> $a['net']);

    $totals['margin'] = $totals['revenue'] > 0.0 ? $totals['net'] / $totals['revenue'] * 100 : null;

    return ['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to];
}
