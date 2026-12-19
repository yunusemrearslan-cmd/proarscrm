<?php
/**
 * Proars CRM - Portal teklif listesi
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('quotes', 'view');
$pdo = getDBConnection();
$quotes = portalQuoteList($pdo, (int)$user['customer_id']);

portalHeader('Teklifler', 'quotes');
?>

<div class="d-flex flex-wrap justify-content-between align-items-end mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1">Teklifler</h1>
        <div class="text-muted small"><?= count($quotes) ?> teklif</div>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($quotes)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-file-earmark-text display-5 d-block mb-2 opacity-50"></i>
                Henüz teklif bulunmuyor.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Teklif No</th>
                            <th>Tarih</th>
                            <th>Geçerlilik</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                            <th class="text-end">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($quotes as $quote): ?>
                        <?php [$label, $badge] = portalQuoteStatus((string)$quote['status']); ?>
                        <tr>
                            <td class="fw-semibold"><?= e($quote['quote_no']) ?></td>
                            <td class="small text-nowrap"><?= date('d.m.Y', strtotime($quote['quote_date'])) ?></td>
                            <td class="small text-nowrap">
                                <?= $quote['validity_date'] ? date('d.m.Y', strtotime($quote['validity_date'])) : '-' ?>
                            </td>
                            <td class="text-end text-nowrap"><?= formatMoney((float)$quote['grand_total'], (string)$quote['currency']) ?></td>
                            <td><span class="badge bg-<?= e($badge) ?>"><?= e($label) ?></span></td>
                            <td class="text-end text-nowrap">
                                <a href="quote.php?id=<?= (int)$quote['id'] ?>" class="btn btn-sm btn-outline-secondary">Görüntüle</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php portalFooter(); ?>
