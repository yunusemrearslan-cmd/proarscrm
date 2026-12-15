<?php
/**
 * Proars CRM - KVKK rıza / aydınlatma kayıtları
 * Hangi kişiden hangi amaçla, hangi hukuki dayanakla veri işleme izni alındığı.
 */
$pageTitle = 'KVKK Rıza Kayıtları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'kvkk.php';

$pdo = getDBConnection();
$canManage = canAccessModule('crm.kvkk', 'manage');
$bases = kvkkLegalBases();
$channels = kvkkChannels();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/consents.php');
    }
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/consents.php');
    }

    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM kvkk_consents WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $consent = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($consent && $action === 'withdraw') {
        $pdo->prepare("UPDATE kvkk_consents SET status = 'withdrawn', withdrawn_at = CURDATE(), updated_at = NOW() WHERE id = ?")
            ->execute([$id]);
        auditLog('crm.kvkk', 'kvkk_consents', $id, 'withdraw', ['status' => 'withdrawn'], ['status' => $consent['status']]);
        setFlashMessage('Rıza geri çekildi olarak işaretlendi.', 'success');
        redirect(BASE_URL . 'modules/kvkk/consents.php');
    }

    if ($consent && $action === 'delete') {
        $pdo->prepare('DELETE FROM kvkk_consents WHERE id = ?')->execute([$id]);
        auditLog('crm.kvkk', 'kvkk_consents', $id, 'delete', null, [
            'subject_name' => $consent['subject_name'],
            'purpose' => $consent['purpose'],
        ]);
        setFlashMessage('Rıza kaydı silindi.', 'success');
        redirect(BASE_URL . 'modules/kvkk/consents.php');
    }

    if ($action === 'save') {
        $subjectName = trim((string)($_POST['subject_name'] ?? ''));
        $subjectEmail = trim((string)($_POST['subject_email'] ?? ''));
        $purpose = trim((string)($_POST['purpose'] ?? ''));
        $legalBasis = (string)($_POST['legal_basis'] ?? 'consent');
        $channel = (string)($_POST['channel'] ?? 'web');
        $grantedAt = (string)($_POST['granted_at'] ?? '');
        $documentNo = trim((string)($_POST['document_no'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $customerId = (int)($_POST['customer_id'] ?? 0);

        $backUrl = BASE_URL . 'modules/kvkk/consents.php' . ($id > 0 ? '?edit=' . $id : '');

        $grantedDate = DateTime::createFromFormat('!Y-m-d', $grantedAt);
        if ($subjectName === '' || $purpose === '' || !$grantedDate || $grantedDate->format('Y-m-d') !== $grantedAt) {
            setFlashMessage('Veri sahibi, amaç ve geçerli bir rıza tarihi zorunludur.', 'danger');
            redirect($backUrl);
        }
        if ($subjectEmail !== '' && !filter_var($subjectEmail, FILTER_VALIDATE_EMAIL)) {
            setFlashMessage('Geçerli bir e-posta adresi girin.', 'danger');
            redirect($backUrl);
        }
        if (!array_key_exists($legalBasis, $bases) || !array_key_exists($channel, $channels)) {
            setFlashMessage('Geçersiz hukuki dayanak veya kanal.', 'danger');
            redirect($backUrl);
        }

        if ($customerId > 0) {
            $check = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
            $check->execute([$customerId]);
            if (!$check->fetchColumn()) {
                $customerId = 0;
            }
        }

        $values = [
            'customer_id' => $customerId > 0 ? $customerId : null,
            'subject_name' => mb_substr($subjectName, 0, 150),
            'subject_email' => $subjectEmail !== '' ? mb_substr($subjectEmail, 0, 150) : null,
            'purpose' => mb_substr($purpose, 0, 200),
            'legal_basis' => $legalBasis,
            'channel' => $channel,
            'granted_at' => $grantedAt,
            'document_no' => $documentNo !== '' ? mb_substr($documentNo, 0, 100) : null,
            'notes' => $notes !== '' ? mb_substr($notes, 0, 500) : null,
        ];

        if ($consent) {
            $pdo->prepare('UPDATE kvkk_consents SET customer_id = ?, subject_name = ?, subject_email = ?, purpose = ?, legal_basis = ?,
                                                  channel = ?, granted_at = ?, document_no = ?, notes = ?, updated_at = NOW()
                           WHERE id = ?')
                ->execute([
                    $values['customer_id'], $values['subject_name'], $values['subject_email'], $values['purpose'], $values['legal_basis'],
                    $values['channel'], $values['granted_at'], $values['document_no'], $values['notes'], $id,
                ]);
            auditLog('crm.kvkk', 'kvkk_consents', $id, 'update', $values, [
                'purpose' => $consent['purpose'],
                'legal_basis' => $consent['legal_basis'],
            ]);
            setFlashMessage('Rıza kaydı güncellendi.', 'success');
        } else {
            $pdo->prepare('INSERT INTO kvkk_consents (customer_id, subject_name, subject_email, purpose, legal_basis, channel, granted_at,
                                                     document_no, notes, created_by, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([
                    $values['customer_id'], $values['subject_name'], $values['subject_email'], $values['purpose'], $values['legal_basis'],
                    $values['channel'], $values['granted_at'], $values['document_no'], $values['notes'],
                    (int)($_SESSION['user_id'] ?? 0),
                ]);
            $id = (int)$pdo->lastInsertId();
            auditLog('crm.kvkk', 'kvkk_consents', $id, 'create', $values);
            setFlashMessage('Rıza kaydı eklendi.', 'success');
        }

        redirect(BASE_URL . 'modules/kvkk/consents.php');
    }

    setFlashMessage('İşlem uygulanamadı.', 'danger');
    redirect(BASE_URL . 'modules/kvkk/consents.php');
}

$editingId = (int)($_GET['edit'] ?? 0);
$editing = null;
$editForm = [
    'customer_id' => 0,
    'subject_name' => '',
    'subject_email' => '',
    'purpose' => '',
    'legal_basis' => 'consent',
    'channel' => 'web',
    'granted_at' => date('Y-m-d'),
    'document_no' => '',
    'notes' => '',
];

if ($editingId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM kvkk_consents WHERE id = ? LIMIT 1');
    $stmt->execute([$editingId]);
    $editing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($editing) {
        $editForm = array_merge($editForm, $editing);
    }
}

$statusFilter = (string)($_GET['status'] ?? '');
if (!in_array($statusFilter, ['active', 'withdrawn'], true)) {
    $statusFilter = '';
}

$sql = "SELECT k.*, c.company_name, c.first_name, c.last_name FROM kvkk_consents k LEFT JOIN customers c ON c.id = k.customer_id";
if ($statusFilter !== '') {
    $sql .= " WHERE k.status = '" . ($statusFilter === 'active' ? 'active' : 'withdrawn') . "'";
}
$sql .= ' ORDER BY k.status ASC, k.granted_at DESC, k.id DESC LIMIT 200';
$consents = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY COALESCE(NULLIF(company_name,''), last_name)")->fetchAll(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-check me-2"></i>Rıza Kayıtları</h1>
        <p class="text-muted mb-0"><?= count($consents) ?> kayıt · hangi amaçla, hangi hukuki dayanakla veri işlendiğinin kanıtı.</p>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Başvurular</a>
</div>

<div class="row g-4">
    <?php if ($canManage): ?>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i><?= $editing ? 'Rızayı düzenle' : 'Yeni rıza kaydı' ?></div>
            <div class="card-body">
                <form method="POST" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

                    <div class="mb-3">
                        <label class="form-label">İlişkili müşteri</label>
                        <select class="form-select" name="customer_id">
                            <option value="0">Kayıtlı müşteri değil</option>
                            <?php foreach ($customers as $customer): ?>
                                <option value="<?= (int)$customer['id'] ?>" <?= (int)$editForm['customer_id'] === (int)$customer['id'] ? 'selected' : '' ?>>
                                    <?= e(getCustomerDisplayName($customer)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Veri sahibi <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="subject_name" required maxlength="150" value="<?= e((string)$editForm['subject_name']) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">E-posta</label>
                        <input type="email" class="form-control" name="subject_email" maxlength="150" value="<?= e((string)$editForm['subject_email']) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">İşleme amacı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="purpose" required maxlength="200" value="<?= e((string)$editForm['purpose']) ?>"
                               placeholder="Örn. Pazarlama e-postası gönderimi">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label">Hukuki dayanak</label>
                            <select class="form-select" name="legal_basis">
                                <?php foreach ($bases as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $editForm['legal_basis'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label">Kanal</label>
                            <select class="form-select" name="channel">
                                <?php foreach ($channels as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $editForm['channel'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label">Rıza tarihi <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="granted_at" required value="<?= e((string)$editForm['granted_at']) ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label">Belge no</label>
                            <input type="text" class="form-control" name="document_no" maxlength="100" value="<?= e((string)$editForm['document_no']) ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Not</label>
                        <textarea class="form-control" name="notes" rows="2" maxlength="500"><?= e((string)$editForm['notes']) ?></textarea>
                    </div>

                    <div class="d-flex gap-2">
                        <button class="btn btn-app"><i class="bi bi-check-lg me-1"></i><?= $editing ? 'Güncelle' : 'Ekle' ?></button>
                        <?php if ($editing): ?>
                            <a href="consents.php" class="btn btn-outline-secondary">Vazgeç</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="<?= $canManage ? 'col-lg-8' : 'col-12' ?>">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-list-check me-2"></i>Kayıtlı rızalar</span>
                <div class="btn-group btn-group-sm">
                    <a href="consents.php" class="btn btn-outline-secondary <?= $statusFilter === '' ? 'active' : '' ?>">Tümü</a>
                    <a href="consents.php?status=active" class="btn btn-outline-secondary <?= $statusFilter === 'active' ? 'active' : '' ?>">Aktif</a>
                    <a href="consents.php?status=withdrawn" class="btn btn-outline-secondary <?= $statusFilter === 'withdrawn' ? 'active' : '' ?>">Geri çekilen</a>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (!$consents): ?>
                    <div class="p-4 text-center text-muted small">Kayıt bulunamadı.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0 align-middle">
                            <thead><tr><th>Veri sahibi</th><th>Amaç / dayanak</th><th>Tarih</th><th>Durum</th><th class="text-end">İşlem</th></tr></thead>
                            <tbody>
                            <?php foreach ($consents as $row): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($row['subject_name']) ?></div>
                                        <?php if ($row['company_name'] || $row['first_name']): ?>
                                            <small class="text-muted"><?= e(getCustomerDisplayName(['customer_type' => $row['company_name'] ? 'corporate' : 'individual', 'company_name' => $row['company_name'], 'first_name' => $row['first_name'], 'last_name' => $row['last_name']])) ?></small>
                                        <?php elseif ($row['subject_email']): ?>
                                            <small class="text-muted"><?= e($row['subject_email']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="small"><?= e($row['purpose']) ?></div>
                                        <small class="text-muted"><?= e($bases[$row['legal_basis']] ?? $row['legal_basis']) ?> · <?= e($channels[$row['channel']] ?? $row['channel']) ?></small>
                                    </td>
                                    <td class="small text-nowrap">
                                        <?= formatDate($row['granted_at']) ?>
                                        <?php if ($row['withdrawn_at']): ?><div class="text-muted">Geri: <?= formatDate($row['withdrawn_at']) ?></div><?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-<?= $row['status'] === 'active' ? 'success' : 'secondary' ?>">
                                            <?= $row['status'] === 'active' ? 'Aktif' : 'Geri çekildi' ?>
                                        </span>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <?php if ($canManage && $row['status'] === 'active'): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Rıza geri çekildi olarak işaretlensin mi?')">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="withdraw">
                                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                                <button class="btn btn-sm btn-outline-secondary" title="Geri çekildi"><i class="bi bi-x-circle"></i></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($canManage): ?>
                                            <a href="consents.php?edit=<?= (int)$row['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Rıza kaydı silinsin mi?')">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                            </form>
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
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
