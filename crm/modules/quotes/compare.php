<?php
/**
 * Proars CRM - Teklif Revizyon Karşılaştırma
 *   compare.php?id=5&left=3&right=5
 * İki revizyon arasındaki alan/kalem/toplam/durum farklarını gösterir.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_revisions.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$stmt = $pdo->prepare("SELECT id, quote_no, revision_no FROM quotes WHERE id = ? AND deleted_at IS NULL");
$stmt->execute([$id]);
$quote = $stmt->fetch();

if (!$quote) {
    setFlashMessage('Teklif bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/index.php');
}

$revisions = getQuoteRevisions($pdo, $id);

if (count($revisions) < 2) {
    setFlashMessage('Karşılaştırma için en az iki revizyon gerekli.', 'warning');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $id);
}

$revNumbers = array_map(static fn($r) => (int)$r['revision_no'], $revisions); // yeniden eskiye
$currentRev = (int)($quote['revision_no'] ?: $revNumbers[0]);

// Seçimler: varsayılan olarak son revizyon ile bir önceki
$rightRev = intval($_GET['right'] ?? 0);
if (!in_array($rightRev, $revNumbers, true)) {
    $rightRev = $revNumbers[0];
}

$leftRev = intval($_GET['left'] ?? 0);
if (!in_array($leftRev, $revNumbers, true)) {
    $leftRev = 0;
    foreach ($revNumbers as $num) {
        if ($num < $rightRev) {
            $leftRev = $num;
            break;
        }
    }
    if ($leftRev === 0) {
        $leftRev = $revNumbers[1] ?? $revNumbers[0];
    }
}

$diff = compareQuoteRevisions($pdo, $id, $leftRev, $rightRev);

if (!$diff) {
    setFlashMessage('Revizyonlar karşılaştırılamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $id);
}

$pageTitle = 'Karşılaştırma — ' . $quote['quote_no'];

$changedHeader = array_values(array_filter($diff['header'], static fn($r) => $r['changed']));
$changedItems = array_values(array_filter($diff['items'], static fn($r) => $r['status'] !== 'same'));
$sameItems = array_values(array_filter($diff['items'], static fn($r) => $r['status'] === 'same'));
$changedRelations = array_values(array_filter($diff['relations'], static fn($r) => $r['changed']));

$statusLabel = static function (?string $code): array {
    $info = QUOTE_STATUSES[$code] ?? null;
    return $info
        ? ['label' => $info['label'], 'badge' => $info['badge'], 'icon' => $info['icon']]
        : ['label' => $code ?: '-', 'badge' => 'secondary', 'icon' => 'bi-question'];
};

$deltaText = static function (float $delta, string $currency): string {
    if (abs($delta) < 0.005) {
        return 'Değişmedi';
    }
    return ($delta > 0 ? '+' : '-') . formatMoney(abs($delta), $currency);
};

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-arrow-left-right me-2"></i>Revizyon Karşılaştırma</h1>
        <div class="page-subtitle">
            <?= e($quote['quote_no']) ?> ·
            Rev. <?= $leftRev ?> ile Rev. <?= $rightRev ?> arasındaki farklar
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="view.php?id=<?= $id ?>" class="btn btn-outline-app"><i class="bi bi-file-earmark-text me-1"></i> Teklif</a>
        <a href="revisions.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-clock-history me-1"></i> Revizyonlar</a>
    </div>
</div>

<!-- Revizyon seçimi -->
<div class="card mb-3">
    <div class="card-body">
        <form method="GET" action="compare.php" class="row g-2 align-items-end">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-6 col-md-4">
                <label class="form-label" for="leftRev">Eski Revizyon</label>
                <select class="form-select" name="left" id="leftRev">
                    <?php foreach ($revNumbers as $num): ?>
                        <option value="<?= $num ?>" <?= $num === $leftRev ? 'selected' : '' ?>>
                            Rev. <?= $num ?><?= $num === $currentRev ? ' (güncel)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label" for="rightRev">Yeni Revizyon</label>
                <select class="form-select" name="right" id="rightRev">
                    <?php foreach ($revNumbers as $num): ?>
                        <option value="<?= $num ?>" <?= $num === $rightRev ? 'selected' : '' ?>>
                            Rev. <?= $num ?><?= $num === $currentRev ? ' (güncel)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-app"><i class="bi bi-search me-1"></i> Karşılaştır</button>
                <a href="compare.php?id=<?= $id ?>&left=<?= $rightRev ?>&right=<?= $leftRev ?>" class="btn btn-outline-secondary" title="Tarafları değiştir">
                    <i class="bi bi-arrow-left-right"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Toplam farkları -->
<div class="row g-3 mb-3">
    <?php
    $totalCards = [
        ['label' => 'Ara Toplam', 'key' => 'subtotal'],
        ['label' => 'Toplam KDV', 'key' => 'vat'],
        ['label' => 'Genel Toplam', 'key' => 'grand'],
    ];
    foreach ($totalCards as $card):
        $delta = $diff['totals']['delta'][$card['key']];
        $currency = $diff['totals']['right']['currency'] ?: 'TRY';
    ?>
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <div class="kpi-label"><?= e($card['label']) ?></div>
                <div class="d-flex align-items-baseline gap-2 flex-wrap mt-1">
                    <span class="text-muted" style="font-size:0.88rem; text-decoration: line-through;">
                        <?= formatMoney($diff['totals']['left'][$card['key']], $diff['totals']['left']['currency'] ?: 'TRY') ?>
                    </span>
                    <i class="bi bi-arrow-right text-muted small"></i>
                    <strong style="font-size:1.15rem;"><?= formatMoney($diff['totals']['right'][$card['key']], $currency) ?></strong>
                </div>
                <div class="mt-2">
                    <?php if (abs($delta) < 0.005): ?>
                        <span class="chip muted"><i class="bi bi-dash"></i> Değişmedi</span>
                    <?php else: ?>
                        <span class="chip" style="<?= $delta > 0 ? 'background:#fff1f2;color:#be123c;border-color:rgba(190,18,60,0.18);' : 'background:#ecfdf5;color:#047857;border-color:rgba(4,120,87,0.18);' ?>">
                            <i class="bi bi-arrow-<?= $delta > 0 ? 'up' : 'down' ?>-right"></i>
                            <?= $deltaText($delta, $currency) ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Alan değişiklikleri -->
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-check me-2"></i>Alan Değişiklikleri</span>
        <span class="chip muted"><?= count($changedHeader) ?> fark</span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($changedHeader)): ?>
            <div class="empty-state py-4">
                <div class="empty-state-icon"><i class="bi bi-check2-circle"></i></div>
                <h5>Alan farkı yok</h5>
                <p>Teklif başlığına ait alanlar iki revizyonda aynı.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th style="width:22%;">Alan</th>
                            <th>Rev. <?= $leftRev ?></th>
                            <th>Rev. <?= $rightRev ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($changedHeader as $row): ?>
                        <tr>
                            <td><strong><?= e($row['label']) ?></strong></td>
                            <td class="text-muted">
                                <?php if ($row['type'] === 'money'): ?>
                                    <?= formatMoney((float)$row['left'], $diff['totals']['left']['currency'] ?: 'TRY') ?>
                                <?php elseif ($row['type'] === 'date'): ?>
                                    <?= formatDate($row['left']) ?>
                                <?php elseif ($row['type'] === 'status'): ?>
                                    <?php $st = $statusLabel($row['left']); ?>
                                    <span class="badge badge-status bg-<?= $st['badge'] ?>"><i class="bi <?= $st['icon'] ?> me-1"></i><?= e($st['label']) ?></span>
                                <?php elseif ($row['type'] === 'longtext'): ?>
                                    <?= $row['left'] === '' ? '<span class="fst-italic">boş</span>' : nl2br(e(mb_strimwidth($row['left'], 0, 160, '…'))) ?>
                                <?php else: ?>
                                    <?= $row['left'] === '' ? '<span class="fst-italic">boş</span>' : nl2br(e($row['left'])) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['type'] === 'money'): ?>
                                    <strong><?= formatMoney((float)$row['right'], $diff['totals']['right']['currency'] ?: 'TRY') ?></strong>
                                <?php elseif ($row['type'] === 'date'): ?>
                                    <strong><?= formatDate($row['right']) ?></strong>
                                <?php elseif ($row['type'] === 'status'): ?>
                                    <?php $st = $statusLabel($row['right']); ?>
                                    <span class="badge badge-status bg-<?= $st['badge'] ?>"><i class="bi <?= $st['icon'] ?> me-1"></i><?= e($st['label']) ?></span>
                                <?php elseif ($row['type'] === 'longtext'): ?>
                                    <?= $row['right'] === '' ? '<span class="fst-italic">boş</span>' : nl2br(e(mb_strimwidth($row['right'], 0, 160, '…'))) ?>
                                <?php else: ?>
                                    <?= $row['right'] === '' ? '<span class="fst-italic">boş</span>' : nl2br(e($row['right'])) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Kalem değişiklikleri -->
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-box-seam me-2"></i>Kalemler</span>
        <span class="d-flex gap-1">
            <span class="chip muted"><?= $diff['totals']['left']['items'] ?> → <?= $diff['totals']['right']['items'] ?> kalem</span>
            <span class="chip muted"><?= count($changedItems) ?> fark</span>
        </span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($changedItems)): ?>
            <div class="empty-state py-4">
                <div class="empty-state-icon"><i class="bi bi-check2-circle"></i></div>
                <h5>Kalem farkı yok</h5>
                <p>Ürün, adet ve fiyatlar iki revizyonda aynı.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th>Ürün</th>
                            <th>Değişiklik</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($changedItems as $item): ?>
                        <tr>
                            <td style="min-width:180px;">
                                <strong><?= e($item['name']) ?></strong>
                                <?php if ($item['code'] !== ''): ?>
                                    <div class="text-muted small"><?= e($item['code']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($item['status'] === 'added'): ?>
                                    <span class="badge badge-status bg-success me-2"><i class="bi bi-plus-lg me-1"></i>Eklendi</span>
                                    <span class="small">
                                        <?= (int)$item['right']['quantity'] ?> ×
                                        <?= formatMoney((float)$item['right']['unit_price'], $diff['totals']['right']['currency'] ?: 'TRY') ?>
                                        = <strong><?= formatMoney((float)$item['right']['line_total'], $diff['totals']['right']['currency'] ?: 'TRY') ?></strong>
                                    </span>
                                <?php elseif ($item['status'] === 'removed'): ?>
                                    <span class="badge badge-status bg-danger me-2"><i class="bi bi-dash-lg me-1"></i>Kaldırıldı</span>
                                    <span class="small text-muted">
                                        <?= (int)$item['left']['quantity'] ?> ×
                                        <?= formatMoney((float)$item['left']['unit_price'], $diff['totals']['left']['currency'] ?: 'TRY') ?>
                                        = <?= formatMoney((float)$item['left']['line_total'], $diff['totals']['left']['currency'] ?: 'TRY') ?>
                                    </span>
                                <?php else: ?>
                                    <span class="badge badge-status bg-warning text-dark me-2"><i class="bi bi-pencil me-1"></i>Değişti</span>
                                    <div class="d-flex flex-column gap-1 mt-1">
                                        <?php foreach ($item['changes'] as $field => $ch): ?>
                                            <div class="small">
                                                <span class="text-muted"><?= e($ch['label']) ?>:</span>
                                                <span class="text-muted" style="text-decoration:line-through;">
                                                    <?php if ($field === 'product_name'): ?>
                                                        <?= e($ch['left']) ?>
                                                    <?php elseif (in_array($field, ['quantity', 'discount_rate', 'vat_rate'], true)): ?>
                                                        <?= rtrim(rtrim(number_format((float)$ch['left'], 2, ',', '.'), '0'), ',') ?>
                                                    <?php else: ?>
                                                        <?= formatMoney((float)$ch['left'], $diff['totals']['left']['currency'] ?: 'TRY') ?>
                                                    <?php endif; ?>
                                                </span>
                                                <i class="bi bi-arrow-right mx-1"></i>
                                                <strong>
                                                    <?php if ($field === 'product_name'): ?>
                                                        <?= e($ch['right']) ?>
                                                    <?php elseif (in_array($field, ['quantity', 'discount_rate', 'vat_rate'], true)): ?>
                                                        <?= rtrim(rtrim(number_format((float)$ch['right'], 2, ',', '.'), '0'), ',') ?>
                                                    <?php else: ?>
                                                        <?= formatMoney((float)$ch['right'], $diff['totals']['right']['currency'] ?: 'TRY') ?>
                                                    <?php endif; ?>
                                                </strong>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php if (!empty($sameItems)): ?>
    <div class="card-footer">
        <details>
            <summary class="text-muted small" style="cursor:pointer;">
                Değişmeyen <?= count($sameItems) ?> kalemi göster
            </summary>
            <ul class="list-clean mt-2">
                <?php foreach ($sameItems as $item): ?>
                    <li class="list-row" style="padding-left:0; padding-right:0;">
                        <div class="list-main">
                            <div class="list-title"><?= e($item['name']) ?></div>
                            <div class="list-meta"><?= (int)$item['right']['quantity'] ?> × <?= formatMoney((float)$item['right']['unit_price'], $diff['totals']['right']['currency'] ?: 'TRY') ?></div>
                        </div>
                        <div class="list-value text-muted"><?= formatMoney((float)$item['right']['line_total'], $diff['totals']['right']['currency'] ?: 'TRY') ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    </div>
    <?php endif; ?>
</div>

<!-- İlişki değişiklikleri -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-paperclip me-2"></i>Dipnot / Belge / Yetkili</span>
        <span class="chip muted"><?= count($changedRelations) ?> değişiklik</span>
    </div>
    <div class="card-body">
        <?php if (empty($changedRelations)): ?>
            <p class="text-muted mb-0 small"><i class="bi bi-check2 me-1"></i>Dipnot, belge ve yetkili listeleri aynı.</p>
        <?php else: ?>
            <div class="row g-3">
                <?php foreach ($changedRelations as $key => $rel): ?>
                <div class="col-md-4">
                    <h6 class="text-muted mb-2"><?= e($rel['label']) ?></h6>
                    <?php if (empty($rel['added']) && empty($rel['removed'])): ?>
                        <span class="text-muted small">Liste sırası değişti</span>
                    <?php endif; ?>
                    <?php foreach ($rel['added'] as $val): ?>
                        <div class="small mb-1"><span class="badge badge-status bg-success me-1"><i class="bi bi-plus-lg"></i></span><?= e(mb_strimwidth($val, 0, 90, '…')) ?></div>
                    <?php endforeach; ?>
                    <?php foreach ($rel['removed'] as $val): ?>
                        <div class="small mb-1 text-muted"><span class="badge badge-status bg-danger me-1"><i class="bi bi-dash-lg"></i></span><span style="text-decoration:line-through;"><?= e(mb_strimwidth($val, 0, 90, '…')) ?></span></div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
