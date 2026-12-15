<?php
/**
 * Proars CRM - Teklif Revizyon Geçmişi
 *   revisions.php?id=5          → revizyon listesi
 *   revisions.php?id=5&rev=3    → 3. revizyonun salt okunur detayı
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quote_revisions.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);
$revNo = intval($_GET['rev'] ?? 0);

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
$revision = $revNo > 0 ? getQuoteRevision($pdo, $id, $revNo) : null;

if ($revNo > 0 && !$revision) {
    setFlashMessage('Revizyon bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/quotes/revisions.php?id=' . $id);
}

$pageTitle = 'Revizyonlar — ' . $quote['quote_no'];

/**
 * Snapshot içindeki müşteri bilgisinden görüntülenecek adı üretir.
 */
function revisionCustomerName(?array $customer): string
{
    if (!$customer) return '-';
    if (($customer['customer_type'] ?? '') === 'corporate') {
        return $customer['company_name'] ?? '-';
    }
    return trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header no-print">
    <div>
        <h1><i class="bi bi-clock-history me-2"></i>Revizyon Geçmişi</h1>
        <div class="page-subtitle">
            <?= e($quote['quote_no']) ?> — <?= count($revisions) ?> revizyon
            <?php if (!empty($quote['revision_no'])): ?>
                <span class="badge bg-secondary badge-status ms-2">Güncel: Rev. <?= (int)$quote['revision_no'] ?></span>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Teklife Dön</a>
        <?php if (count($revisions) >= 2): ?>
            <a href="compare.php?id=<?= $id ?>" class="btn btn-outline-app"><i class="bi bi-arrow-left-right me-1"></i> Karşılaştır</a>
        <?php endif; ?>
        <a href="form.php?id=<?= $id ?>" class="btn btn-app"><i class="bi bi-pencil me-1"></i> Düzenle</a>
    </div>
</div>

<?php if (empty($revisions)): ?>
    <div class="card">
        <div class="card-body">
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-clock-history"></i></div>
                <h5>Henüz revizyon yok</h5>
                <p>Teklif ilk kez düzenlendiğinde mevcut hali Rev. 1 olarak saklanır ve her kayıt yeni bir revizyon oluşturur.</p>
            </div>
        </div>
    </div>
<?php else: ?>

    <!-- Revizyon Listesi -->
    <div class="card mb-4 no-print">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-list-ol me-2"></i>Revizyonlar</span>
            <span class="text-muted small fw-normal">
                <i class="bi bi-arrow-counterclockwise me-1"></i>Geri dönülen hâl yeni revizyon olarak eklenir, geçmiş silinmez.
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th>Revizyon</th>
                            <th>Tarih</th>
                            <th>Kaydeden</th>
                            <th>Durum</th>
                            <th class="text-center">Kalem</th>
                            <th class="text-nowrap text-end">Genel Toplam</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($revisions as $r): ?>
                        <tr <?= ($revNo === (int)$r['revision_no']) ? 'class="table-active"' : '' ?>>
                            <td>
                                <strong>Rev. <?= (int)$r['revision_no'] ?></strong>
                                <?php if ((int)$r['revision_no'] === (int)($quote['revision_no'] ?? 0)): ?>
                                    <span class="badge bg-primary badge-status ms-1">Güncel</span>
                                <?php endif; ?>
                            </td>
                            <td><?= formatDate($r['created_at'], 'd.m.Y H:i') ?></td>
                            <td><?= e($r['user_name'] ?? '-') ?></td>
                            <td>
                                <?php $st = QUOTE_STATUSES[$r['status']] ?? null; ?>
                                <?php if ($st): ?>
                                    <span class="badge badge-status bg-<?= $st['badge'] ?>"><i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?></span>
                                <?php else: ?>
                                    <span class="text-muted"><?= e((string)$r['status']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center"><?= (int)$r['item_count'] ?></td>
                            <td class="text-nowrap text-end"><strong><?= formatMoney((float)$r['grand_total'], $r['currency'] ?: 'TRY') ?></strong></td>
                            <td class="text-center text-nowrap">
                                <a href="revisions.php?id=<?= $id ?>&rev=<?= (int)$r['revision_no'] ?>"
                                   class="btn btn-sm btn-outline-secondary" title="Bu revizyonu görüntüle">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <?php if ((int)$r['revision_no'] !== (int)($quote['revision_no'] ?? 0)): ?>
                                <form method="POST" action="restore_revision.php" class="d-inline"
                                      onsubmit="return confirm('Rev. <?= (int)$r['revision_no'] ?> içeriği teklife uygulanacak ve yeni bir revizyon oluşturulacak.\n\nGeçmiş silinmez, mevcut hâl de kayıtlı kalır. Devam edilsin mi?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="quote_id" value="<?= $id ?>">
                                    <input type="hidden" name="rev" value="<?= (int)$r['revision_no'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-app" title="Bu revizyona geri dön">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($revision):
        $d = $revision['data'];
        $rq = $d['quote'] ?? [];
        $rc = $d['customer'] ?? null;
        $ritems = $d['items'] ?? [];
        $rfootnotes = $d['footnotes'] ?? [];
        $rcontacts = $d['contacts'] ?? [];
        $rdocuments = $d['documents'] ?? [];
        $rCurrency = $rq['currency'] ?? ($revision['currency'] ?: 'TRY');

        $rSubtotal = 0.0;
        $rDiscount = 0.0;
        $rVat = 0.0;
        $rGrand = 0.0;
        $vatGroups = [];
        foreach ($ritems as $it) {
            $lineSub = (float)$it['unit_price'] * (int)$it['quantity'];
            $discAmt = isset($it['discount_amount']) && (float)$it['discount_amount'] > 0
                ? (float)$it['discount_amount']
                : $lineSub * ((float)($it['discount_rate'] ?? 0) / 100);
            $discSub = $lineSub - $discAmt;
            $lineVat = isset($it['line_vat']) && (float)$it['line_vat'] > 0
                ? (float)$it['line_vat']
                : $discSub * ((float)($it['vat_rate'] ?? 0) / 100);

            $rSubtotal += $lineSub;
            $rDiscount += $discAmt;
            $rVat += $lineVat;

            if ((float)($it['vat_rate'] ?? 0) > 0) {
                $key = number_format((float)$it['vat_rate'], 0);
                $vatGroups[$key] = ($vatGroups[$key] ?? 0) + $lineVat;
            }
        }
        $rGrand = $rSubtotal - $rDiscount + $rVat;
    ?>
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span>
                <i class="bi bi-file-earmark-text me-2"></i>Rev. <?= (int)$revision['revision_no'] ?> — Salt Okunur Görünüm
                <?php if (!empty($d['restored_from'])): ?>
                    <span class="badge bg-info badge-status ms-2">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Rev. <?= (int)$d['restored_from'] ?>'den geri yüklendi
                    </span>
                <?php endif; ?>
            </span>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge bg-warning text-dark"><i class="bi bi-lock me-1"></i>Değiştirilemez kayıt</span>
                <?php if ((int)$revision['revision_no'] !== (int)($quote['revision_no'] ?? 0)): ?>
                    <a href="compare.php?id=<?= $id ?>&left=<?= (int)$revision['revision_no'] ?>&right=<?= (int)($quote['revision_no'] ?: $revision['revision_no']) ?>"
                       class="btn btn-sm btn-outline-app">
                        <i class="bi bi-arrow-left-right me-1"></i>Güncel revizyonla karşılaştır
                    </a>
                <?php endif; ?>
                <?php if ((int)$revision['revision_no'] !== (int)($quote['revision_no'] ?? 0)): ?>
                <form method="POST" action="restore_revision.php" class="d-inline"
                      onsubmit="return confirm('Rev. <?= (int)$revision['revision_no'] ?> içeriği teklife uygulanacak ve yeni bir revizyon oluşturulacak.\n\nGeçmiş silinmez, mevcut hâl de kayıtlı kalır. Devam edilsin mi?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="quote_id" value="<?= $id ?>">
                    <input type="hidden" name="rev" value="<?= (int)$revision['revision_no'] ?>">
                    <button type="submit" class="btn btn-sm btn-app">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Bu revizyona geri dön
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body p-4">
            <div class="row mb-4">
                <div class="col-md-6">
                    <h5 class="mb-1"><?= e($rq['quote_no'] ?? $quote['quote_no']) ?></h5>
                    <div class="text-muted small">Müşteri: <?= e(revisionCustomerName($rc)) ?></div>
                    <?php if (!empty($rc['address'])): ?>
                        <div class="text-muted small"><?= e($rc['address']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($rc['city'])): ?>
                        <div class="text-muted small"><?= e($rc['city']) ?><?= !empty($rc['district']) ? ' / ' . e($rc['district']) : '' ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-md-6">
                    <div class="p-3 rounded" style="background:#f8f9fa;">
                        <div class="row text-center">
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block">Revizyon</small>
                                <strong><?= (int)$revision['revision_no'] ?></strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block">Teklif Tarihi</small>
                                <strong><?= formatDate($rq['quote_date'] ?? null) ?></strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block">Geçerlilik</small>
                                <strong><?= formatDate($rq['validity_date'] ?? null) ?></strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block">Durum</small>
                                <strong><?= e(QUOTE_STATUSES[$rq['status'] ?? '']['label'] ?? (string)($rq['status'] ?? '-')) ?></strong>
                            </div>
                        </div>
                        <div class="text-muted small text-center mt-2">
                            Kaydedildi: <?= formatDate($revision['created_at'], 'd.m.Y H:i') ?> · <?= e($revision['user_name'] ?? '-') ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="table-responsive mb-4">
                <table class="table table-app">
                    <thead>
                        <tr>
                            <th>Ürün</th>
                            <th class="text-end">B.Fiyat</th>
                            <th class="text-center">Miktar</th>
                            <th class="text-end">İsk.%</th>
                            <th class="text-end">Tutar (KDV Hariç)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ritems as $it): ?>
                        <tr>
                            <td>
                                <strong><?= e($it['product_name']) ?></strong>
                                <?php if (!empty($it['stock_code'])): ?>
                                    <div class="text-muted small"><?= e($it['stock_code']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end"><?= formatMoney((float)$it['unit_price'], $rCurrency) ?></td>
                            <td class="text-center"><?= (int)$it['quantity'] ?></td>
                            <td class="text-end"><?= number_format((float)($it['discount_rate'] ?? 0), 2, ',', '.') ?></td>
                            <td class="text-end">
                                <?php
                                $lineSub = (float)$it['unit_price'] * (int)$it['quantity'];
                                $discAmt = (float)($it['discount_amount'] ?? 0);
                                if ($discAmt <= 0) $discAmt = $lineSub * ((float)($it['discount_rate'] ?? 0) / 100);
                                echo formatMoney($lineSub - $discAmt, $rCurrency);
                                ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="row justify-content-end">
                <div class="col-md-5">
                    <table class="table table-sm mb-0">
                        <tr>
                            <td class="border-0 text-muted">Ara Toplam</td>
                            <td class="border-0 text-end"><?= formatMoney($rSubtotal, $rCurrency) ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Toplam İskonto</td>
                            <td class="text-end text-danger">-<?= formatMoney($rDiscount, $rCurrency) ?></td>
                        </tr>
                        <?php foreach ($vatGroups as $rate => $amount): ?>
                        <tr>
                            <td class="text-muted small" style="padding-left:1.5rem;">KDV %<?= $rate ?></td>
                            <td class="text-end small"><?= formatMoney($amount, $rCurrency) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr>
                            <td class="text-muted">Toplam KDV</td>
                            <td class="text-end"><?= formatMoney($rVat, $rCurrency) ?></td>
                        </tr>
                        <tr class="border-top">
                            <td class="fw-bold">GENEL TOPLAM</td>
                            <td class="text-end fw-bold"><?= formatMoney($rGrand, $rCurrency) ?></td>
                        </tr>
                    </table>
                </div>
            </div>

            <?php if (!empty($rcontacts) || !empty($rdocuments) || !empty($rfootnotes) || !empty($rq['notes'])): ?>
            <hr class="my-4">
            <div class="row g-4">
                <?php if (!empty($rcontacts)): ?>
                <div class="col-md-6">
                    <h6 class="text-muted mb-2"><i class="bi bi-people me-1"></i>Yetkililer</h6>
                    <div class="small"><?= e(implode(', ', array_column($rcontacts, 'name_surname'))) ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($rdocuments)): ?>
                <div class="col-md-6">
                    <h6 class="text-muted mb-2"><i class="bi bi-paperclip me-1"></i>Ekli Belgeler</h6>
                    <div class="small"><?= e(implode(', ', array_column($rdocuments, 'title'))) ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($rfootnotes)): ?>
                <div class="col-12">
                    <h6 class="text-muted mb-2"><i class="bi bi-card-text me-1"></i>Dipnotlar</h6>
                    <ul class="mb-0 small text-muted" style="padding-left:1.2rem;">
                        <?php foreach ($rfootnotes as $fn): ?>
                            <li class="mb-1"><?= nl2br(e($fn['content'])) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <?php if (!empty($rq['notes'])): ?>
                <div class="col-12">
                    <h6 class="text-muted mb-2"><i class="bi bi-sticky me-1"></i>Notlar</h6>
                    <p class="small mb-0"><?= nl2br(e($rq['notes'])) ?></p>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
