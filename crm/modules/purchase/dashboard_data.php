<?php
/**
 * Proars CRM - Satın Alma Panosu veri katmanı
 *
 * Panonun tüm kartları TEK filtre kümesini kullanır: durum (status), para
 * birimi (currency) ve tedarikçi (supplier adında LIKE). Filtre cümlesi bir
 * kez kurulur ve her sorguya aynen eklenir; bu yüzden bir kartta seçilen
 * filtre diğer kartlarda da aynı şekilde daraltır.
 *
 * Neden taban tablolar (013/014 görünümleri değil):
 *   Görünümler farklı kümeleri sabit olarak süzer — vw_purchasing_cost_savings
 *   ve vw_monthly_purchasing_analysis yalnızca status='received' satırlarını
 *   taşır, vw_purchasing_summary tedarikçi kolonu içermez, vw_vendor_risk ise
 *   tüm müşterileri gezer. Bu yüzden "durum" filtresi tedarikçi/aylık
 *   kartlarında hiçbir şey yapamıyor, "tedarikçi" filtresi de özet kartına
 *   uygulanamıyordu. Kartlar taban tablolardan beslendiğinde üç filtre de
 *   her kartta geçerli olur.
 *
 * Ödeme ve risk kartları fatura verisi kullanır; ikisi de aynı
 * purchase_orders → purchase_order_items → invoice_items → invoices zincirini
 * (vw_vendor_payment_history ile aynı bağ) ve aynı filtre cümlesini kullanır.
 */

/**
 * Pano filtrelerini whitelist'e göre temizler.
 *
 * Sayfa (dashboard.php) ve AJAX endpoint'i (ajax_dashboard.php) aynı kuralı
 * kullanır; ikinci bir kopya yalnızca bayatlamaya yarardı.
 *
 * @return array{status: string, currency: string, supplier: string}
 */
function purchaseDashboardFilters(array $source): array
{
    $status   = (string)($source['status'] ?? '');
    $currency = (string)($source['currency'] ?? '');

    return [
        'status'   => in_array($status, array_keys(poStatuses()), true) ? $status : '',
        'currency' => array_key_exists($currency, CURRENCIES) ? $currency : '',
        'supplier' => trim((string)($source['supplier'] ?? '')),
    ];
}

/**
 * @param string $statusFilter    poStatuses() anahtarlarından biri ya da ''
 * @param string $currencyFilter  CURRENCIES anahtarlarından biri ya da ''
 * @param string $supplierFilter  serbest metin (LIKE %...%)
 * @return array{kpis: list<array>, summary: list<array>, supplierRows: list<array>,
 *               productRows: list<array>, riskRows: list<array>, openRows: list<array>,
 *               recentRows: list<array>, paymentRows: list<array>, monthlyRows: list<array>,
 *               consolidated: array{base_currency: string, total: ?float, converted: list<array>, missing: list<string>}}
 */
function purchaseDashboardPayload(PDO $pdo, string $statusFilter, string $currencyFilter, string $supplierFilter): array
{
    // ---------------------------------------------------------------
    // Ortak filtre: bütün kartlar bu cümleyi kullanır.
    // $poWhere tüm PO sorguları için (deleted_at dahil), $filterWhere ise
    // deleted_at taşımayan görünümler (vw_recent_purchase_orders) için.
    // ---------------------------------------------------------------
    $conditions       = ['po.deleted_at IS NULL'];
    $filterConditions = [];
    $params           = [];

    if ($statusFilter !== '') {
        $conditions[]       = 'po.status = ?';
        $filterConditions[] = 'po.status = ?';
        $params[]           = $statusFilter;
    }
    if ($currencyFilter !== '') {
        $conditions[]       = 'po.currency = ?';
        $filterConditions[] = 'po.currency = ?';
        $params[]           = $currencyFilter;
    }
    if ($supplierFilter !== '') {
        $conditions[]       = 'po.supplier_name LIKE ?';
        $filterConditions[] = 'po.supplier_name LIKE ?';
        $params[]           = '%' . $supplierFilter . '%';
    }

    $poWhere     = ' WHERE ' . implode(' AND ', $conditions);
    $filterWhere = $filterConditions ? ' WHERE ' . implode(' AND ', $filterConditions) : '';

    // ----------------------------------------------------------------
    // Ayarlar: hatırlatma ve gecikme eşikleri (ayarlanabilir)
    // ----------------------------------------------------------------
    $reminderDays   = (int)getSetting('payment_reminder_days', 30);
    $reminderFlagAlias = $reminderDays . '_days_overdue';
    $vendorRetentionDays = (int)getSetting('vendor_retention_days', 90);

    /** Hazırlar, çalıştırır, satırları döndürür; parametreler her çağrıda tazelenir. */
    $run = static function (string $sql, array $params) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    // 1. Satın alma özeti — durum × para birimi kırılımı
    $summaryRows = $run(
        'SELECT po.status, po.currency,
                COUNT(*) AS total_orders,
                SUM(po.grand_total) AS total_spent,
                COUNT(DISTINCT po.customer_id) AS unique_customers,
                COUNT(DISTINCT po.supplier_name) AS unique_suppliers
           FROM purchase_orders po'
        . $poWhere
        . ' GROUP BY po.status, po.currency
            ORDER BY po.currency, po.status',
        $params);

    // KPI: özet satırlarından para birimi bazında toplanır (ek sorgu yok)
    // Tüm para birimleri $allKpis içinde tutulur: konsolide toplam üçlü
    // listeyle sınırlı kalmasın, gösterim için sonra 3'e indirilir.
    $allKpis = [];
    foreach ($summaryRows as $row) {
        $code = $row['currency'] ?: '-';
        if (!isset($allKpis[$code])) {
            $allKpis[$code] = ['currency' => $row['currency'], 'order_count' => 0, 'total_spent' => 0.0];
        }
        $allKpis[$code]['order_count'] += (int)$row['total_orders'];
        $allKpis[$code]['total_spent'] += (float)$row['total_spent'];
    }
    uasort($allKpis, static fn(array $a, array $b): int => $b['total_spent'] <=> $a['total_spent']);
    $kpis = array_values(array_slice($allKpis, 0, 3, true));

    // Konsolide harcama: her para birimi TCMB kuruyla varsayılan PB'ye çevrilir.
    // Bir kur eksikse toplam null olur; kısmi toplam tam toplam gibi gösterilemez.
    $baseCurrency = strtoupper(trim((string)getSetting('default_currency', 'TRY')));
    $converted = [];
    $missing = [];
    $total = 0.0;

    foreach ($allKpis as $code => $kpi) {
        $rate = getExchangeRate((string)$code, $baseCurrency);
        if ($rate === null) {
            $missing[] = (string)$code;
            continue;
        }
        $convertedAmount = round($kpi['total_spent'] * $rate, 2);
        $total += $convertedAmount;
        $converted[] = [
            'currency'  => (string)$code,
            'spent'     => round($kpi['total_spent'], 2),
            'rate'      => $rate,
            'converted' => $convertedAmount,
        ];
    }

    $consolidated = [
        'base_currency' => $baseCurrency,
        'total'         => $missing === [] ? round($total, 2) : null,
        'converted'     => $converted,
        'missing'       => $missing,
    ];

    // 2. Tedarikçiler ilk 10 — harcama / ortalama / son hareket
    $supplierRows = $run(
        'SELECT po.supplier_name, po.currency,
                COUNT(*) AS order_count,
                SUM(po.grand_total) AS total_spent,
                AVG(po.grand_total) AS avg_order_value,
                MAX(po.updated_at) AS last_order_date
           FROM purchase_orders po'
        . $poWhere
        . ' GROUP BY po.supplier_name, po.currency
            ORDER BY total_spent DESC
            LIMIT 10',
        $params);

    // 3. Ürünler ilk 10 — satın alma hacmi
    $productRows = $run(
        'SELECT poi.product_name, poi.stock_code,
                SUM(poi.quantity) AS total_quantity_ordered,
                SUM(poi.line_total) AS total_spent,
                COUNT(DISTINCT po.id) AS order_count,
                po.currency
           FROM purchase_order_items poi
           JOIN purchase_orders po ON poi.po_id = po.id'
        . $poWhere
        . ' GROUP BY poi.product_name, poi.stock_code, po.currency
            ORDER BY total_quantity_ordered DESC
            LIMIT 10',
        $params);

    // 4. Aylık satın alma trendi
    $monthlyRows = $run(
        'SELECT YEAR(po.order_date) AS purchase_year,
                MONTH(po.order_date) AS purchase_month,
                po.currency,
                COUNT(*) AS orders_count,
                SUM(po.grand_total) AS monthly_total
           FROM purchase_orders po'
        . $poWhere
        . ' GROUP BY YEAR(po.order_date), MONTH(po.order_date), po.currency
            ORDER BY purchase_year DESC, purchase_month DESC
            LIMIT 12',
        $params);

    // 5. Açık PO'lar — kartın tanımı gereği yalnızca pending/confirmed.
    //    Durum filtresi bu kümenin içinde daraltır (received seçilirse liste
    //    boşalır: "received" bir PO açık sayılmaz).
    $openRows = $run(
        "SELECT po.po_no AS po_number,
                po.supplier_name AS vendor_name,
                po.status AS po_status,
                po.order_date AS po_date,
                po.expected_delivery AS expected_delivery_date,
                po.currency,
                po.grand_total AS po_total,
                TO_DAYS(CURDATE()) - TO_DAYS(po.order_date) AS days_since_order,
                CASE
                    WHEN po.status = 'pending' AND TO_DAYS(CURDATE()) - TO_DAYS(po.order_date) > 30 THEN 'Yüksek - 30+ gün'
                    WHEN po.status = 'pending' AND TO_DAYS(CURDATE()) - TO_DAYS(po.order_date) > 14 THEN 'Orta - 15-30 gün'
                    WHEN po.status = 'confirmed' THEN 'Onay Bekliyor'
                    ELSE 'Açık'
                END AS priority_status
           FROM purchase_orders po"
        . $poWhere
        . " AND po.status IN ('pending','confirmed')
            ORDER BY CASE
                    WHEN po.status = 'pending' AND TO_DAYS(CURDATE()) - TO_DAYS(po.order_date) > 30 THEN 1
                    WHEN po.status = 'pending' AND TO_DAYS(CURDATE()) - TO_DAYS(po.order_date) > 14 THEN 2
                    WHEN po.status = 'confirmed' THEN 3
                    ELSE 4
                END, po.order_date
            LIMIT 10",
        $params);

    // 6. Fatura-PO zinciri: ödeme ve risk kartlarının ortak kaynağı.
    //    vw_vendor_payment_history ile aynı bağ (PO → kalem → fatura kalemi →
    //    fatura) ve aynı hatırlatma sınıflandırması; fark yalnızca filtredir.
    $invoiceHistorySql = "
        SELECT DISTINCT
               inv.id AS invoice_id,
               inv.total_amount AS invoice_amount,
               inv.total_currency AS currency,
               po.supplier_name AS vendor_name,
               CASE
                   WHEN inv.status = 'paid' THEN 'paid'
                   WHEN inv.status = 'overdue' THEN '30_days_overdue'
                   WHEN inv.status IN ('draft','sent','partial') AND inv.due_date < CURDATE() - INTERVAL $reminderDays DAY THEN '${reminderDays}_days_overdue'
                   WHEN inv.status IN ('draft','sent','partial') AND inv.due_date < CURDATE() THEN 'overdue'
                   ELSE 'pending'
               END AS payment_reminder_flag
          FROM purchase_orders po
          JOIN purchase_order_items poi ON poi.po_id = po.id
          JOIN invoice_items ii ON ii.po_item_id = poi.id
          JOIN invoices inv ON inv.id = ii.invoice_id"
        . $poWhere;

    // 6a. Ödeme durumu — hatırlatma bayrağı × para birimi
    $paymentRows = $run(
        'SELECT payment_reminder_flag, currency,
                COUNT(*) AS invoice_count,
                SUM(invoice_amount) AS total_amount
           FROM (' . $invoiceHistorySql . ') AS inv
          GROUP BY payment_reminder_flag, currency
          ORDER BY invoice_count DESC, currency',
        $params);

    // 6b. Tedarikçi riski — harcama + açık PO + ödeme gecikmesi.
    //     Skor formülü vw_vendor_risk ile aynıdır; tek fark, bileşenlerin
    //     filtrelenmiş PO kümesinden hesaplanmasıdır (aksi hâlde durum/PB
    //     filtresi bu kartta hiçbir şey değiştirmezdi).
    // Harcama ve gecikme aynı PO kümesinden tek sorguda birleştirilir;
    // satıcı başına tek fatura-özet satırı (MAX) üzerinden okunur.
    $riskRows = [];
    foreach ($run(
        "SELECT po.supplier_name AS vendor_name,
                po.currency AS currency,
                COUNT(*) AS total_purchase_orders,
                SUM(po.grand_total) AS total_spent,
                SUM(po.status IN ('pending','confirmed')) AS open_po_count,
                SUM(po.status = 'received') AS received_po_count,
                COALESCE(MAX(inv.overdue_30), 0) AS overdue_30,
                COALESCE(MAX(inv.overdue_any), 0) AS overdue_any,
                perf.delay_rate_pct AS delay_rate_pct,
                COALESCE(pay.payment_status, '') AS payment_status
           FROM purchase_orders po
           LEFT JOIN (
                SELECT vendor_name,
                       currency,
                       SUM(payment_reminder_flag = '30_days_overdue') AS overdue_30,
                       SUM(payment_reminder_flag = 'overdue') AS overdue_any
                  FROM (" . $invoiceHistorySql . ") AS inv
                 GROUP BY vendor_name, currency
           ) inv ON inv.vendor_name = po.supplier_name AND inv.currency = po.currency
           LEFT JOIN vw_vendor_performance perf
                  ON perf.vendor_name = COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor')
                 AND perf.currency = po.currency
           LEFT JOIN (
                SELECT COALESCE(NULLIF(TRIM(REGEXP_REPLACE(vendor_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor') AS vendor_name,
                       currency,
                       CASE
                           WHEN SUM(payment_status = 'paid') = COUNT(*) THEN 'paid'
                           WHEN SUM(payment_status = 'partial') > 0 THEN 'partial'
                           ELSE 'pending'
                       END AS payment_status
                  FROM vw_vendor_payment_history
                 GROUP BY COALESCE(NULLIF(TRIM(REGEXP_REPLACE(vendor_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor'), currency
           ) pay ON pay.vendor_name = COALESCE(NULLIF(TRIM(REGEXP_REPLACE(po.supplier_name, '[[:space:]]+', ' ')), ''), 'Bilinmiyor')
                AND pay.currency = po.currency"
        . $poWhere
        . " GROUP BY po.supplier_name, po.currency",
        array_merge($params, $params)) as $row) {
        $totalSpent = (float)$row['total_spent'];
        $openCount  = (int)$row['open_po_count'];
        $overdue30  = (int)$row['overdue_30'];
        $overdueAny = (int)$row['overdue_any'];

        $spendPoints = $totalSpent > 100000 ? 7 : ($totalSpent > 50000 ? 5 : ($totalSpent > 10000 ? 3 : ($totalSpent > 0 ? 1.5 : 0)));
        $paymentPoints = $overdue30 > 0 ? 3 : ($overdueAny > 0 ? 1.5 : 0);
        $score = round(min(10, $spendPoints + min($openCount * 1.0, 3) + $paymentPoints), 1);

        $receivedCount = (int)($row['received_po_count'] ?? 0);
        $poStatus = $openCount > 0 ? 'Açık' : ($receivedCount > 0 ? 'Teslim Alındı' : 'İptal/Beklemede');

        $riskRows[] = [
            'vendor_name'   => $row['vendor_name'],
            'currency'      => $row['currency'] ?? '',
            'po_status'     => $poStatus,
            'open_po_count' => $openCount,
            'total_spent'    => round($totalSpent, 2),
            'delay_rate_pct' => $row['delay_rate_pct'] !== null ? round((float)$row['delay_rate_pct'], 2) : null,
            'payment_status' => (string)($row['payment_status'] ?? ''),
            'risk_score_10'  => $score,
            'payment_flag'   => $overdue30 > 0 ? '30_days_overdue' : ($overdueAny > 0 ? 'overdue' : ''),
        ];
    }
    usort($riskRows, static function (array $a, array $b): int {
        return [$b['risk_score_10'], $a['vendor_name']] <=> [$a['risk_score_10'], $b['vendor_name']];
    });
    $riskRows = array_slice($riskRows, 0, 10);

    // 7. Son hareket gören PO'lar — vw_recent_purchase_orders görünümünden
    //    beslenir (teslim alınan ve iptal edilenler dahil; silinenler görünümde
    //    zaten dışlanır). Filtre cümlesi $filterWhere üzerinden gelir.
    $recentRows = $run(
        'SELECT po.id, po.po_no, po.supplier_name, po.status,
                po.order_date, po.expected_delivery, po.currency,
                po.grand_total, po.updated_at
           FROM vw_recent_purchase_orders po'
        . $filterWhere
        . ' ORDER BY po.updated_at DESC, po.id DESC
            LIMIT 10',
        $params);

    return [
        'kpis'         => $kpis,
        'consolidated' => $consolidated,
        'summary'      => $summaryRows,
        'supplierRows' => $supplierRows,
        'productRows'  => $productRows,
        'riskRows'     => $riskRows,
        'openRows'     => $openRows,
        'recentRows'   => $recentRows,
        'paymentRows'  => $paymentRows,
        'monthlyRows'  => $monthlyRows,
    ];
}
