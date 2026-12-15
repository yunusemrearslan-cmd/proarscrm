<?php
/**
 * Proars CRM - KVKK başvuru formu
 * Son yanıt tarihi kabul tarihinden +30 gün olarak save.php'de hesaplanır.
 */
$pageTitle = 'KVKK Başvurusu';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'kvkk.php';

$pdo = getDBConnection();

if (!canAccessModule('crm.kvkk', 'manage')) {
    setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/kvkk/index.php');
}

$types = kvkkRequestTypes();
$statuses = kvkkRequestStatuses();
$channels = kvkkChannels();

$requestId = (int)($_GET['id'] ?? 0);
$request = null;

if ($requestId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM kvkk_requests WHERE id = ? LIMIT 1');
    $stmt->execute([$requestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$request) {
        setFlashMessage('Başvuru bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }
}

$form = $request ?? [
    'customer_id' => 0,
    'subject_name' => '',
    'subject_email' => '',
    'request_type' => 'access',
    'channel' => 'email',
    'received_at' => date('Y-m-d'),
    'status' => 'open',
    'resolution' => '',
];

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name, email FROM customers ORDER BY COALESCE(NULLIF(company_name,''), last_name)")->fetchAll(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-shield-check me-2"></i><?= $request ? 'Başvuruyu düzenle' : 'Yeni KVKK başvurusu' ?></h1>
        <?php if ($request): ?>
            <p class="text-muted mb-0"><?= e($request['subject_name']) ?> · son yanıt <?= formatDate($request['due_at']) ?></p>
        <?php endif; ?>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Başvurular</a>
</div>

<div class="row">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-file-earmark-text me-2"></i>Başvuru bilgileri</div>
            <div class="card-body">
                <form method="POST" action="save.php" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= (int)($request['id'] ?? 0) ?>">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">İlişkili müşteri</label>
                            <select class="form-select" name="customer_id">
                                <option value="0">Kayıtlı müşteri değil</option>
                                <?php foreach ($customers as $customer): ?>
                                    <option value="<?= (int)$customer['id'] ?>" <?= (int)$form['customer_id'] === (int)$customer['id'] ? 'selected' : '' ?>>
                                        <?= e(getCustomerDisplayName($customer)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Başvuru kanalı</label>
                            <select class="form-select" name="channel">
                                <?php foreach ($channels as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $form['channel'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Veri sahibi <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="subject_name" required maxlength="150" value="<?= e($form['subject_name']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">E-posta</label>
                            <input type="email" class="form-control" name="subject_email" maxlength="150" value="<?= e((string)$form['subject_email']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Talep türü <span class="text-danger">*</span></label>
                            <select class="form-select" name="request_type">
                                <?php foreach ($types as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $form['request_type'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Kabul tarihi <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="received_at" required value="<?= e($form['received_at']) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Durum</label>
                            <select class="form-select" name="status">
                                <?php foreach ($statuses as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $form['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Yanıt / yapılan işlem</label>
                            <textarea class="form-control" name="resolution" rows="4" maxlength="2000" placeholder="Verilen yanıt, yapılan silme/düzeltme işlemi veya ret gerekçesi"><?= e((string)$form['resolution']) ?></textarea>
                        </div>
                    </div>

                    <div class="alert alert-light border small mt-3 mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Son yanıt tarihi, kabul tarihinden <strong>30 gün</strong> sonra otomatik hesaplanır ve başvuru listesinde gecikme uyarısı olarak görünür.
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-1"></i><?= $request ? 'Güncelle' : 'Kaydet' ?></button>
                        <a href="index.php" class="btn btn-outline-secondary">Vazgeç</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
