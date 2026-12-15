<?php
/** 
 * Proars CRM - Tedarikçi Detay Sayfası
 * Vendor detail screen showing vendor info, outstanding POS and risk data
 * Built on top of vw_vendor_summary, vw_outstanding_pos and vw_vendor_risk
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

// Vendor name from GET parameter
$vendorName = mb_substr(trim((string)($_GET['vendor'] ?? '')), 0, 100);

if ($vendorName === '') {
    setFlashMessage('Tedarikçi adı belirtilmemiş.', 'danger');
    redirect(BASE_URL . 'modules/purchase/vendors.php');
}

// -----------------------------------------------------------
// 1) Vendor summary from vw_vendor_summary
// -----------------------------------------------------------
$stmt = $pdo->prepare("
    SELECT s.vendor_name, s.contact_name, s.phone, s.email,
           s.currency
     FROM vw_vendor_summary s
     WHERE s.vendor_name = ?
     ORDER BY s.currency
           s.total_purchase_orders, s.open_po_count, s.received_po_count,
           s.cancelled_po_count, s.total_spent, s.avg_order_value,
           s.last_po_date
    FROM vw_vendor_summary s
    WHERE s.vendor_name = ?
");
$stmt->execute([$vendorName]);
$vendorRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$totalSpentAllCurrencies = 0;
$currencyBreakdown = [];
foreach ($vendorRows as $vr) {
    $totalSpentAllCurrencies += (float)$vr["total_spent"] ?? 0;
    $currencyBreakdown[$vr["currency"]] = ($currencyBreakdown[$vr["currency"]] ?? 0) + (float)$vr["total_spent"] ?? 0;
}
$vendor = $vendorRows[0];

if (!$vendor) {
    setFlashMessage('Belirtilen tedarikçi bulunamadı: ' . e($vendorName), 'danger');
    redirect(BASE_URL . 'modules/purchase/vendors.php');
}

// -----------------------------------------------------------
// 2) Outstanding POS from vw_outstanding_pos
// -----------------------------------------------------------
$stmt = $pdo->prepare("
    SELECT po_number, po_status, po_date, expected_delivery_date,
           currency, po_total, days_since_order, priority_status
    FROM vw_outstanding_pos
    WHERE vendor_name = ?
      AND deleted_at IS NULL
    ORDER BY 
        CASE po_status 
            WHEN 'pending' THEN 1 
            WHEN 'confirmed' THEN 2 
            WHEN 'received' THEN 3 
            WHEN 'cancelled' THEN 4 
            ELSE 5 
        END,
        po_date DESC
    LIMIT 20
");
$stmt->execute([$vendorName]);
$outstandingPos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// -----------------------------------------------------------
// 3) Risk info from vw_vendor_risk
// -----------------------------------------------------------
$stmt = $pdo->prepare("
    SELECT risk_score_10, financial_exposure_level, overdue_invoice_count,
           payment_flag
    FROM vw_vendor_risk
    WHERE vendor_name = ?
");
$stmt->execute([$vendorName]);
$risk = $stmt->fetch(PDO::FETCH_ASSOC);

// -----------------------------------------------------------
// Risk band function
// -----------------------------------------------------------
function vendorRiskBand(float $score): array
{
    if ($score >= 7) { return ['Yüksek (7.0+)', 'risk-pill risk-high'];}
    if ($score >= 3) { return ['Orta (3.0 – 6.9)', 'risk-pill risk-medium'];}
    return ['Düşük (< 3.0)', 'risk-pill risk-low'];
}
?>

<?php
$riskBand = ['label' => 'Bilinmiyor', 'class' => 'risk-pill risk-medium'];
if ($risk && is_numeric($risk['risk_score_10'])) {
    [$riskBand['label'], $riskBand['class']] = vendorRiskBand((float)$risk['risk_score_10']);
}
$pageTitle = 'Tedarikçi Detay: ' . e($vendorName);
include INCLUDES_PATH . 'header.php';
?>

<div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h1><i class="bi bi-shop me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Tedarikçi detay bilgileri · vw_vendor_summary, vw_outstanding_pos, vw_vendor_risk</div>
    </div>
    <div>
        <a href="<?= e(BASE_URL) ?>modules/purchase/vendors.php" class="btn btn-outline-app">
            <i class="bi bi-arrow-left me-1"></i>Tedarikçilere Dön
        </a>
    </div>
</div>

<div class="row g-4">

    <!-- Vendor Summary Card -->
    <div class="col-12 col-md-6">
        <div class="card">
            <div class="card-header">
                <h5>Tedarikçi Bilgileri</h5>
            </div>
            <div class="card-body">
                <p><strong>Tedarikçi:</strong> <?= e($vendor['vendor_name']) ?></p>
                <p><strong>Toplam PO:</strong> <?= (int)$vendor['total_purchase_orders'] ?></p>
                <p><strong>Açık PO:</strong> <?= (int)$vendor['open_po_count'] ?></p>
                <p><strong>Teslim alınan PO:</strong> <?= (int)$vendor['received_po_count'] ?></p>
                <p><strong>İptal edilmiş PO:</strong> <?= (int)$vendor['cancelled_po_count'] ?></p>
                <p><strong>Toplam Harcama:</strong> 
                    <?= number_format((float)$vendor['total_spent'], 2, ',', '.') ?> 
                    <?= isset($vendor['currency']) ? '(' . e($vendor['currency']) . ')' : '' ?></p>
                <p><strong>Ortalama PO:</strong> 
                    <?= $vendor['avg_order_value'] === null ? '—' : number_format((float)$vendor['avg_order_value'], 2, ',', '.') ?></p>
                <p><strong>Son PO Tarihi:</strong> 
                    <?= $vendor['last_po_date'] ? substr((string)$vendor['last_po_date'], 0, 10) : '—' ?></p>
                <hr>
                <p><strong>İletişim:</strong></p>
                <ul class="mb-0">
                    <?php if ($vendor['contact_name']): ?><li><strong>İletişim:</strong> <?= e($vendor['contact_name']) ?></li><?php endif; ?>
                    <?php if ($vendor['phone']): ?><li><strong>Telefon:</strong> <?= e($vendor['phone']) ?></li><?php endif; ?>
                    <?php if ($vendor['email']): ?><li><strong>E-posta:</strong> <a href="mailto:<?= e($vendor['email']) ?>"><?= e($vendor['email']) ?></a></li><?php endif; ?>
                </ul>
            </div>
        </div>
    </div>

    <!-- Per-Currency Spending Breakdown -->
    <div class="col-12">
        <div class="card">
            <div class="card-header"><h5>Tedarikçinin Para Birimi Bazlı Harcama</h5></div>
            <div class="card-body">
                <p class="text-muted small">
                    Tedarikçi harcamaları para birimi bazında ayrı ayrı gösterilmektedir; her çift (tedarikçi + para birimi) kendi satırında toplam harcamasını gösterir.
                </p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Para Birimi</th><th>Toplam PO</th><th>Toplam Harcama</th><th>Ortalama PO</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($vendorRows as $vr): ?>
                            <tr>
                                <td>$vr["currency"] <span class="badge bg-secondary small">$vr["total_purchase_orders"]</span></td>
                                <td class="text-end">number_format((float)$vr["total_spent"], 2, ",", ".")</td>
                                <td class="text-end">number_format((float)$vr["total_spent"], 2, ",", ".")</td>
                                <td class="text-end">$vr["avg_order_value"] !== null ? number_format((float)$vr["avg_order_value"], 2, ",", ".") : "—"</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Outstanding POS Card -->
    <div class="col-12 col-md-6">
        <div class="card">
            <div class="card-header">
                <h5>AKİN Açık Satın Alma Siparişleri</h5>
                <span class="text-muted small">Toplam: (int)count($outstandingPos) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($outstandingPos)): ?>
                    <div class="empty-state text-center">
                        <i class="bi bi-file-text me-2"></i>Açık PO yok
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 small">
                            <thead>
                                <tr>
                                    <th>PO No</th>
                                    <th>Durum</th>
                                    <th>Tarih</th>
                                    <th>Teslim</th>
                                    <th class="text-end">Tutar</th>
                                    <th>Gecikme</th>
                                    <th>Öncelik</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($outstandingPos as $po): ?>
                                <tr>
                                    <td><?= e($po['po_number']) ?></td>
                                    <td><span class="badge bg-<?= match($po['po_status']) {
                                        'pending' => 'warning',
                                        'confirmed' => 'info',
                                        'received' => 'success',
                                        'cancelled' => 'danger',
                                        default => 'secondary',
                                    } ?>"><?= e(poStatuses()[$po['po_status']] ?? $po['po_status']) ?></span></td>
                                    <td><?= formatDate($po['po_date'], 'd.m.Y') ?></td>
                                    <td><?= $po['expected_delivery_date'] ? formatDate($po['expected_delivery_date'], 'd.m.Y') : '—' ?></td>
                                    <td class="text-end"><?= number_format((float)$po['po_total'], 2, ',', '.') ?></td>
                                    <td class="text-end"><?= number_format((float)$po['days_since_order'] ?? 0, 0, ',', '.') ?> gün</td>
                                    <td class="text-end"><?= e($po['priority_status'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<!-- Risk Section -->
<div class="row g-4 mt-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Risk Değerlendirmesi</span>
                <span class="badge <?= e($riskBand['class']) ?>"><?= e($riskBand['label']) ?></span>
            </div>
            <div class="card-body">
                <p><strong>Risk Skoru:</strong> <?= is_numeric($risk['risk_score_10']) ? number_format((float)$risk['risk_score_10'], 1, ',', '.') : '—' ?></p>
                <p><strong>Finansal exposure:</strong> <?= e($risk["financial_exposure_level"] ?? "—") ?></p>
<h6>Para Birimi Bağlı Risk</h6>
<div class="row g-2">
    <?php foreach ($currencyRisk as $cur => $cr): ?>
        <div class="col-6 small">
            <span>$cur</span>
            <span class="badge $cr["class"] me-1">$cr["label"]</span>
        </div>
    <?php endforeach; ?>
</div>
                <p><strong>Geçmiş fatura sayısı:</strong> <?= (int)($risk['overdue_invoice_count'] ?? 0) ?></p>
                <p><strong>Ödeme durumu:</strong> <?= e($risk['payment_flag'] ?? '—') ?></p>
                <hr>
                <p class="text-muted small">
                    Risk skoru 0-10 ölçeğindedir: 7+yüksek, 3-7 orta, altı düşük. Bileşenler: harcama kademesi + açık PO sayısı + vadesi geçmiş fatura sayısı.
                    Financial exposure level, aşırı gecikmeli fatura sayısı ve ödeme flag bilgilerini içerir.
                    
                    <small class="text-muted">Gecikme oranı (delay_rate_pct) açık PO"larin 30+ gün içinde kalma oranını gösterir; fatura gecikmesi ile aynı değildir. Her metrik tedarikçi hakkında farklı bir story racconeder.</small>
                </p>
            </div>
        </div>
    </div>
</div>

<?php include INCLUDES_PATH . 'footer.php'; ?>