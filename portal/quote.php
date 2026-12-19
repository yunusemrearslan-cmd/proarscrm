<?php
/**
 * Proars CRM - Portal teklif detayı
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('quotes', 'view');
$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

$quote = $id > 0 ? portalQuote($pdo, $id, (int)$user['customer_id']) : null;

if (!$quote) {
    http_response_code(404);
    portalHeader('Teklif bulunamadı', 'quotes');
    ?>
    <div class="card">
        <div class="card-body p-5 text-center">
            <i class="bi bi-search display-5 d-block mb-2 text-muted opacity-50"></i>
            <h2 class="h5">Teklif bulunamadı</h2>
            <p class="text-muted small mb-3">Bu teklif hesabınıza ait değil veya kaldırılmış.</p>
            <a href="quotes.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Tekliflere dön</a>
        </div>
    </div>
    <?php
    portalFooter();
    exit;
}

[$label, $badge] = portalQuoteStatus((string)$quote['status']);
$dualTotal = quoteDualTotal($quote);

portalHeader('Teklif ' . $quote['quote_no'], 'quotes');
?>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
    <div>
        <h1 class="h4 mb-1"><?= e($quote['quote_no']) ?> <span class="badge bg-<?= e($badge) ?> align-middle"><?= e($label) ?></span></h1>
        <div class="text-muted small">
            Tarih: <?= date('d.m.Y', strtotime($quote['quote_date'])) ?>
            <?php if ($quote['validity_date']): ?> · Geçerlilik: <?= date('d.m.Y', strtotime($quote['validity_date'])) ?><?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="quote_pdf.php?id=<?= (int)$quote['id'] ?>" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">
            <i class="bi bi-file-earmark-pdf me-1"></i>PDF indir
        </a>
        <a href="quotes.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Geri</a>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Ürün / Hizmet</th>
                        <th class="text-end">Miktar</th>
                        <th class="text-end">Birim fiyat</th>
                        <th class="text-end">KDV</th>
                        <th class="text-end">Tutar</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($quote['items'])): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Kalem bulunmuyor.</td></tr>
                <?php endif; ?>
                <?php foreach ($quote['items'] as $item): ?>
                    <tr>
                        <td><?= e($item['product_name']) ?></td>
                        <td class="text-end"><?= rtrim(rtrim(number_format((float)$item['quantity'], 2, ',', '.'), '0'), ',') ?></td>
                        <td class="text-end text-nowrap"><?= formatMoney((float)$item['unit_price'], (string)$quote['currency']) ?></td>
                        <td class="text-end"><?= rtrim(rtrim(number_format((float)$item['vat_rate'], 2, ',', '.'), '0'), ',') ?>%</td>
                        <td class="text-end text-nowrap"><?= formatMoney((float)$item['line_total'], (string)$quote['currency']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer bg-white">
        <div class="d-flex flex-column align-items-end gap-1 small">
            <div>Ara toplam: <span class="text-nowrap"><?= formatMoney((float)$quote['subtotal'], (string)$quote['currency']) ?></span></div>
            <div>KDV: <span class="text-nowrap"><?= formatMoney((float)$quote['total_vat'], (string)$quote['currency']) ?></span></div>
            <div class="fw-bold fs-6">Genel toplam: <span class="text-nowrap"><?= formatMoney((float)$quote['grand_total'], (string)$quote['currency']) ?></span></div>
            <?php if ($dualTotal !== null): ?>
                <div class="text-muted">
                    <?= e($quote['second_currency']) ?> karşılığı:
                    <span class="text-nowrap"><?= formatMoney($dualTotal, (string)$quote['second_currency']) ?></span>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php portalFooter(); ?>
