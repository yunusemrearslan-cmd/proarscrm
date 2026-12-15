<?php
/**
 * Proars CRM - Stok tükenme tahmini (stockout forecasting)
 *
 * Mevcut tablolardan çalışır, şema değişikliği gerektirmez:
 *   Tüketim hızı : stock_movements(sale) → order_items → onaylı quote_items
 *   Tedarik süresi: purchase_orders(order_date → expected_delivery), ürün bazlı ort.
 *   Mevcut stok   : products.stock_quantity
 *
 * Kapsam (gün) = stok / günlük talep
 * Tahmini tükenme = bugün + kapsam
 * Önerilen sipariş = günlük talep × (tedarik süresi + emniyet günü) − stok
 *
 * Veri yoksa tahmin üretilmez ("idle"); böylece yanlış alarm oluşmaz.
 */

/** Tüketim penceresi (gün). */
const STOCK_LOOKBACK_DAYS = 90;
/** 90 günde hareket yoksa bakılan uzun pencere. */
const STOCK_FALLBACK_DAYS = 365;
/** Emniyet stoğu (gün) — tedarik süresine eklenir. */
const STOCK_SAFETY_DAYS = 7;
/** Tedarik süresi verisi yoksa kullanılan varsayılan (gün). */
const STOCK_DEFAULT_LEAD_DAYS = 14;
/** Trend karşılaştırma penceresi (gün). */
const STOCK_TREND_DAYS = 30;

/**
 * Ürün bazında tüketim, tedarik süresi ve stok kapsamını hesaplar.
 *
 * @return array{rows: array<int,array>, summary: array, lead_time_source: string}
 */
function stockoutForecast(PDO $pdo): array
{
    $today = new DateTimeImmutable(date('Y-m-d'));

    $rowsOf = static function (string $sql, array $params) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    // --- Tüketim kaynakları: her ürün için ilk dolu kaynak kullanılır ------
    $demand = ['sale' => [], 'order' => [], 'quote' => []];

    foreach ($rowsOf("SELECT product_id,
                             SUM(CASE WHEN created_at >= ? THEN quantity ELSE 0 END) AS qty_recent,
                             SUM(CASE WHEN created_at >= ? THEN quantity ELSE 0 END) AS qty_mid,
                             SUM(quantity) AS qty_long
                      FROM stock_movements
                      WHERE movement_type = 'sale' AND product_id IS NOT NULL AND created_at >= ?
                      GROUP BY product_id",
        [$today->modify('-' . STOCK_TREND_DAYS . ' days')->format('Y-m-d 00:00:00'),
         $today->modify('-' . STOCK_LOOKBACK_DAYS . ' days')->format('Y-m-d 00:00:00'),
         $today->modify('-' . STOCK_FALLBACK_DAYS . ' days')->format('Y-m-d 00:00:00')]) as $row) {
        $demand['sale'][(int)$row['product_id']] = $row;
    }

    foreach ($rowsOf("SELECT oi.product_id,
                             SUM(CASE WHEN o.order_date >= ? THEN oi.quantity ELSE 0 END) AS qty_recent,
                             SUM(CASE WHEN o.order_date >= ? THEN oi.quantity ELSE 0 END) AS qty_mid,
                             SUM(oi.quantity) AS qty_long
                      FROM order_items oi
                      JOIN orders o ON o.id = oi.order_id
                      WHERE oi.product_id IS NOT NULL AND o.order_date >= ?
                      GROUP BY oi.product_id",
        [$today->modify('-' . STOCK_TREND_DAYS . ' days')->format('Y-m-d'),
         $today->modify('-' . STOCK_LOOKBACK_DAYS . ' days')->format('Y-m-d'),
         $today->modify('-' . STOCK_FALLBACK_DAYS . ' days')->format('Y-m-d')]) as $row) {
        $demand['order'][(int)$row['product_id']] = $row;
    }

    foreach ($rowsOf("SELECT qi.product_id,
                             SUM(CASE WHEN q.quote_date >= ? THEN qi.quantity ELSE 0 END) AS qty_recent,
                             SUM(CASE WHEN q.quote_date >= ? THEN qi.quantity ELSE 0 END) AS qty_mid,
                             SUM(qi.quantity) AS qty_long
                      FROM quote_items qi
                      JOIN quotes q ON q.id = qi.quote_id
                      WHERE qi.product_id IS NOT NULL AND q.status = 'approved' AND q.deleted_at IS NULL AND q.quote_date >= ?
                      GROUP BY qi.product_id",
        [$today->modify('-' . STOCK_TREND_DAYS . ' days')->format('Y-m-d'),
         $today->modify('-' . STOCK_LOOKBACK_DAYS . ' days')->format('Y-m-d'),
         $today->modify('-' . STOCK_FALLBACK_DAYS . ' days')->format('Y-m-d')]) as $row) {
        $demand['quote'][(int)$row['product_id']] = $row;
    }

    // --- Tedarik süreleri -------------------------------------------------
    $leadTimes = [];
    $leadParams = [];
    foreach ($rowsOf("SELECT poi.product_id, AVG(DATEDIFF(po.expected_delivery, po.order_date)) AS lead_days
                      FROM purchase_order_items poi
                      JOIN purchase_orders po ON po.id = poi.po_id
                      WHERE poi.product_id IS NOT NULL
                        AND po.expected_delivery IS NOT NULL
                        AND po.status <> 'cancelled'
                        AND po.expected_delivery >= po.order_date
                      GROUP BY poi.product_id", $leadParams) as $row) {
        $leadTimes[(int)$row['product_id']] = max(1, (int)round((float)$row['lead_days']));
    }

    // --- Yoldaki (açık) sipariş miktarları -------------------------------
    $onOrder = [];
    foreach ($rowsOf("SELECT poi.product_id, SUM(poi.quantity) AS qty
                      FROM purchase_order_items poi
                      JOIN purchase_orders po ON po.id = poi.po_id
                      WHERE poi.product_id IS NOT NULL AND po.status IN ('pending', 'confirmed')
                      GROUP BY poi.product_id", []) as $row) {
        $onOrder[(int)$row['product_id']] = (float)$row['qty'];
    }

    $globalLead = $rowsOf("SELECT AVG(DATEDIFF(po.expected_delivery, po.order_date)) AS lead_days
                           FROM purchase_orders po
                           WHERE po.expected_delivery IS NOT NULL
                             AND po.status <> 'cancelled'
                             AND po.expected_delivery >= po.order_date", [])[0]['lead_days'] ?? null;
    $globalLead = $globalLead !== null ? max(1, (int)round((float)$globalLead)) : null;

    // --- Ürünler ----------------------------------------------------------
    $products = $pdo->query("SELECT id, stock_code, name, stock_quantity, cost_price, unit_price
                             FROM products WHERE is_active = 1
                             ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

    $rows = [];
    $summary = ['out' => 0, 'critical' => 0, 'warning' => 0, 'ok' => 0, 'idle' => 0,
                'order_value' => 0.0, 'nearest' => null];

    foreach ($products as $product) {
        $id = (int)$product['id'];

        // Kaynak önceliği: gerçekleşen çıkış > sipariş > onaylı teklif
        $source = 'idle';
        $d = null;
        foreach (['sale' => 'Stok hareketi', 'order' => 'Sipariş', 'quote' => 'Onaylı teklif'] as $key => $label) {
            if (!empty($demand[$key][$id]) && (float)$demand[$key][$id]['qty_long'] > 0) {
                $d = $demand[$key][$id];
                $source = $label;
                break;
            }
        }

        $qtyRecent = $d ? (float)$d['qty_recent'] : 0.0;
        $qtyMid    = $d ? (float)$d['qty_mid'] : 0.0;
        $qtyLong   = $d ? (float)$d['qty_long'] : 0.0;

        // Günlük talep: 90 gün; hareket yoksa 365 güne yay
        if ($qtyMid > 0) {
            $dailyDemand = $qtyMid / STOCK_LOOKBACK_DAYS;
        } elseif ($qtyLong > 0) {
            $dailyDemand = $qtyLong / STOCK_FALLBACK_DAYS;
        } else {
            $dailyDemand = 0.0;
        }

        $stock = (float)$product['stock_quantity'];
        $leadDays = $leadTimes[$id] ?? $globalLead ?? STOCK_DEFAULT_LEAD_DAYS;
        $cover = $dailyDemand > 0 ? $stock / $dailyDemand : null;

        if ($stock <= 0) {
            $status = 'out';
        } elseif ($cover === null) {
            $status = 'idle';
        } elseif ($cover <= $leadDays) {
            $status = 'critical';
        } elseif ($cover <= $leadDays * 1.5) {
            $status = 'warning';
        } else {
            $status = 'ok';
        }

        $reorderPoint = $dailyDemand * ($leadDays + STOCK_SAFETY_DAYS);
        $incoming = $onOrder[$id] ?? 0.0;
        // Yoldaki açık sipariş miktarı öneriden düşülür.
        $recommended = $dailyDemand > 0 ? max(0, (int)ceil($reorderPoint - $stock - $incoming)) : 0;
        $orderValue = $recommended * (float)$product['cost_price'];

        $previousRate = $qtyMid > $qtyRecent
            ? ($qtyMid - $qtyRecent) / max(1, STOCK_LOOKBACK_DAYS - STOCK_TREND_DAYS)
            : 0.0;
        $trend = $previousRate > 0 ? ($qtyRecent / STOCK_TREND_DAYS - $previousRate) / $previousRate * 100 : null;

        $rows[] = [
            'id'             => $id,
            'stock_code'     => $product['stock_code'],
            'name'           => $product['name'],
            'stock'          => $stock,
            'daily_demand'   => $dailyDemand,
            'demand_source'  => $source,
            'cover_days'     => $cover,
            'lead_days'      => $leadDays,
            'status'         => $status,
            'stockout_date'  => $cover !== null ? $today->modify('+' . (int)floor($cover) . ' days') : null,
            'on_order'       => $incoming,
            'recommended'    => $recommended,
            'order_value'    => $orderValue,
            'trend'          => $trend,
        ];

        $summary[$status]++;
        if (in_array($status, ['out', 'critical', 'warning'], true)) {
            $summary['order_value'] += $orderValue;
        }
        if (in_array($status, ['out', 'critical'], true) && $rows[count($rows) - 1]['stockout_date'] !== null) {
            $date = $rows[count($rows) - 1]['stockout_date'];
            if ($summary['nearest'] === null || $date < $summary['nearest']) {
                $summary['nearest'] = $date;
            }
        }
    }

    // Riskli ürünler üstte: durum ağırlığı + kapsam günü
    $weight = ['out' => 0, 'critical' => 1, 'warning' => 2, 'ok' => 3, 'idle' => 4];
    usort($rows, static function (array $a, array $b) use ($weight): int {
        if ($weight[$a['status']] !== $weight[$b['status']]) {
            return $weight[$a['status']] <=> $weight[$b['status']];
        }

        return ($a['cover_days'] ?? PHP_FLOAT_MAX) <=> ($b['cover_days'] ?? PHP_FLOAT_MAX);
    });

    $leadSource = $leadTimes ? 'urun' : ($globalLead !== null ? 'genel ortalama' : 'varsayılan');

    return ['rows' => $rows, 'summary' => $summary, 'lead_time_source' => $leadSource];
}
