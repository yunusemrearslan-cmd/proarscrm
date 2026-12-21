<?php
/**
 * Proars IT SM - Değişiklik (Change) Oluştur / Düzenle
 * ticket_id ve/veya problem_id verilirse çağrı/sorundan türetilmiş taslak ön doldurulur.
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.changes', 'manage');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? ($_POST['id'] ?? 0));
$ticketId = (int)($_GET['ticket_id'] ?? ($_POST['ticket_id'] ?? 0));
$problemId = (int)($_GET['problem_id'] ?? ($_POST['problem_id'] ?? 0));

$change = null;
$selectedCi = [];
if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM changes WHERE id = ?");
    $st->execute([$id]);
    $change = $st->fetch();
    if (!$change) {
        setFlashMessage('Değişiklik kaydı bulunamadı.', 'danger');
        redirect(ITSM_URL . 'changes.php');
    }
    $cs = $pdo->prepare("SELECT cmdb_item_id FROM change_cmdb_items WHERE change_id = ?");
    $cs->execute([$id]);
    $selectedCi = array_map('intval', $cs->fetchAll(PDO::FETCH_COLUMN));
}

$sourceTicket = null;
if ($ticketId > 0) {
    $st = $pdo->prepare("SELECT * FROM tickets WHERE id = ? AND deleted_at IS NULL");
    $st->execute([$ticketId]);
    $sourceTicket = $st->fetch() ?: null;
    if ($sourceTicket && !$problemId) {
        $problemId = (int)($sourceTicket['problem_id'] ?? 0);
    }
}
$sourceProblem = null;
if ($problemId > 0) {
    $st = $pdo->prepare("SELECT * FROM problems WHERE id = ?");
    $st->execute([$problemId]);
    $sourceProblem = $st->fetch() ?: null;
}

$problems = $pdo->query("SELECT id, problem_no, title FROM problems ORDER BY created_at DESC LIMIT 200")->fetchAll();
$cmdbItems = $pdo->query("SELECT id, ci_no, name, ci_type FROM cmdb_items ORDER BY name")->fetchAll();
$users = itsmAssignableUsers();

$defaultCi = $selectedCi;
if (!$change && $sourceTicket && !empty($sourceTicket['cmdb_item_id'])) {
    $defaultCi[] = (int)$sourceTicket['cmdb_item_id'];
}

$form = [
    'title' => $change['title'] ?? ($sourceTicket ? 'Değişiklik: ' . $sourceTicket['subject'] : ($sourceProblem ? 'Değişiklik: ' . $sourceProblem['title'] : '')),
    'description' => $change['description'] ?? ($sourceTicket['description'] ?? ($sourceProblem['description'] ?? '')),
    'status' => $change['status'] ?? 'draft',
    'change_type' => $change['change_type'] ?? ($sourceTicket ? 'normal' : 'normal'),
    'risk' => $change['risk'] ?? 'medium',
    'impact' => (int)($change['impact'] ?? ($sourceTicket['impact'] ?? ($sourceProblem['impact'] ?? 2))),
    'urgency' => (int)($change['urgency'] ?? ($sourceTicket['urgency'] ?? ($sourceProblem['urgency'] ?? 2))),
    'priority' => $change['priority'] ?? ($sourceTicket['priority'] ?? ($sourceProblem['priority'] ?? 'normal')),
    'problem_id' => (int)($change['problem_id'] ?? $problemId),
    'ticket_id' => (int)($change['ticket_id'] ?? $ticketId),
    'assigned_user_id' => (int)($change['assigned_user_id'] ?? ($sourceTicket['assigned_user_id'] ?? ($sourceProblem['assigned_user_id'] ?? 0))),
    'implementation_plan' => $change['implementation_plan'] ?? '',
    'rollback_plan' => $change['rollback_plan'] ?? '',
    'test_plan' => $change['test_plan'] ?? '',
    'scheduled_start' => $change['scheduled_start'] ?? '',
    'scheduled_end' => $change['scheduled_end'] ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    foreach (['title', 'description', 'implementation_plan', 'rollback_plan', 'test_plan'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    foreach (['status', 'change_type', 'risk', 'priority', 'scheduled_start', 'scheduled_end'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    $form['impact'] = max(1, min(3, (int)($_POST['impact'] ?? 2)));
    $form['urgency'] = max(1, min(3, (int)($_POST['urgency'] ?? 2)));
    $form['problem_id'] = (int)($_POST['problem_id'] ?? 0);
    $form['ticket_id'] = (int)($_POST['ticket_id'] ?? 0);
    $form['assigned_user_id'] = (int)($_POST['assigned_user_id'] ?? 0);
    $defaultCi = array_values(array_unique(array_map('intval', (array)($_POST['cmdb_item_ids'] ?? []))));
    $ticketId = $form['ticket_id'];

    if ($form['title'] === '') {
        $errors[] = 'Başlık zorunludur.';
    }
    if (!array_key_exists($form['status'], itsmChangeStatuses())) {
        $form['status'] = 'draft';
    }
    if (!array_key_exists($form['change_type'], itsmChangeTypes())) {
        $form['change_type'] = 'normal';
    }
    if (!array_key_exists($form['risk'], itsmRiskLabels())) {
        $form['risk'] = 'medium';
    }
    if (!array_key_exists($form['priority'], itsmPriorityLabels())) {
        $form['priority'] = 'normal';
    }
    foreach (['scheduled_start', 'scheduled_end'] as $dt) {
        if ($form[$dt] !== '' && strtotime($form[$dt]) === false) {
            $form[$dt] = '';
        } elseif ($form[$dt] !== '') {
            $form[$dt] = date('Y-m-d H:i:s', strtotime($form[$dt]));
        }
    }
    if ($form['scheduled_start'] !== '' && $form['scheduled_end'] !== '' && $form['scheduled_end'] < $form['scheduled_start']) {
        $errors[] = 'Planlanan bitiş, başlangıçtan önce olamaz.';
    }

    if (empty($errors)) {
        $pdo->beginTransaction();
        try {
            if ($change) {
                $pdo->prepare("UPDATE changes SET title=?, description=?, status=?, change_type=?, risk=?, impact=?, urgency=?, priority=?,
                                      problem_id=?, ticket_id=?, assigned_user_id=?, implementation_plan=?, rollback_plan=?, test_plan=?,
                                      scheduled_start=?, scheduled_end=?,
                                      implemented_at = CASE WHEN ? IN ('review','done') THEN COALESCE(implemented_at, NOW()) ELSE implemented_at END
                                WHERE id = ?")
                    ->execute([
                        $form['title'], $form['description'] ?: null, $form['status'], $form['change_type'], $form['risk'], $form['impact'], $form['urgency'], $form['priority'],
                        $form['problem_id'] ?: null, $form['ticket_id'] ?: null, $form['assigned_user_id'] ?: null,
                        $form['implementation_plan'] ?: null, $form['rollback_plan'] ?: null, $form['test_plan'] ?: null,
                        $form['scheduled_start'] ?: null, $form['scheduled_end'] ?: null, $form['status'], $id,
                    ]);
                $changeId = $id;
            } else {
                $no = itsmNextModuleNo('changes', 'CHG');
                $pdo->prepare("INSERT INTO changes (change_no, title, description, status, change_type, risk, impact, urgency, priority,
                                      problem_id, ticket_id, assigned_user_id, implementation_plan, rollback_plan, test_plan,
                                      scheduled_start, scheduled_end, created_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([
                        $no, $form['title'], $form['description'] ?: null, $form['status'], $form['change_type'], $form['risk'], $form['impact'], $form['urgency'], $form['priority'],
                        $form['problem_id'] ?: null, $form['ticket_id'] ?: null, $form['assigned_user_id'] ?: null,
                        $form['implementation_plan'] ?: null, $form['rollback_plan'] ?: null, $form['test_plan'] ?: null,
                        $form['scheduled_start'] ?: null, $form['scheduled_end'] ?: null, (int)$_SESSION['user_id'],
                    ]);
                $changeId = (int)$pdo->lastInsertId();
                if ($ticketId > 0) {
                    itsmDeriveFromTicket($ticketId, 'change', $changeId, $no, 'Değişiklik');
                }
            }
            $pdo->prepare("DELETE FROM change_cmdb_items WHERE change_id = ?")->execute([$changeId]);
            auditLog('itsm.changes', 'change_cmdb_items', $changeId, 'sync');
            $ins = $pdo->prepare("INSERT IGNORE INTO change_cmdb_items (change_id, cmdb_item_id) VALUES (?, ?)");
            $validCi = array_column($cmdbItems, 'id');
            foreach ($defaultCi as $ciId) {
                if ($ciId > 0 && in_array($ciId, array_map('intval', $validCi), true)) {
                    $ins->execute([$changeId, $ciId]);
                }
            }
            $pdo->commit();
            setFlashMessage($change ? 'Değişiklik güncellendi.' : 'Değişiklik oluşturuldu.', 'success');
            redirect(ITSM_URL . 'change_view.php?id=' . $changeId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[itsm-change-save] ' . $e->getMessage());
            $errors[] = 'Değişiklik kaydedilemedi. Lütfen tekrar deneyin.';
        }
    }
}

$pageTitle = $change ? 'Değişikliği Düzenle · ' . $change['change_no'] : 'Yeni Değişiklik';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-arrow-left-right me-2"></i><?= $change ? 'Değişikliği Düzenle' : 'Yeni Değişiklik' ?></h1>
        <p class="text-muted mb-0">
            <?php if ($change): ?><?= e($change['change_no']) ?>
            <?php elseif ($sourceTicket): ?><i class="bi bi-link-45deg"></i> Kaynak çağrı: <?= e($sourceTicket['ticket_no']) ?> · <?= e($sourceTicket['subject']) ?>
            <?php elseif ($sourceProblem): ?><i class="bi bi-link-45deg"></i> Kaynak sorun: <?= e($sourceProblem['problem_no']) ?> · <?= e($sourceProblem['title']) ?>
            <?php else: ?>Planlama, risk değerlendirmesi ve geri alma planı<?php endif; ?>
        </p>
    </div>
    <a href="<?= $change ? ITSM_URL . 'change_view.php?id=' . (int)$change['id'] : ITSM_URL . 'changes.php' ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>">
    <input type="hidden" name="ticket_id" value="<?= (int)$form['ticket_id'] ?>">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Değişiklik Bilgileri</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="title">Başlık <span class="text-danger">*</span></label>
                    <input type="text" name="title" id="title" class="form-control" maxlength="255" value="<?= e($form['title']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="description">Açıklama / gerekçe</label>
                    <textarea name="description" id="description" class="form-control" rows="4"><?= e($form['description']) ?></textarea>
                </div>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label" for="implementation_plan">Uygulama planı</label>
                        <textarea name="implementation_plan" id="implementation_plan" class="form-control" rows="3"><?= e($form['implementation_plan']) ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="rollback_plan">Geri alma planı (rollback)</label>
                        <textarea name="rollback_plan" id="rollback_plan" class="form-control" rows="3"><?= e($form['rollback_plan']) ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="test_plan">Test planı</label>
                        <textarea name="test_plan" id="test_plan" class="form-control" rows="3"><?= e($form['test_plan']) ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-hdd-network me-2"></i>Etkilenen CMDB Öğeleri</div>
            <div class="card-body">
                <?php if (empty($cmdbItems)): ?>
                    <p class="text-muted mb-0">Henüz CMDB öğesi yok. <a href="<?= ITSM_URL ?>cmdb_form.php">CMDB öğesi ekleyin</a>.</p>
                <?php else: ?>
                <div class="row g-2">
                    <?php foreach ($cmdbItems as $ci): ?>
                    <div class="col-md-6">
                        <div class="form-check border rounded p-2 ps-4">
                            <input class="form-check-input" type="checkbox" name="cmdb_item_ids[]" id="ci_<?= (int)$ci['id'] ?>" value="<?= (int)$ci['id'] ?>" <?= in_array((int)$ci['id'], $defaultCi, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="ci_<?= (int)$ci['id'] ?>">
                                <?= e($ci['ci_no'] . ' · ' . $ci['name']) ?>
                                <span class="small text-muted">(<?= e(itsmCiTypes()[$ci['ci_type']] ?? $ci['ci_type']) ?>)</span>
                            </label>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i>Planlama ve Risk</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="status">Durum</label>
                    <select name="status" id="status" class="form-select">
                        <?php foreach (itsmChangeStatuses() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label" for="change_type">Tür</label>
                        <select name="change_type" id="change_type" class="form-select">
                            <?php foreach (itsmChangeTypes() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['change_type'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="risk">Risk</label>
                        <select name="risk" id="risk" class="form-select">
                            <?php foreach (itsmRiskLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['risk'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-4">
                        <label class="form-label" for="impact">Etki</label>
                        <select name="impact" id="impact" class="form-select">
                            <?php foreach (itsmMatrixImpactLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['impact'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label" for="urgency">Aciliyet</label>
                        <select name="urgency" id="urgency" class="form-select">
                            <?php foreach (itsmMatrixUrgencyLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['urgency'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label" for="priority">Öncelik</label>
                        <select name="priority" id="priority" class="form-select">
                            <?php foreach (itsmPriorityLabels() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['priority'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="scheduled_start">Planlanan başlangıç</label>
                    <input type="datetime-local" name="scheduled_start" id="scheduled_start" class="form-control" value="<?= $form['scheduled_start'] ? e(date('Y-m-d\TH:i', strtotime($form['scheduled_start']))) : '' ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="scheduled_end">Planlanan bitiş</label>
                    <input type="datetime-local" name="scheduled_end" id="scheduled_end" class="form-control" value="<?= $form['scheduled_end'] ? e(date('Y-m-d\TH:i', strtotime($form['scheduled_end']))) : '' ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="problem_id">İlgili sorun</label>
                    <select name="problem_id" id="problem_id" class="form-select">
                        <option value="0">Seçilmedi</option>
                        <?php foreach ($problems as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= $form['problem_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['problem_no'] . ' · ' . mb_substr($p['title'], 0, 50)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="assigned_user_id">Uygulayıcı</label>
                    <select name="assigned_user_id" id="assigned_user_id" class="form-select">
                        <option value="0">Atanmadı</option>
                        <?php foreach ($users as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $form['assigned_user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> <?= $change ? 'Güncelle' : 'Değişikliği Kaydet' ?></button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
