<?php
/**
 * Proars CRM + IT SM - Rapor veri katmanı
 *
 * Rapor ekranları (crm/reports.php, itsm/reports.php) ve PDF/Excel
 * dışa aktarımları aynı sorguları buradan kullanır; böylece ekranda
 * görünen sayılar ile indirilen dosya birebir aynıdır.
 */

/**
 * GET parametrelerinden tarih/müşteri/kullanıcı filtrelerini üretir.
 */
function reportFilters(array $get): array
{
    $from = $get['from'] ?? date('Y-m-d', strtotime('-30 days'));
    $to = $get['to'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from)) {
        $from = date('Y-m-d', strtotime('-30 days'));
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to)) {
        $to = date('Y-m-d');
    }
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }

    return [
        'from' => $from,
        'to' => $to,
        'customer' => (int)($get['customer'] ?? 0),
        'user' => (int)($get['user'] ?? 0),
        'from_dt' => $from . ' 00:00:00',
        'to_dt' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00',
    ];
}

/**
 * Filtreleri query string olarak döndürür (sayfa linkleri / dışa aktarma).
 */
function reportFilterQuery(array $f): string
{
    return http_build_query([
        'from' => $f['from'],
        'to' => $f['to'],
        'customer' => $f['customer'],
        'user' => $f['user'],
    ]);
}

/**
 * Filtre özeti: "01.11.2026 – 30.11.2026 · Müşteri: X · Kullanıcı: Y"
 */
function reportFilterSummary(PDO $pdo, array $f): string
{
    $parts = [date('d.m.Y', strtotime($f['from'])) . ' – ' . date('d.m.Y', strtotime($f['to']))];

    if ($f['customer'] > 0) {
        $stmt = $pdo->prepare("SELECT customer_type, company_name, first_name, last_name FROM customers WHERE id = ?");
        $stmt->execute([$f['customer']]);
        $c = $stmt->fetch();
        $parts[] = 'Müşteri: ' . ($c ? reportCustomerLabel($c) : '#' . $f['customer']);
    } else {
        $parts[] = 'Müşteri: tümü';
    }

    if ($f['user'] > 0) {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
        $stmt->execute([$f['user']]);
        $parts[] = 'Kullanıcı: ' . ($stmt->fetchColumn() ?: '#' . $f['user']);
    } else {
        $parts[] = 'Kullanıcı: tümü';
    }

    return implode(' · ', $parts);
}

function reportCustomerLabel(array $row): string
{
    if (($row['customer_type'] ?? '') === 'company' && !empty($row['company_name'])) {
        return $row['company_name'];
    }
    $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));

    return $name !== '' ? $name : ($row['company_name'] ?? '');
}

function reportTicketStatusLabels(): array
{
    return [
        'new' => 'Yeni', 'assigned' => 'Atandı', 'in_progress' => 'İşlemde',
        'waiting_customer' => 'Müşteri Bekleniyor', 'waiting_vendor' => 'Tedarikçi Bekleniyor',
        'resolved' => 'Çözüldü', 'closed' => 'Kapatıldı', 'cancelled' => 'İptal',
    ];
}

function reportTicketPriorityLabels(): array
{
    return ['low' => 'Düşük', 'normal' => 'Normal', 'high' => 'Yüksek', 'critical' => 'Kritik'];
}

function reportTicketChannelLabels(): array
{
    return ['phone' => 'Telefon', 'email' => 'E-posta', 'portal' => 'Portal', 'whatsapp' => 'WhatsApp', 'onsite' => 'Yerinde'];
}

/**
 * Filtre uygulanan çağrı/listeler verilerini getirir.
 * @return array ['headers'=>..., 'rows'=>[...]]
 */
function buildCallDetailData(PDO $pdo, array $f): array
{
    $where = ["t.created_at >= ?", "t.created_at < ?"];
    $params = [$f['from_dt'], $f['to_dt']];
    if ($f['customer'] > 0) {
        $where[] = 't.customer_id = ?';
        $params[] = $f['customer'];
    }
    if ($f['user'] > 0) {
        $where[] = 't.assigned_user_id = ?';
        $params[] = $f['user'];
    }
    $whereSql = implode(' AND ', $where);

    $rows = [];
    try {
        $stmt = $pdo->prepare("SELECT t.id, t.ticket_no, c.customer_type, CONCAT_WS(' ', c.first_name, c.last_name, c.company_name) as customer_name, t.subject, t.priority, t.status, u.full_name as assignee_name, t.created_at, t.resolved_at FROM tickets t LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN users u ON u.id = t.assigned_user_id WHERE $whereSql ORDER BY t.created_at DESC LIMIT 50");
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        // Rapor verisi eksik olsa da sayfa açılsın
    }

    return [
        'headers' => ['Çağrı No', 'Müşteri', 'Konu', 'Öncelik', 'Durum', 'Atanan Kişi', 'Açılış Tarihi', 'Çözüm Tarihi'],
        'rows' => array_map(function($r) {
            return [
                $r['ticket_no'] ?? '',
                $r['customer_name'] ?: ($r['customer_type'] === 'corporate' ? '' : $r['customer_name']),
                $r['subject'] ?: '—',
                reportTicketPriorityLabels()[$r['priority']] ?? $r['priority'],
                reportTicketStatusLabels()[$r['status']] ?? $r['status'],
                $r['assignee_name'] ?: '—',
                $r['created_at'] ? formatDate($r['created_at']) : '—',
                $r['resolved_at'] ? formatDate($r['resolved_at']) : '—',
            ];
        }, $rows),
    ];
}

/**
 * CRM tarafı: teklif göstergeleri, para birimi hacmi, aylık trend,
 * müşteri/kullanıcı bazlı teklifler ve portföy sayıları.
 */
function buildCrmReportData(PDO $pdo, array $f): array
{
    $data = [
        'customers' => $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll(),
        'users' => $pdo->query("SELECT id, full_name FROM users ORDER BY full_name")->fetchAll(),
        'quoteStats' => ['cnt' => 0, 'approved' => 0],
        'quoteCurrencies' => [],
        'topCustomers' => [],
        'monthlyQuotes' => [],
        'quoteOwners' => [],
        'customerCount' => 0,
        'productCount' => 0,
    ];

    $where = ["q.quote_date BETWEEN ? AND ?", "q.deleted_at IS NULL"];
    $params = [$f['from'], $f['to']];
    if ($f['customer'] > 0) {
        $where[] = 'q.customer_id = ?';
        $params[] = $f['customer'];
    }
    if ($f['user'] > 0) {
        $where[] = 'q.user_id = ?';
        $params[] = $f['user'];
    }
    $whereSql = implode(' AND ', $where);

    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) cnt, SUM(q.status = 'approved') approved
                               FROM quotes q WHERE $whereSql");
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        $data['quoteStats'] = [
            'cnt' => (int)($row['cnt'] ?? 0),
            'approved' => (int)($row['approved'] ?? 0),
        ];

        $stmt = $pdo->prepare("SELECT q.currency, COUNT(*) cnt, SUM(q.grand_total) total
                               FROM quotes q WHERE $whereSql
                               GROUP BY q.currency ORDER BY total DESC");
        $stmt->execute($params);
        $data['quoteCurrencies'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT c.id, c.customer_type, c.company_name, c.first_name, c.last_name,
                                      COUNT(q.id) cnt, SUM(q.grand_total) total, q.currency
                               FROM quotes q JOIN customers c ON c.id = q.customer_id
                               WHERE $whereSql
                               GROUP BY c.id, q.currency ORDER BY total DESC LIMIT 8");
        $stmt->execute($params);
        $data['topCustomers'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT DATE_FORMAT(q.quote_date, '%Y-%m') ym, COUNT(*) cnt, SUM(q.status = 'approved') approved
                               FROM quotes q WHERE $whereSql
                               GROUP BY ym ORDER BY ym ASC");
        $stmt->execute($params);
        $data['monthlyQuotes'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT u.full_name, COUNT(q.id) cnt, SUM(q.grand_total) total, q.currency
                               FROM quotes q JOIN users u ON u.id = q.user_id
                               WHERE $whereSql
                               GROUP BY u.id, q.currency ORDER BY cnt DESC LIMIT 8");
        $stmt->execute($params);
        $data['quoteOwners'] = $stmt->fetchAll();
    } catch (Throwable $e) {
        // Rapor verisi eksik olsa da sayfa açılsın
    }

    try {
        $data['customerCount'] = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
        $data['productCount'] = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_active = 1")->fetchColumn();
    } catch (Throwable $e) {
        // Ürün tablosu yoksa 0 kalsın
    }

    return $data;
}

/**
 * Ürün ve müşteri bazlı brüt kâr marjı (onaylı teklifler).
 *
 * Net satış = indirim sonrası, KDV hariç tutar (teklif ana para birimi).
 * Maliyet = quote_items.cost_price (teklif kaydındaki anlık görüntü) x miktar.
 * Eski kayıtlarda snapshot yoksa güncel products.cost_price kullanılır ve bu
 * satırlar fallback_lines alanında sayılır.
 *
 * @return array{products: array<int,array>, customers: array<int,array>, fallback_lines: int}
 */
function buildMarginReportData(PDO $pdo, array $f): array
{
    $data = ['products' => [], 'customers' => [], 'fallback_lines' => 0];

    $factor = 'COALESCE(NULLIF(qi.exchange_rate, 0), 1)';
    $unitBase = "COALESCE(NULLIF(qi.unit_price_base, 0), qi.unit_price * {$factor})";
    $netRevenue = "({$unitBase} * qi.quantity - COALESCE(qi.discount_amount, 0) * {$factor})";
    $cost = 'COALESCE(qi.cost_price, p.cost_price, 0) * qi.quantity';
    $fallback = 'CASE WHEN qi.cost_price IS NULL THEN 1 ELSE 0 END';

    $where = ["q.status = 'approved'", 'q.deleted_at IS NULL', 'q.quote_date BETWEEN ? AND ?'];
    $params = [$f['from'], $f['to']];
    if (($f['customer'] ?? 0) > 0) {
        $where[] = 'q.customer_id = ?';
        $params[] = (int)$f['customer'];
    }
    if (($f['user'] ?? 0) > 0) {
        $where[] = 'q.user_id = ?';
        $params[] = (int)$f['user'];
    }
    $whereSql = implode(' AND ', $where);

    try {
        $stmt = $pdo->prepare("SELECT COALESCE(qi.product_id, 0) AS product_id,
                                      COALESCE(p.name, qi.product_name) AS product_name,
                                      COALESCE(p.stock_code, qi.stock_code, '') AS stock_code,
                                      q.currency,
                                      SUM(qi.quantity) AS quantity,
                                      SUM({$netRevenue}) AS net_revenue,
                                      SUM({$cost}) AS cost,
                                      SUM({$netRevenue} - ({$cost})) AS gross_profit,
                                      SUM({$fallback}) AS fallback_lines
                                 FROM quote_items qi
                                 JOIN quotes q ON q.id = qi.quote_id
                                 LEFT JOIN products p ON p.id = qi.product_id
                                WHERE {$whereSql}
                                GROUP BY COALESCE(qi.product_id, 0), COALESCE(p.name, qi.product_name),
                                         COALESCE(p.stock_code, qi.stock_code, ''), q.currency
                                ORDER BY gross_profit DESC, product_name ASC");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net = round((float)$row['net_revenue'], 2);
            $costValue = round((float)$row['cost'], 2);
            $profit = round((float)$row['gross_profit'], 2);
            $data['products'][] = [
                'product_id' => (int)$row['product_id'],
                'product_name' => (string)$row['product_name'],
                'stock_code' => (string)$row['stock_code'],
                'currency' => (string)$row['currency'],
                'quantity' => (float)$row['quantity'],
                'net_revenue' => $net,
                'cost' => $costValue,
                'gross_profit' => $profit,
                'margin_pct' => $net > 0.0 ? round($profit / $net * 100, 1) : null,
                'fallback_lines' => (int)$row['fallback_lines'],
            ];
            $data['fallback_lines'] += (int)$row['fallback_lines'];
        }

        $stmt = $pdo->prepare("SELECT q.customer_id,
                                      c.customer_type, c.company_name, c.first_name, c.last_name,
                                      q.currency,
                                      COUNT(DISTINCT q.id) AS quote_count,
                                      SUM(qi.quantity) AS quantity,
                                      SUM({$netRevenue}) AS net_revenue,
                                      SUM({$cost}) AS cost,
                                      SUM({$netRevenue} - ({$cost})) AS gross_profit,
                                      SUM({$fallback}) AS fallback_lines
                                 FROM quote_items qi
                                 JOIN quotes q ON q.id = qi.quote_id
                                 LEFT JOIN products p ON p.id = qi.product_id
                                 LEFT JOIN customers c ON c.id = q.customer_id
                                WHERE {$whereSql}
                                GROUP BY q.customer_id, c.customer_type, c.company_name, c.first_name, c.last_name, q.currency
                                ORDER BY gross_profit DESC");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net = round((float)$row['net_revenue'], 2);
            $costValue = round((float)$row['cost'], 2);
            $profit = round((float)$row['gross_profit'], 2);
            $data['customers'][] = [
                'customer_id' => (int)$row['customer_id'],
                'customer' => [
                    'customer_type' => $row['customer_type'],
                    'company_name' => $row['company_name'],
                    'first_name' => $row['first_name'],
                    'last_name' => $row['last_name'],
                ],
                'currency' => (string)$row['currency'],
                'quote_count' => (int)$row['quote_count'],
                'quantity' => (float)$row['quantity'],
                'net_revenue' => $net,
                'cost' => $costValue,
                'gross_profit' => $profit,
                'margin_pct' => $net > 0.0 ? round($profit / $net * 100, 1) : null,
                'fallback_lines' => (int)$row['fallback_lines'],
            ];
        }
    } catch (Throwable $e) {
        // Rapor verisi eksik olsa da sayfa açılsın
    }

    return $data;
}

function formatMarginPercent(?float $pct): string
{
    return $pct === null ? '-' : number_format($pct, 1, ',', '.') . '%';
}

/**
 * IT SM tarafı: çağrı göstergeleri ve tüm dağılımlar (durum, öncelik,
 * kategori, kanal, müşteri, atanan kullanıcı, aylık).
 */
function buildItsmReportData(PDO $pdo, array $f): array
{
    $data = [
        'total' => 0, 'open' => 0, 'resolved' => 0, 'breached' => 0,
        'avg_hours' => null, 'avg_response_hours' => null, 'sla_rate' => null,
        'by_status' => [], 'by_priority' => [], 'by_category' => [], 'by_channel' => [],
        'by_customer' => [], 'by_assignee' => [], 'monthly' => [],
        'open_by_customer' => [], 'open_workload' => [],
    ];

    $where = ["t.created_at >= ?", "t.created_at < ?"];
    $params = [$f['from_dt'], $f['to_dt']];
    if ($f['customer'] > 0) {
        $where[] = 't.customer_id = ?';
        $params[] = $f['customer'];
    }
    if ($f['user'] > 0) {
        $where[] = 't.assigned_user_id = ?';
        $params[] = $f['user'];
    }
    $whereSql = implode(' AND ', $where);

    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) cnt,
                                      SUM(t.status IN ('resolved','closed')) resolved,
                                      SUM(t.sla_breached = 1) breached,
                                      SUM(t.status NOT IN ('resolved','closed','cancelled')) open_now,
                                      AVG(TIMESTAMPDIFF(MINUTE, t.created_at, t.resolved_at)) avg_resolve,
                                      AVG(TIMESTAMPDIFF(MINUTE, t.created_at, t.first_response_at)) avg_response
                               FROM tickets t WHERE $whereSql");
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        $data['total'] = (int)($row['cnt'] ?? 0);
        $data['resolved'] = (int)($row['resolved'] ?? 0);
        $data['breached'] = (int)($row['breached'] ?? 0);
        $data['open'] = (int)($row['open_now'] ?? 0);
        $data['avg_hours'] = $row['avg_resolve'] !== null ? round(((float)$row['avg_resolve']) / 60, 1) : null;
        $data['avg_response_hours'] = $row['avg_response'] !== null ? round(((float)$row['avg_response']) / 60, 1) : null;
        $data['sla_rate'] = $data['total'] > 0
            ? (int)round((($data['total'] - $data['breached']) / $data['total']) * 100)
            : null;

        $stmt = $pdo->prepare("SELECT t.status, COUNT(*) cnt FROM tickets t WHERE $whereSql GROUP BY t.status ORDER BY cnt DESC");
        $stmt->execute($params);
        $data['by_status'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT t.priority, COUNT(*) cnt FROM tickets t
                               WHERE $whereSql AND t.status NOT IN ('resolved','closed','cancelled')
                               GROUP BY t.priority ORDER BY cnt DESC");
        $stmt->execute($params);
        $data['by_priority'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT COALESCE(cat.name, 'Kategorisiz') name, COUNT(*) cnt
                               FROM tickets t LEFT JOIN ticket_categories cat ON cat.id = t.category_id
                               WHERE $whereSql GROUP BY cat.name ORDER BY cnt DESC LIMIT 10");
        $stmt->execute($params);
        $data['by_category'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT t.channel, COUNT(*) cnt FROM tickets t WHERE $whereSql GROUP BY t.channel ORDER BY cnt DESC");
        $stmt->execute($params);
        $data['by_channel'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT c.customer_type, c.company_name, c.first_name, c.last_name,
                                      COUNT(*) cnt, SUM(t.sla_breached = 1) breached
                               FROM tickets t JOIN customers c ON c.id = t.customer_id
                               WHERE $whereSql GROUP BY c.id ORDER BY cnt DESC LIMIT 10");
        $stmt->execute($params);
        $data['by_customer'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT COALESCE(u.full_name, 'Atanmamış') name, COUNT(*) cnt,
                                      SUM(t.status IN ('resolved','closed')) resolved
                               FROM tickets t LEFT JOIN users u ON u.id = t.assigned_user_id
                               WHERE $whereSql GROUP BY u.id ORDER BY cnt DESC LIMIT 10");
        $stmt->execute($params);
        $data['by_assignee'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT DATE_FORMAT(t.created_at, '%Y-%m') ym, COUNT(*) cnt,
                                      SUM(t.status IN ('resolved','closed')) resolved, SUM(t.sla_breached = 1) breached
                               FROM tickets t WHERE $whereSql
                               GROUP BY ym ORDER BY ym ASC");
        $stmt->execute($params);
        $data['monthly'] = $stmt->fetchAll();

        // Yalnızca açık çağrılar (CRM rapor kartları)
        $stmt = $pdo->prepare("SELECT c.customer_type, c.company_name, c.first_name, c.last_name, COUNT(*) cnt
                               FROM tickets t JOIN customers c ON c.id = t.customer_id
                               WHERE $whereSql AND t.status NOT IN ('resolved','closed','cancelled')
                               GROUP BY c.id ORDER BY cnt DESC LIMIT 8");
        $stmt->execute($params);
        $data['open_by_customer'] = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT u.full_name, COUNT(*) cnt
                               FROM tickets t JOIN users u ON u.id = t.assigned_user_id
                               WHERE $whereSql AND t.status NOT IN ('resolved','closed','cancelled')
                               GROUP BY u.id ORDER BY cnt DESC LIMIT 8");
        $stmt->execute($params);
        $data['open_workload'] = $stmt->fetchAll();
    } catch (Throwable $e) {
        // IT SM tabloları yoksa rapor yalnızca CRM verileriyle çalışır
    }

    return $data;
}


/**
 * Aylık KDV özet raporu -vergı oranlarına göre toplatım
 * 
 * Vergı oranlarına (vat_rate) göre toplantı:
 * - taxable_base: Vergı tabanı (brüt tutar)
 * - vat_computed: Hesaplanan KDV (taxable_base * vat_rate / 100)
 * - vat_deductible: Karbon KDV (ödendi faturalardan)
 * - net_payable: Net ödenecek KDV (vat_computed - vat_deductible)
 * 
 * @return array["buckets"=>[["vat_rate",...],...], "totals"=>[...]]
 */
function buildVatSummaryReportData(PDO $pdo, array $f): array
{
    $from = $f["from"] ?? date("Y-m-d", strtotime("-12 months"));
    $to = $f["to"] ?? date("Y-m-d");
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$from)) {
        $from = date("Y-m-d", strtotime("-12 months"));
    }
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$to)) {
        $to = date("Y-m-d");
    }
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }

    $whereInvoice = ["i.invoice_date BETWEEN ? AND ?", "i.status = ?", "i.total_vat >= 0"];
    $paramsInvoice = [$from, $to, "paid"];
    $whereQuote = ["q.quote_date BETWEEN ? AND ?", "q.status = ?", "q.deleted_at IS NULL"];
    $paramsQuote = [$from, "approved"];
    if ($f["customer"] > 0) {
        $whereInvoice[] = "i.customer_id = ?";
        $paramsInvoice[] = $f["customer"];
        $whereQuote[] = "q.customer_id = ?";
        $paramsQuote[] = $f["customer"];
    }
    $whereInvoiceSql = implode(" AND ", $whereInvoice);
    $whereQuoteSql = implode(" AND ", $whereQuote);

    $buckets = [];
    $totalTaxableBase = 0.0;
    $totalVatComputed = 0.0;
    $totalVatDeductible = 0.0;
    $totalNetPayable = 0.0;

    try {
        // 1. Quote items by vat_rate (taxable base + computed VAT)
        $stmt = $pdo->prepare("SELECT qi.vat_rate,
                                      SUM(qi.unit_price * qi.quantity * (1 - qi.discount_rate / 100)) as taxable_base,
                                      SUM(qi.line_vat) as line_vat_sum
                                 FROM quote_items qi
                                 JOIN quotes q ON q.id = qi.quote_id
                                 WHERE " . $whereQuoteSql . " GROUP BY qi.vat_rate");
        $stmt->execute($paramsQuote);
        $quoteRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($quoteRows as $row) {
            $vatRate = (float)($row["vat_rate"] ?? 0);
            $taxableBase = (float)($row["taxable_base"] ?? 0);
            $lineVat = (float)($row["line_vat_sum"] ?? 0);

            if (!isset($buckets[$vatRate])) {
                $buckets[$vatRate] = ["taxable_base" => 0, "vat_computed" => 0, "vat_deductible" => 0, "net_payable" => 0, "count" => 0];
            }
            $buckets[$vatRate]["taxable_base"] += $taxableBase;
            $buckets[$vatRate]["vat_computed"] += $lineVat; // line VAT from quotes
            $buckets[$vatRate]["count"]++;
        }

        // 2. Invoices - deductible VAT (from paid invoices only)
        $stmt = $pdo->prepare("SELECT vat_rate, SUM(total_vat) as total_vat
                                 FROM invoices
                                 WHERE " . $whereInvoiceSql . " GROUP BY vat_rate");
        $stmt->execute($paramsInvoice);
        $invRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($invRows as $row) {
            $vatRate = (float)($row["vat_rate"] ?? 0);
            $deductibleVat = (float)($row["total_vat"] ?? 0);

            if (isset($buckets[$vatRate])) {
                $buckets[$vatRate]["vat_deductible"] += $deductibleVat;
            } else {
                $buckets[$vatRate] = ["taxable_base" => 0, "vat_computed" => 0, "vat_deductible" => $deductibleVat, "net_payable" => 0, "count" => 0];
            }
        }

        // 3. Compute final totals
        foreach ($buckets as $rate => &$bucket) {
            $bucket["vat_computed"] = $bucket["vat_computed"] ?? 0;
            $bucket["net_payable"] = $bucket["vat_computed"] - $bucket["vat_deductible"];
            $totalTaxableBase += $bucket["taxable_base"];
            $totalVatComputed += $bucket["vat_computed"];
            $totalVatDeductible += $bucket["vat_deductible"];
            $totalNetPayable += $bucket["net_payable"];
            unset($bucket["count"]);
        }
        unset($bucket);

    } catch (Throwable $e) {
        // Rapor verisi eksik olsa da sayfa açılsın
    }

    return [
        "buckets" => $buckets,
        "totals" => [
            "taxable_base" => (float)$totalTaxableBase,
            "vat_computed" => (float)$totalVatComputed,
            "vat_deductible" => (float)$totalVatDeductible,
            "net_payable" => (float)$totalNetPayable,
        ],
        "labels" => ["0-18%", "18%", "8%", "10%", "Diğer"],
    ];
}

/** 
 * Receivables aging report - customers and buckets by due date 
 * 
 * @return array["customers"=>[...], "buckets"=>["0-30"=>amount,...], "overdue_total"=>amount, "labels"=>[...]] 
 */ 
function buildReceivablesAgingReportData(PDO $pdo, array $f): array {
    $from = $f["from"] ?? date("Y-m-d", strtotime("-12 months"));
    $to = $f["to"] ?? date("Y-m-d");
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$from)) {
        $from = date("Y-m-d", strtotime("-12 months"));
    }
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$to)) {
        $to = date("Y-m-d");
    }
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }

    $where = ["i.due_date BETWEEN ? AND ?", "i.status = ?"];
    $params = [$from, $to, "overdue"];

    try {
        // 1. Customer balances - only overdue invoices
        $stmt = $pdo->prepare("SELECT c.id, c.company_name, c.first_name, c.last_name,
                                  SUM(i.total_amount) as total_balance
                               FROM invoices i
                               JOIN customers c ON c.id = i.customer_id
                               WHERE " . implode(" AND ", $where) . "
                               GROUP BY c.id ORDER BY total_balance DESC LIMIT 20");
        $stmt->execute($params);
        $customerRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $buckets = ["0-30" => 0.0, "31-60" => 0.0, "61-90" => 0.0, "90+" => 0.0];
        $customerData = [];
        $overdueTotal = 0.0;

        foreach ($customerRows as $row) {
            $customerId = (int)($row["id"] ?? 0);
            $balance = (float)($row["total_balance"] ?? 0);
            $customerData[$customerId] = [
                "name" => $row["company_name"] ?? ($row["first_name"] ?? "") . " " . ($row["last_name"] ?? ""),
                "balance" => $balance,
            ];
            $overdueTotal += $balance;
        }

        // 2. Age buckets - each invoice's age
        $stmt = $pdo->prepare("SELECT i.customer_id,
                                  CASE
                                      WHEN DATEDIFF($to, i.due_date) BETWEEN 0 AND 30 THEN '0-30'
                                      WHEN DATEDIFF($to, i.due_date) BETWEEN 31 AND 60 THEN '31-60'
                                      WHEN DATEDIFF($to, i.due_date) BETWEEN 61 AND 90 THEN '61-90'
ELSE '90+'
                                  END AS age_bucket,
                                  SUM(i.total_amount) as bucket_total
                               FROM invoices i
                               WHERE i.due_date BETWEEN ? AND ? AND i.status = 'overdue'
                               GROUP BY i.customer_id, age_bucket");
        $stmt->execute([$from, $to]);
        $ageRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($ageRows as $row) {
            $bucket = $row["age_bucket"];
            $amount = (float)($row["bucket_total"] ?? 0);
            if (isset($buckets[$bucket])) {
                $buckets[$bucket] += $amount;
            }
        }

        return [
            "customers" => $customerData,
            "buckets" => $buckets,
            "overdue_total" => $overdueTotal,
            "labels" => ["0-30 g\xfcn", "31-60 g\xfcn", "61-90 g\xfcn", "90+ g\xfcn"],
        ];

    } catch (Throwable $e) {
        // Report data missing but page should still open
        return [
            "customers" => [],
            "buckets" => ["0-30" => 0.0, "31-60" => 0.0, "61-90" => 0.0, "90+" => 0.0],
            "overdue_total" => 0.0,
            "labels" => ["0-30 g\xfcn", "31-60 g\xfcn", "61-90 g\xfcn", "90+" => ""],
        ];
    }
}

// Receivables aging report function
function buildReceivablesAgingReportData(PDO $pdo, array $f): array {
    $from = $f["from"] ?? date("Y-m-d", strtotime("-12 months"));
    $to = $f["to"] ?? date("Y-m-d");
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$from)) {
        $from = date("Y-m-d", strtotime("-12 months"));
    }
    if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", (string)$to)) {
        $to = date("Y-m-d");
    }
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }

    // Get overdue invoices per customer
    $stmt = $pdo->prepare("SELECT c.id, c.company_name, c.first_name, c.last_name,
                              SUM(i.total_amount) as total_balance
                           FROM invoices i
                           JOIN customers c ON c.id = i.customer_id
                           WHERE i.due_date BETWEEN ? AND ? AND i.status = 'overdue'
                           GROUP BY c.id ORDER BY total_balance DESC LIMIT 20");
    $stmt->execute([$from, $to]);
    $customerRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $buckets = ["0-30" => 0.0, "31-60" => 0.0, "61-90" => 0.0, "90+" => 0.0];
    $customerData = [];
    $overdueTotal = 0.0;

    foreach ($customerRows as $row) {
        $customerId = (int)($row["id"] ?? 0);
        $balance = (float)($row["total_balance"] ?? 0);
        $customerData[$customerId] = [
            "name" => $row["company_name"] ?? ($row["first_name"] ?? "") . " " . ($row["last_name"] ?? ""),
            "balance" => $balance,
        ];
        $overdueTotal += $balance;
    }

    // Get age buckets
    $ageStmt = $pdo->prepare("SELECT i.customer_id,
                                CASE WHEN DATEDIFF($to, i.due_date) BETWEEN 0 AND 30 THEN "0-30"
                                     WHEN DATEDIFF($to, i.due_date) BETWEEN 31 AND 60 THEN "31-60"
                                     WHEN DATEDIFF($to, i.due_date) BETWEEN 61 AND 90 THEN "61-90"
                                     ELSE "90+" END AS age_bucket,
                                     SUM(i.total_amount) as bucket_total
                              FROM invoices i
                              WHERE i.due_date BETWEEN ? AND ? AND i.status = 'overdue'
                              GROUP BY i.customer_id, age_bucket");
    $ageStmt->execute([$from, $to]);
    $ageRows = $ageStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($ageRows as $row) {
        $bucket = $row["age_bucket"];
        $amount = (float)($row["bucket_total"] ?? 0);
        if (isset($buckets[$bucket])) {
            $buckets[$bucket] += $amount;
        }
    }

    return [
        "customers" => $customerData,
        "buckets" => $buckets,
        "overdue_total" => $overdueTotal,
        "labels" => ["0-30 g\xfcn", "31-60 g\xfcn", "61-90 g\xfcn", "90+ g\xfcn"],
    ];
}
