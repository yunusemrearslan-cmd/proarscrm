<?php
/**
 * Proars CRM - Sözleşme Ekle / Düzenle / Yenile
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.contracts', 'manage');
require_once INCLUDES_PATH . 'contracts.php';

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$isRenew = isset($_GET['renew']);
$contract = null;

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT c.*, cu.company_name, cu.first_name, cu.last_name
                           FROM contracts c JOIN customers cu ON c.customer_id = cu.id
                           WHERE c.id = ?");
    $stmt->execute([$editId]);
    $contract = $stmt->fetch();
    if (!$contract) {
        setFlashMessage('Sözleşme bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/contracts/index.php');
    }
    if ($isRenew && $contract['status'] === 'cancelled') {
        setFlashMessage('İptal edilmiş sözleşme yenilenemez.', 'warning');
        redirect(BASE_URL . 'modules/contracts/index.php');
    }
}

$pageTitle = $isRenew ? 'Sözleşme Yenile' : ($contract ? 'Sözleşme Düzenle' : 'Yeni Sözleşme');

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name
                          FROM customers WHERE is_active = 1
                          ORDER BY COALESCE(NULLIF(company_name, ''), first_name)")->fetchAll();

$currency = getSetting('default_currency', 'TRY');
$typeLabels = contractTypeLabels();

$contractNo = $contract['contract_no'] ?? nextContractNo($pdo);
$customerId = (int)($_GET['customer_id'] ?? $contract['customer_id'] ?? 0);
$title = $contract['title'] ?? '';
$type = $contract['contract_type'] ?? 'bakim';
$startDate = $contract['start_date'] ?? date('Y-m-d');
$endDate = $contract['end_date'] ?? contractPeriodEnd(date('Y-m-d'), 12);
$renewalMonths = (int)($contract['renewal_months'] ?? 12);
$amount = (float)($contract['amount'] ?? 0);
$contractCurrency = $contract['currency'] ?? $currency;
$autoRenew = (int)($contract['auto_renew'] ?? 0);
$notes = $contract['notes'] ?? '';

// Yenileme modu: yeni dönem, eski bitişin ertesi günü başlar
$renewStart = null;
$renewEnd = null;
if ($isRenew && $contract) {
    $renewStart = (new DateTimeImmutable((string)$contract['end_date']))->modify('+1 day')->format('Y-m-d');
    $renewEnd = contractPeriodEnd($renewStart, max(1, $renewalMonths));
}
$renewalHistory = $contract ? contractRenewalHistory($pdo, (int)$contract['id']) : [];
$currentStatus = $contract ? contractStatus($contract) : null;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-check me-2"></i><?= e($pageTitle) ?></h1>
        <?php if ($contract): ?>
            <div class="page-subtitle">
                <?= e($contract['contract_no']) ?> · <?= e($contract['company_name'] ?: trim($contract['first_name'] . ' ' . $contract['last_name'])) ?>
                <span class="badge bg-<?= $currentStatus['badge'] ?> ms-1"><?= e($currentStatus['label']) ?></span>
            </div>
        <?php endif; ?>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<?php if ($isRenew && $contract): ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-arrow-repeat me-2"></i>Yenileme</div>
    <div class="card-body">
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="text-muted small text-uppercase">Mevcut dönem</div>
                <div><?= date('d.m.Y', strtotime($contract['start_date'])) ?> – <?= date('d.m.Y', strtotime($contract['end_date'])) ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small text-uppercase">Mevcut tutar</div>
                <div><?= formatMoney((float)$contract['amount'], $contract['currency']) ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small text-uppercase">Yenileme periyodu</div>
                <div><?= (int)$contract['renewal_months'] ?> ay</div>
            </div>
        </div>

        <form method="POST" action="save.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="renew">
            <input type="hidden" name="id" value="<?= (int)$contract['id'] ?>">

            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label">Yeni başlangıç</label>
                    <input type="text" class="form-control" value="<?= date('d.m.Y', strtotime($renewStart)) ?>" disabled>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Yeni bitiş <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" name="end_date" value="<?= e($renewEnd) ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Yeni tutar (<?= e($contract['currency']) ?>)</label>
                    <input type="number" step="0.01" min="0" class="form-control" name="amount" value="<?= number_format((float)$contract['amount'], 2, '.', '') ?>">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-app flex-fill"><i class="bi bi-check-lg me-1"></i> Yenile</button>
                </div>
            </div>
            <div class="form-text mt-2">Yenilemede yeni dönem, eski bitişin ertesi gününden başlar; geçmiş <code>audit_log</code>'a yazılır.</div>
        </form>
    </div>
</div>

<?php else: ?>

<div class="row justify-content-center">
    <div class="col-lg-10">
        <form method="POST" action="save.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $editId ?>">

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Sözleşme Bilgileri</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">Sözleşme No <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="contract_no" value="<?= e($contractNo) ?>" required>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Müşteri <span class="text-danger">*</span></label>
                            <select class="form-select" name="customer_id" required>
                                <option value="">Müşteri seçin...</option>
                                <?php foreach ($customers as $customer): ?>
                                    <?php $customerName = $customer['company_name'] ?: trim($customer['first_name'] . ' ' . $customer['last_name']); ?>
                                    <option value="<?= (int)$customer['id'] ?>" <?= $customerId === (int)$customer['id'] ? 'selected' : '' ?>><?= e($customerName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Başlık <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="title" value="<?= e($title) ?>" placeholder="Ör. Yıllık sunucu bakım sözleşmesi" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Tür</label>
                            <select class="form-select" name="contract_type">
                                <?php foreach ($typeLabels as $key => $label): ?>
                                    <option value="<?= e($key) ?>" <?= $type === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Başlangıç <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="start_date" value="<?= e($startDate) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Bitiş <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="end_date" value="<?= e($endDate) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Yenileme periyodu (ay)</label>
                            <input type="number" min="1" max="120" class="form-control" name="renewal_months" value="<?= $renewalMonths ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Tutar</label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" class="form-control" name="amount" value="<?= number_format($amount, 2, '.', '') ?>">
                                <select class="form-select" name="currency" style="max-width:90px;">
                                    <?php foreach (['TRY', 'USD', 'EUR'] as $code): ?>
                                        <option value="<?= $code ?>" <?= $contractCurrency === $code ? 'selected' : '' ?>><?= $code ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="auto_renew" value="1" id="autoRenew" <?= $autoRenew ? 'checked' : '' ?>>
                                <label class="form-check-label" for="autoRenew">Otomatik yenileme (yenileme penceresinde işaretlenir)</label>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Notlar</label>
                            <textarea class="form-control" name="notes" rows="3"><?= e($notes) ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex gap-2 mb-4">
                <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-1"></i> Kaydet</button>
                <a href="index.php" class="btn btn-outline-secondary btn-lg">İptal</a>
            </div>
        </form>
    </div>
</div>

<?php endif; ?>

<?php if (!empty($renewalHistory)): ?>
<div class="card">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Yenileme Geçmişi</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-app mb-0">
                <thead>
                    <tr>
                        <th>Tarih</th>
                        <th>Önceki bitiş</th>
                        <th>Yeni dönem</th>
                        <th class="text-end">Yeni tutar</th>
                        <th>İşlemi yapan</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($renewalHistory as $renewal): ?>
                    <tr>
                        <td class="text-nowrap"><?= date('d.m.Y H:i', strtotime($renewal['at'])) ?></td>
                        <td><?= date('d.m.Y', strtotime($renewal['old_end'])) ?></td>
                        <td class="text-nowrap">
                            <?= date('d.m.Y', strtotime($renewal['new_start'])) ?> – <?= date('d.m.Y', strtotime($renewal['new_end'])) ?>
                        </td>
                        <td class="text-end"><?= formatMoney($renewal['new_amount'], $contract['currency'] ?? $currency) ?></td>
                        <td><?= e($renewal['user_name']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($contract['id'])): ?>
<?php require_once INCLUDES_PATH . 'related_mails.php'; echo renderRelatedMails($pdo, 'contract', (int)$contract['id']); ?>
<?php endif; ?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
