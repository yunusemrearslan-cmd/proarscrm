<?php
/**
 * Proars CRM - Hedef / Prim tanımlama formu
 * Kullanıcı + dönem başına tek hedef; kayıt save.php'de upsert edilir.
 */
$pageTitle = 'Hedef Tanımla';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'commission.php';

$pdo = getDBConnection();

if (!canAccessModule('crm.commission', 'manage')) {
    setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/commission/index.php');
}

$period = (string)($_GET['period'] ?? '');
if (!commissionValidPeriod($period)) {
    $period = date('Y-m');
}
$userId = (int)($_GET['user_id'] ?? 0);

$users = $pdo->query("SELECT id, full_name, role FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);

$target = null;
if ($userId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM sales_targets WHERE user_id = ? AND period = ? LIMIT 1');
    $stmt->execute([$userId, $period]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$form = $target ?? [
    'user_id' => $userId,
    'target_amount' => '',
    'commission_rate' => '',
    'bonus_amount' => '',
    'notes' => '',
];

$achieved = $userId > 0 ? (commissionAchievedByUser($pdo, $period)[$userId] ?? null) : null;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-bullseye me-2"></i><?= $target ? 'Hedefi düzenle' : 'Hedef tanımla' ?></h1>
        <p class="text-muted mb-0"><?= e(commissionPeriodLabel($period)) ?> dönemi</p>
    </div>
    <a href="index.php?period=<?= e($period) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Hedef listesi</a>
</div>

<?php if ($achieved): ?>
    <div class="alert alert-info d-flex flex-wrap gap-3 align-items-center">
        <span><i class="bi bi-graph-up-arrow me-1"></i>Bu dönem onaylanan: <strong><?= formatMoney($achieved['total']) ?></strong> (<?= (int)$achieved['quote_count'] ?> teklif)</span>
        <?php if ($achieved['foreign_count'] > 0): ?>
            <span class="small"><?= (int)$achieved['foreign_count'] ?> dövizli teklif hedefe sayılmaz.</span>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i>Hedef bilgileri</div>
            <div class="card-body">
                <form method="POST" action="save.php" autocomplete="off">
                    <?= csrfField() ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Kullanıcı <span class="text-danger">*</span></label>
                            <select class="form-select" name="user_id" required <?= $target ? 'disabled' : '' ?>>
                                <option value="">Seçiniz</option>
                                <?php foreach ($users as $user): ?>
                                    <option value="<?= (int)$user['id'] ?>" <?= (int)$form['user_id'] === (int)$user['id'] ? 'selected' : '' ?>>
                                        <?= e($user['full_name']) ?> (<?= e($user['role']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($target): ?>
                                <input type="hidden" name="user_id" value="<?= (int)$form['user_id'] ?>">
                                <div class="form-text">Kullanıcı ve dönem sonradan değiştirilemez.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Dönem <span class="text-danger">*</span></label>
                            <input type="month" class="form-control" name="period" value="<?= e($period) ?>" required <?= $target ? 'readonly' : '' ?>>
                            <?php if ($target): ?><input type="hidden" name="period" value="<?= e($period) ?>"><?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Hedef ciro (₺) <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="target_amount" required
                                   value="<?= e($form['target_amount'] !== '' ? number_format((float)$form['target_amount'], 2, ',', '.') : '') ?>"
                                   placeholder="Örn. 250.000,00">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Prim oranı (%)</label>
                            <input type="number" class="form-control" name="commission_rate" min="0" max="100" step="0.01"
                                   value="<?= e((string)$form['commission_rate']) ?>" placeholder="0">
                            <div class="form-text">Gerçekleşen ciro üzerinden.</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Hedef bonusu (₺)</label>
                            <input type="text" class="form-control" name="bonus_amount"
                                   value="<?= e($form['bonus_amount'] !== '' ? number_format((float)$form['bonus_amount'], 2, ',', '.') : '') ?>"
                                   placeholder="Örn. 5.000,00">
                            <div class="form-text">Hedef aşılınca bir kez.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Not</label>
                            <input type="text" class="form-control" name="notes" maxlength="255" value="<?= e((string)$form['notes']) ?>" placeholder="Örn. 2026 Q4 satış planı">
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i><?= $target ? 'Güncelle' : 'Kaydet' ?></button>
                        <a href="index.php?period=<?= e($period) ?>" class="btn btn-outline-secondary">Vazgeç</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
