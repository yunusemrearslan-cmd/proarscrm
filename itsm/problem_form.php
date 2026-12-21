<?php
/**
 * Proars IT SM - Sorun (Problem) Oluştur / Düzenle
 * ticket_id verilirse çağrıdan türetilmiş yeni sorun ön doldurulur.
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.problems', 'manage');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? ($_POST['id'] ?? 0));
$ticketId = (int)($_GET['ticket_id'] ?? ($_POST['ticket_id'] ?? 0));
$problem = null;
if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM problems WHERE id = ?");
    $st->execute([$id]);
    $problem = $st->fetch();
    if (!$problem) {
        setFlashMessage('Sorun kaydı bulunamadı.', 'danger');
        redirect(ITSM_URL . 'problems.php');
    }
}
$sourceTicket = null;
if ($ticketId > 0) {
    $st = $pdo->prepare("SELECT * FROM tickets WHERE id = ? AND deleted_at IS NULL");
    $st->execute([$ticketId]);
    $sourceTicket = $st->fetch() ?: null;
}

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$cmdbItems = $pdo->query("SELECT id, ci_no, name FROM cmdb_items ORDER BY name")->fetchAll();
$users = itsmAssignableUsers();

$form = [
    'title' => $problem['title'] ?? ($sourceTicket ? 'Olay: ' . $sourceTicket['subject'] : ''),
    'description' => $problem['description'] ?? ($sourceTicket['description'] ?? ''),
    'status' => $problem['status'] ?? 'open',
    'priority' => $problem['priority'] ?? ($sourceTicket['priority'] ?? 'normal'),
    'impact' => (int)($problem['impact'] ?? ($sourceTicket['impact'] ?? 2)),
    'urgency' => (int)($problem['urgency'] ?? ($sourceTicket['urgency'] ?? 2)),
    'is_known_error' => (int)($problem['is_known_error'] ?? 0),
    'root_cause' => $problem['root_cause'] ?? '',
    'workaround' => $problem['workaround'] ?? '',
    'resolution' => $problem['resolution'] ?? '',
    'customer_id' => (int)($problem['customer_id'] ?? ($sourceTicket['customer_id'] ?? 0)),
    'cmdb_item_id' => (int)($problem['cmdb_item_id'] ?? ($sourceTicket['cmdb_item_id'] ?? 0)),
    'assigned_user_id' => (int)($problem['assigned_user_id'] ?? ($sourceTicket['assigned_user_id'] ?? 0)),
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    foreach (['title', 'description', 'root_cause', 'workaround', 'resolution'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    $form['status'] = (string)($_POST['status'] ?? 'open');
    $form['priority'] = (string)($_POST['priority'] ?? 'normal');
    $form['impact'] = max(1, min(3, (int)($_POST['impact'] ?? 2)));
    $form['urgency'] = max(1, min(3, (int)($_POST['urgency'] ?? 2)));
    $form['is_known_error'] = isset($_POST['is_known_error']) ? 1 : 0;
    $form['customer_id'] = (int)($_POST['customer_id'] ?? 0);
    $form['cmdb_item_id'] = (int)($_POST['cmdb_item_id'] ?? 0);
    $form['assigned_user_id'] = (int)($_POST['assigned_user_id'] ?? 0);
    $ticketId = (int)($_POST['ticket_id'] ?? 0);

    if ($form['title'] === '') {
        $errors[] = 'Başlık zorunludur.';
    }
    if (!array_key_exists($form['status'], itsmProblemStatuses())) {
        $form['status'] = 'open';
    }
    if (!array_key_exists($form['priority'], itsmPriorityLabels())) {
        $form['priority'] = 'normal';
    }
    if ($form['is_known_error'] && in_array($form['status'], ['open', 'investigating'], true)) {
        $form['status'] = 'known_error';
    }

    if (empty($errors)) {
        if ($problem) {
            $pdo->prepare("UPDATE problems SET title=?, description=?, status=?, priority=?, impact=?, urgency=?, is_known_error=?,
                                  root_cause=?, workaround=?, resolution=?, customer_id=?, cmdb_item_id=?, assigned_user_id=?,
                                  resolved_at = CASE WHEN ? IN ('resolved','closed') THEN COALESCE(resolved_at, NOW()) ELSE resolved_at END
                            WHERE id = ?")
                ->execute([
                    $form['title'], $form['description'] ?: null, $form['status'], $form['priority'], $form['impact'], $form['urgency'],
                    $form['is_known_error'], $form['root_cause'] ?: null, $form['workaround'] ?: null, $form['resolution'] ?: null,
                    $form['customer_id'] ?: null, $form['cmdb_item_id'] ?: null, $form['assigned_user_id'] ?: null, $form['status'], $id,
                ]);
            setFlashMessage('Sorun güncellendi.', 'success');
            auditLog('itsm.problems', 'problems', $id, 'update');
            redirect(ITSM_URL . 'problem_view.php?id=' . $id);
        }
        $no = itsmNextModuleNo('problems', 'PRB');
        $pdo->prepare("INSERT INTO problems (problem_no, title, description, status, priority, impact, urgency, is_known_error,
                              root_cause, workaround, resolution, customer_id, cmdb_item_id, assigned_user_id, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $no, $form['title'], $form['description'] ?: null, $form['status'], $form['priority'], $form['impact'], $form['urgency'],
                $form['is_known_error'], $form['root_cause'] ?: null, $form['workaround'] ?: null, $form['resolution'] ?: null,
                $form['customer_id'] ?: null, $form['cmdb_item_id'] ?: null, $form['assigned_user_id'] ?: null, (int)$_SESSION['user_id'],
            ]);
        $newId = (int)$pdo->lastInsertId();
        if ($ticketId > 0) {
            itsmDeriveFromTicket($ticketId, 'problem', $newId, $no, 'Sorun');
        }
        auditLog('itsm.problems', 'problems', $newId, 'create');
        setFlashMessage('Sorun oluşturuldu: ' . $no, 'success');
        redirect(ITSM_URL . 'problem_view.php?id=' . $newId);
    }
}

$pageTitle = $problem ? 'Sorunu Düzenle · ' . $problem['problem_no'] : 'Yeni Sorun';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-bug me-2"></i><?= $problem ? 'Sorunu Düzenle' : 'Yeni Sorun' ?></h1>
        <p class="text-muted mb-0">
            <?php if ($problem): ?><?= e($problem['problem_no']) ?><?php elseif ($sourceTicket): ?>
                <i class="bi bi-link-45deg"></i> Kaynak çağrı: <?= e($sourceTicket['ticket_no']) ?> · <?= e($sourceTicket['subject']) ?>
            <?php else: ?>Kök neden analizi ve bilinen hata kaydı<?php endif; ?>
        </p>
    </div>
    <a href="<?= $problem ? ITSM_URL . 'problem_view.php?id=' . (int)$problem['id'] : ITSM_URL . 'problems.php' ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>">
    <input type="hidden" name="ticket_id" value="<?= (int)$ticketId ?>">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Sorun Bilgileri</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="title">Başlık <span class="text-danger">*</span></label>
                    <input type="text" name="title" id="title" class="form-control" maxlength="255" value="<?= e($form['title']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="description">Açıklama</label>
                    <textarea name="description" id="description" class="form-control" rows="4"><?= e($form['description']) ?></textarea>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="root_cause">Kök neden</label>
                        <textarea name="root_cause" id="root_cause" class="form-control" rows="3"><?= e($form['root_cause']) ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="workaround">Geçici çözüm (workaround)</label>
                        <textarea name="workaround" id="workaround" class="form-control" rows="3"><?= e($form['workaround']) ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="resolution">Kalıcı çözüm</label>
                        <textarea name="resolution" id="resolution" class="form-control" rows="3"><?= e($form['resolution']) ?></textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i>Sınıflandırma</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="status">Durum</label>
                    <select name="status" id="status" class="form-select">
                        <?php foreach (itsmProblemStatuses() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="priority">Öncelik</label>
                    <select name="priority" id="priority" class="form-select">
                        <?php foreach (itsmPriorityLabels() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['priority'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label" for="impact">Etki</label>
                        <select name="impact" id="impact" class="form-select">
                            <?php foreach (itsmMatrixImpactLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['impact'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="urgency">Aciliyet</label>
                        <select name="urgency" id="urgency" class="form-select">
                            <?php foreach (itsmMatrixUrgencyLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['urgency'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_known_error" id="is_known_error" value="1" <?= $form['is_known_error'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_known_error">Bilinen hata (known error)</label>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="customer_id">Müşteri</label>
                    <select name="customer_id" id="customer_id" class="form-select">
                        <option value="0">Seçilmedi</option>
                        <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $form['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(getCustomerDisplayName($c)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cmdb_item_id">CMDB Öğesi</label>
                    <select name="cmdb_item_id" id="cmdb_item_id" class="form-select">
                        <option value="0">Seçilmedi</option>
                        <?php foreach ($cmdbItems as $ci): ?>
                        <option value="<?= (int)$ci['id'] ?>" <?= $form['cmdb_item_id'] === (int)$ci['id'] ? 'selected' : '' ?>><?= e($ci['ci_no'] . ' · ' . $ci['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="assigned_user_id">Sorumlu</label>
                    <select name="assigned_user_id" id="assigned_user_id" class="form-select">
                        <option value="0">Atanmadı</option>
                        <?php foreach ($users as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $form['assigned_user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> <?= $problem ? 'Güncelle' : 'Sorunu Kaydet' ?></button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
