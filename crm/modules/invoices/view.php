<?php
/**
 * Proars CRM - Fatura görüntüleme, PDF ve e-posta işlemleri
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'invoice_pdf.php';
require_once INCLUDES_PATH . 'invoice_controls.php';

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? $_GET['invoice_id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz fatura.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$pdfData = getInvoicePdfData($pdo, $id);
if (!$pdfData) {
    setFlashMessage('Fatura bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/purchase/index.php');
}

$invoice = $pdfData['invoice'];
$items = $pdfData['items'] ?? [];
$invoiceNo = (string)($invoice['invoice_no'] ?? $id);
$currency = (string)(($invoice['total_currency'] ?? '') ?: 'TRY');

$customerName = trim((string)($invoice['company_name'] ?? ''));
if ($customerName === '') {
    $customerName = trim(($invoice['first_name'] ?? '') . ' ' . ($invoice['last_name'] ?? ''));
}
if ($customerName === '') {
    $customerName = trim((string)($invoice['supplier_name'] ?? '')) ?: '-';
}

$outboxRows = [];
try {
    $stmt = $pdo->prepare(
        "SELECT id, created_at, status, to_emails, subject, error_message
         FROM mail_outbox
         WHERE related_type = 'invoice' AND related_id = ?
         ORDER BY id DESC LIMIT 10"
    );
    $stmt->execute([$id]);
    $outboxRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $outboxRows = [];
}

$controls = invoicePaymentControls($pdo, $id, false);
$releaseRole = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'user');
$canReviewException = in_array($releaseRole, ['admin', 'manager'], true);
$pageTitle = 'Fatura — ' . $invoiceNo;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-receipt me-2"></i>Fatura <?= e($invoiceNo) ?></h1>
        <div class="page-subtitle"><?= e($customerName) ?></div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="send_mail.php?id=<?= $id ?>" class="btn btn-primary"><i class="bi bi-envelope me-1"></i>Mail Gönder</a>
        <a href="send_mail.php?id=<?= $id ?>&resend=1" class="btn btn-outline-primary"><i class="bi bi-arrow-repeat me-1"></i>Yeniden Gönder</a>
        <a href="pdf.php?id=<?= $id ?>" target="_blank" rel="noopener" class="btn btn-danger"><i class="bi bi-file-earmark-pdf me-1"></i>PDF Oluştur</a>
        <?php if (!empty($invoice['customer_id'])): ?>
            <a href="<?= BASE_URL ?>modules/customers/view.php?id=<?= (int)$invoice['customer_id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Müşteri</a>
        <?php else: ?>
            <a href="<?= BASE_URL ?>modules/purchase/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Geri</a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-3">
                <div class="text-muted small">Fatura No</div>
                <div class="fw-semibold"><?= e($invoiceNo) ?></div>
            </div>
            <div class="col-md-3">
                <div class="text-muted small">Fatura Tarihi</div>
                <div class="fw-semibold"><?= e(formatDate($invoice['invoice_date'] ?? $invoice['issue_date'] ?? null)) ?></div>
            </div>
            <div class="col-md-3">
                <div class="text-muted small">Vade Tarihi</div>
                <div class="fw-semibold"><?= e(formatDate($invoice['due_date'] ?? null)) ?></div>
            </div>
            <div class="col-md-3">
                <div class="text-muted small">Durum</div>
                <div class="fw-semibold"><?= e(invoicePdfStatusLabel($invoice['status'] ?? null)) ?></div>
            </div>
            <div class="col-md-6">
                <div class="text-muted small">Müşteri / Tedarikçi</div>
                <div class="fw-semibold"><?= e($customerName) ?></div>
                <?php if (!empty($invoice['email'])): ?><div class="small text-muted"><?= e((string)$invoice['email']) ?></div><?php endif; ?>
            </div>
            <div class="col-md-3">
                <div class="text-muted small">Para Birimi</div>
                <div class="fw-semibold"><?= e($currency) ?></div>
                <?php if (!empty($invoice['second_currency'])): ?>
                <div class="small text-muted">
                    İkinci: <?= e((string)$invoice['second_currency']) ?>
                    <?php if ((float)($invoice['exchange_rate'] ?? 0) > 0): ?>
                    · Kur: <?= e(number_format((float)$invoice['exchange_rate'], 4, ',', '.')) ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="col-md-3">
                <div class="text-muted small">Ödeme Durumu</div>
                <div class="fw-semibold"><?= e(invoicePdfPaymentStatusLabel($invoice['payment_status'] ?? null)) ?></div>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($controls['ok'])): ?>
<?php
$match = $controls['match'];
$duplicates = $controls['duplicates'];
$matchStatus = (string)($match['status'] ?? 'unmatched');
$matchBadge = $matchStatus === 'matched' ? 'success' : ($matchStatus === 'overpayment' ? 'danger' : 'warning text-dark');
$pendingException = $controls['pending_exception'];
?>
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-shield-check me-2"></i>Ödeme Kontrolü (Üç Yönlü Mutabakat ve Mükerrer Fatura)</div>
    <div class="card-body">
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <div class="text-muted small">Üç Yönlü Mutabakat</div>
                <div class="fw-semibold">
                    <span class="badge bg-<?= e($matchBadge) ?>"><?= e($matchStatus) ?></span>
                    <?php if (!empty($match['message'])): ?><span class="small text-muted ms-2"><?= e($match['message']) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="text-muted small">Mükerrer Fatura Kontrolü</div>
                <div class="fw-semibold">
                    <span class="badge bg-<?= !empty($duplicates['has_duplicate']) ? 'danger' : 'success' ?>">
                        <?= !empty($duplicates['has_duplicate']) ? (int)($duplicates['count'] ?? 0) . ' şüpheli eşleşme' : 'Temiz' ?>
                    </span>
                </div>
                <?php if (!empty($duplicates['matches'])): ?>
                    <ul class="small mb-0 mt-2">
                        <?php foreach ($duplicates['matches'] as $dup): ?>
                            <li>
                                <?= e((string)$dup['invoice_no']) ?> · <?= e((string)$dup['issue_date']) ?> ·
                                <?= e(number_format((float)$dup['total_amount'], 2, ',', '.')) ?> <?= e((string)$dup['currency']) ?>
                                <span class="text-muted">(<?= e((string)$dup['type']) ?>)</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($controls['already_released'])): ?>
            <div class="alert alert-success mb-0">
                <i class="bi bi-check-circle me-1"></i>Bu faturanın ödemesi zaten serbest bırakılmış.
            </div>
        <?php elseif ($pendingException): ?>
            <div class="alert alert-warning">
                <div class="fw-semibold"><i class="bi bi-hourglass-split me-1"></i>Yönetici onayı bekleniyor</div>
                <div class="small"><?= e((string)($pendingException['reason'] ?? '')) ?></div>
                <div class="small text-muted">Talep tarihi: <?= e((string)($pendingException['requested_at'] ?? '')) ?></div>
            </div>
            <?php if ($canReviewException): ?>
                <form method="POST" action="payment_release.php" class="d-inline-block me-2 mb-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="invoice_id" value="<?= $id ?>">
                    <input type="hidden" name="exception_id" value="<?= (int)$pendingException['id'] ?>">
                    <input type="hidden" name="action" value="approve_exception">
                    <input type="text" name="note" class="form-control form-control-sm d-inline-block" style="width:220px;" placeholder="Onay notu (isteğe bağlı)">
                    <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('İstisna onaylanıp ödeme serbest bırakılsın mı?');">
                        <i class="bi bi-check-lg me-1"></i>İstisnayı Onayla ve Serbest Bırak
                    </button>
                </form>
                <form method="POST" action="payment_release.php" class="d-inline-block mb-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="invoice_id" value="<?= $id ?>">
                    <input type="hidden" name="exception_id" value="<?= (int)$pendingException['id'] ?>">
                    <input type="hidden" name="action" value="reject_exception">
                    <input type="text" name="note" class="form-control form-control-sm d-inline-block" style="width:180px;" placeholder="Ret notu (isteğe bağlı)">
                    <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('İstisna talebi reddedilsin mi?');">
                        <i class="bi bi-x-lg me-1"></i>Reddet
                    </button>
                </form>
            <?php else: ?>
                <div class="small text-muted">İstisna talebini bir yönetici veya müdür onaylamalıdır.</div>
            <?php endif; ?>
        <?php elseif ($controls['needs_exception']): ?>
            <div class="alert alert-warning">
                <div class="fw-semibold"><i class="bi bi-exclamation-triangle me-1"></i>Kontroller geçmedi</div>
                <ul class="small mb-0">
                    <?php foreach ($controls['reasons'] as $reason): ?>
                        <li><?= e((string)$reason) ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="small mt-1">Ödeme ancak yönetici onayından sonra serbest bırakılabilir.</div>
            </div>
            <form method="POST" action="payment_release.php">
                <?= csrfField() ?>
                <input type="hidden" name="invoice_id" value="<?= $id ?>">
                <input type="hidden" name="action" value="release">
                <input type="text" name="reason" class="form-control form-control-sm d-inline-block mb-2" style="width:260px;" placeholder="İstisna gerekçesi (isteğe bağlı)">
                <button type="submit" class="btn btn-warning mb-2">
                    <i class="bi bi-person-check me-1"></i>Yönetici Onayı Talebi Gönder
                </button>
            </form>
        <?php else: ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle me-1"></i>Üç yönlü mutabakat ve mükerrer fatura kontrolü geçti.
            </div>
            <form method="POST" action="payment_release.php">
                <?= csrfField() ?>
                <input type="hidden" name="invoice_id" value="<?= $id ?>">
                <input type="hidden" name="action" value="release">
                <button type="submit" class="btn btn-success" onclick="return confirm('Ödeme serbest bırakılsın mı?');">
                    <i class="bi bi-cash-coin me-1"></i>Ödemeyi Serbest Bırak
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header">Kalemler</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th>Ürün / Açıklama</th>
                        <th class="text-center">Miktar</th>
                        <th class="text-end">Birim Fiyat</th>
                        <th class="text-end">Tutar</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr><td colspan="4" class="text-center text-muted py-3">Kalem bulunamadı.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($items as $item): ?>
                        <?php
                        $itemName = (string)($item['product_name'] ?? ($item['description'] ?? '-'));
                        $qty = $item['invoiced_quantity'] ?? ($item['quantity'] ?? 0);
                        $unit = $item['invoiced_unit_price'] ?? ($item['unit_price'] ?? 0);
                        $total = $item['invoiced_line_total'] ?? ($item['line_total'] ?? ($qty * $unit));
                        $itemCurrency = (string)($item['invoiced_currency'] ?? ($item['currency'] ?? $currency));
                        ?>
                        <tr>
                            <td><?= e($itemName) ?></td>
                            <td class="text-center"><?= e((string)(0 + $qty)) ?></td>
                            <td class="text-end"><?= e(formatMoney((float)$unit, $itemCurrency)) ?></td>
                            <td class="text-end"><?= e(formatMoney((float)$total, $itemCurrency)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if (!empty($invoice['notes'])): ?>
<div class="alert alert-light border"><strong>Notlar:</strong> <?= nl2br(e((string)$invoice['notes'])) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header">E-posta Geçmişi</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Tarih</th>
                        <th>Alıcı</th>
                        <th>Konu</th>
                        <th>Durum</th>
                        <th class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($outboxRows)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-3">Bu fatura için henüz e-posta gönderilmedi.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($outboxRows as $row): ?>
                        <tr>
                            <td class="text-nowrap"><?= e((string)($row['created_at'] ?? '')) ?></td>
                            <td><?= e((string)($row['to_emails'] ?? '-')) ?></td>
                            <td><?= e((string)($row['subject'] ?? '')) ?></td>
                            <td>
                                <span class="badge bg-<?= ($row['status'] ?? '') === 'sent' ? 'success' : (($row['status'] ?? '') === 'failed' ? 'danger' : 'warning') ?>">
                                    <?= e((string)($row['status'] ?? '')) ?>
                                </span>
                                <?php if (!empty($row['error_message'])): ?>
                                    <div class="small text-danger"><?= e(mb_substr((string)$row['error_message'], 0, 80)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <form method="POST" action="send_mail_action.php" class="d-inline" onsubmit="return confirm('Bu fatura e-postası yeniden gönderilsin mi?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="invoice_id" value="<?= $id ?>">
                                    <input type="hidden" name="action" value="resend">
                                    <input type="hidden" name="outbox_id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-arrow-repeat me-1"></i>Yeniden Gönder
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
