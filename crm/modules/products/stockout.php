<?php
/**
 * Proars CRM - Stok Tükenme Tahmini
 *
 * Ürün bazında günlük talep, tedarik süresi ve mevcut stoktan kapsam günü
 * ve tahmini tükenme tarihi üretir; sipariş önerisi verir.
 * Hesaplama crm/includes/stock_forecast.php içindedir.
 */
$pageTitle = 'Stok Tükenme Tahmini';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$canSeeCost = canViewCosts();
require_once INCLUDES_PATH . 'stock_forecast.php';

$pdo = getDBConnection();
$forecast = stockoutForecast($pdo);
$rows = $forecast['rows'];
$summary = $forecast['summary'];
$currency = getSetting('default_currency', 'TRY');

$onlyRisk = !empty($_GET['only']) && $_GET['only'] === 'risk';
$visible = $onlyRisk
    ? array_values(array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['out', 'critical', 'warning'], true)))
    : $rows;

$money = static fn(float $value): string => number_format($value, 2, ',', '.') . ' ' . $currency;
$statusMeta = [
    'out'      => ['Stok yok', 'bg-danger'],
    'critical' => ['Kritik', 'bg-danger'],
    'warning'  => ['Uyarı', 'bg-warning text-dark'],
    'ok'       => ['Yeterli', 'bg-success'],
    'idle'     => ['Veri yok', 'bg-secondary'],
];

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-graph-down-arrow me-2"></i>Stok Tükenme Tahmini</h1>
        <div class="page-subtitle">
            Günlük talep · tedarik süresi · mevcut stok &nbsp;|&nbsp; tedarik süresi kaynağı: <?= e($forecast['lead_time_source']) ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="stockout.php?<?= $onlyRisk ? '' : 'only=risk' ?>" class="btn btn-outline-secondary">
            <i class="bi bi-funnel me-1"></i> <?= $onlyRisk ? 'Tüm ürünler' : 'Sadece riskli' ?>
        </a>
        <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Ürünler</a>
    </div>
</div>

<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));">
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-danger"><i class="bi bi-exclamation-octagon"></i></span>
            <span class="chip muted">Aksiyon</span>
        </div>
        <div class="kpi-label">Kritik Ürün</div>
        <div class="kpi-value"><?= (int)($summary['out'] + $summary['critical']) ?></div>
        <div class="kpi-foot"><span><?= (int)$summary['out'] ?> stokta yok · <?= (int)$summary['critical'] ?> tükeniyor</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-hourglass-split"></i></span>
            <span class="chip muted">Yaklaşan</span>
        </div>
        <div class="kpi-label">Uyarı</div>
        <div class="kpi-value"><?= (int)$summary['warning'] ?></div>
        <div class="kpi-foot"><span>Tedarik süresi × 1,5 altında</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-calendar-x"></i></span>
            <span class="chip muted">Tahmin</span>
        </div>
        <div class="kpi-label">En Yakın Tükenme</div>
        <div class="kpi-value" style="font-size:1.25rem;">
            <?= $summary['nearest'] ? e($summary['nearest']->format('d.m.Y')) : '—' ?>
        </div>
        <div class="kpi-foot"><span>Kritik ürünler içinde</span></div>
    </div>
    <?php if ($canSeeCost): ?>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-violet"><i class="bi bi-cart-plus"></i></span>
            <span class="chip muted">Öneri</span>
        </div>
        <div class="kpi-label">Sipariş Tutarı</div>
        <div class="kpi-value"><?= e($money((float)$summary['order_value'])) ?></div>
        <div class="kpi-foot"><span>Maliyet bedeliyle</span></div>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($visible)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-check2-circle"></i></div>
                <h5><?= $onlyRisk ? 'Riskli ürün yok' : 'Ürün bulunamadı' ?></h5>
                <p><?= $onlyRisk ? 'Mevcut stok ve talep hızına göre yakın vadede tükenme öngörülmüyor.' : 'Aktif ürün kaydı bulunmuyor.' ?></p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Ürün</th>
                            <th class="text-end">Stok</th>
                            <th class="text-end">Yolda</th>
                            <th class="text-end">Günlük Talep</th>
                            <th class="text-end">Kapsam</th>
                            <th class="text-end">Tedarik</th>
                            <th class="text-end">Tahmini Tükenme</th>
                            <th class="text-end">Reorder Point</th>
                            <th class="text-end">Önerilen Sipariş</th>
                            <?php if ($canSeeCost): ?>
                            <th class="text-end">Tutar</th>
                            <?php endif; ?>
                            <th class="text-end">Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($visible as $row): ?>
                        <?php [$label, $badge] = $statusMeta[$row['status']]; ?>
                        <tr>
                            <td>
                                <a href="view.php?id=<?= (int)$row['id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= e($row['name']) ?>
                                </a>
                                <div class="small text-muted">
                                    <?= e($row['stock_code']) ?> · <?= e($row['demand_source']) ?>
                                    <?php if ($row['trend'] !== null): ?>
                                        · talep
                                        <span class="<?= $row['trend'] >= 0 ? 'text-danger' : 'text-success' ?>">
                                            <?= $row['trend'] >= 0 ? '↑' : '↓' ?>%<?= number_format(abs($row['trend']), 0, ',', '.') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-end fw-semibold"><?= number_format($row['stock'], 0, ',', '.') ?></td>
                            <td class="text-end"><?= $row['on_order'] > 0 ? number_format($row['on_order'], 0, ',', '.') : '—' ?></td>
                            <td class="text-end">
                                <?= $row['daily_demand'] > 0 ? number_format($row['daily_demand'], 2, ',', '.') : '—' ?>
                            </td>
                            <td class="text-end">
                                <?= $row['cover_days'] === null ? '—' : number_format($row['cover_days'], 0, ',', '.') . ' gün' ?>
                            </td>
                            <td class="text-end"><?= (int)$row['lead_days'] ?> gün</td>
                            <td class="text-end">
                                <?= $row['stockout_date'] ? e($row['stockout_date']->format('d.m.Y')) : '—' ?>
                            </td>
                            <td class="text-end fw-semibold">
                                <?= $row['reorder_point'] > 0 ? number_format($row['reorder_point'], 2, ',', '.') : '—' ?>
                            </td>
                            <td class="text-end fw-semibold">
                                <?= $row['recommended'] > 0 ? number_format($row['recommended'], 0, ',', '.') . ' adet' : '—' ?>
                            </td>
                            <td class="text-end">
                                <form method="POST" action="create_po.php" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="product_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="quantity" value="<?= $row['recommended'] ?>">
                                    <input type="hidden" name="product_name" value="<?= e($row['name']) ?>">
                                    <input type="hidden" name="product_code" value="<?= e($row['stock_code']) ?>">
                                    <button type="submit" class="btn btn-sm btn-app" title="Önerilen miktarla PO oluştur">
                                        <i class="bi bi-cart-plus"></i> PO
                                    </button>
                                </form>
                            </td>
                            <?php if ($canSeeCost): ?>
                            <td class="text-end"><?= $row['order_value'] > 0 ? e($money($row['order_value'])) : '—' ?></td>
                            <?php endif; ?>
                            <td class="text-end"><span class="badge <?= $badge ?>"><?= e($label) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mt-3">
    <div class="card-body small text-muted">
        <strong>Model:</strong> Günlük talep, son <?= STOCK_LOOKBACK_DAYS ?> gündeki çıkışın güne yayılmasıyla bulunur
        (<?= STOCK_LOOKBACK_DAYS ?> günde hareket yoksa <?= STOCK_FALLBACK_DAYS ?> günlük pencere kullanılır).
        Çıkış kaynağı sırayla <code>stock_movements(sale)</code> → <code>order_items</code> → onaylı <code>quote_items</code>'dir.
        Kapsam = stok / günlük talep; tahmini tükenme = bugün + kapsam.
        Tedarik süresi, ürünün satın alma siparişlerinde <code>expected_delivery − order_date</code> ortalamasıdır;
        veri yoksa genel ortalama, o da yoksa <?= STOCK_DEFAULT_LEAD_DAYS ?> gün varsayılır.
        Önerilen sipariş = günlük talep × (tedarik süresi + <?= STOCK_SAFETY_DAYS ?> gün emniyet) − mevcut stok − yoldaki açık sipariş.
        "Yolda", <code>pending</code>/<code>confirmed</code> durumundaki satın alma siparişlerinin henüz teslim alınmamış miktarıdır.
        Talep verisi olmayan ürünler "veri yok" olarak işaretlenir ve sipariş önerisi üretmez.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
