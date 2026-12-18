<?php
/** Proars CRM - E-posta: mailden aksiyon (görev / hatırlatma / toplantı) + bağlantı/silme işlemleri */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();

$messageId = (int)($_POST['message_id'] ?? $_GET['message_id'] ?? 0);
$msg = emailFindVisibleMessage($pdo, $messageId);
if (!$msg) {
    setFlashMessage('Mail bulunamadı veya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/email/index.php');
}
$viewUrl = BASE_URL . 'modules/email/view.php?id=' . $messageId;
$canCreateActivity = canAccessModule('crm.activities', 'manage');

$kindLabels = ['task' => 'Görev', 'reminder' => 'Hatırlatma', 'meeting' => 'Toplantı'];
$kindTypes = ['task' => 'follow_up', 'reminder' => 'reminder', 'meeting' => 'meeting'];

/* ---------- POST işlemleri ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect($viewUrl);
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'link_add') {
        $type = (string)($_POST['entity_type'] ?? '');
        $entityId = (int)($_POST['entity_id'] ?? 0);
        $types = emailEntityTypes();
        if (!isset($types[$type]) || $entityId <= 0) {
            setFlashMessage('Bağlanacak kayıt seçilmedi.', 'warning');
            redirect($viewUrl);
        }
        if (!emailCanAccessEntity($type)) {
            setFlashMessage('Bu kayıt türüne erişim yetkiniz yok.', 'danger');
            redirect($viewUrl);
        }
        $summary = emailEntitySummary($pdo, $type, $entityId);
        if (empty($summary['exists'])) {
            setFlashMessage('Seçilen kayıt bulunamadı.', 'danger');
            redirect($viewUrl);
        }
        $stmt = $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE created_by = VALUES(created_by)');
        $stmt->execute([$messageId, $type, $entityId, $userId]);
        setFlashMessage($types[$type]['short'] . ' bağlandı: ' . $summary['title'], 'success');
        redirect($viewUrl);
    }

    if ($action === 'link_remove') {
        $type = (string)($_POST['entity_type'] ?? '');
        $entityId = (int)($_POST['entity_id'] ?? 0);
        if (isset(emailEntityTypes()[$type]) && $entityId > 0 && emailCanAccessEntity($type)) {
            $pdo->prepare('DELETE FROM mail_links WHERE message_id = ? AND entity_type = ? AND entity_id = ?')
                ->execute([$messageId, $type, $entityId]);
            setFlashMessage('Bağlantı kaldırıldı.', 'info');
        }
        redirect($viewUrl);
    }

    if ($action === 'create_action') {
        if (!$canCreateActivity) {
            setFlashMessage('Aktivite oluşturmak için yönetim yetkiniz bulunmuyor.', 'danger');
            redirect($viewUrl);
        }
        $kind = (string)($_POST['kind'] ?? '');
        if (!isset($kindTypes[$kind])) {
            setFlashMessage('Geçersiz aksiyon türü.', 'danger');
            redirect($viewUrl);
        }
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
            setFlashMessage('Konu zorunludur (en fazla 255 karakter).', 'danger');
            redirect(BASE_URL . 'modules/email/action.php?message_id=' . $messageId . '&kind=' . urlencode($kind));
        }
        $description = trim((string)($_POST['description'] ?? ''));
        $due = trim((string)($_POST['due_date'] ?? date('Y-m-d')));
        $dObj = DateTime::createFromFormat('Y-m-d', $due);
        if (!$dObj || $dObj->format('Y-m-d') !== $due) {
            $due = date('Y-m-d');
        }
        $timeRe = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $start = trim((string)($_POST['start_time'] ?? ''));
        $end = trim((string)($_POST['end_time'] ?? ''));
        $start = preg_match($timeRe, $start) ? $start . ':00' : null;
        $end = preg_match($timeRe, $end) ? $end . ':00' : null;
        if ($start !== null && $end !== null && $end <= $start) {
            setFlashMessage('Bitiş saati başlangıç saatinden sonra olmalı.', 'danger');
            redirect(BASE_URL . 'modules/email/action.php?message_id=' . $messageId . '&kind=' . urlencode($kind));
        }
        // Takvim uyumu: toplantı için saat aralığı anlamlı olsun
        if ($kind === 'meeting' && $start === null) {
            $start = '09:00:00';
            $end = $end ?: '10:00:00';
        }

        $ownerId = (int)($_POST['owner_id'] ?? 0);
        if ($ownerId <= 0) $ownerId = $userId;
        $oCheck = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $oCheck->execute([$ownerId]);
        if (!$oCheck->fetchColumn()) $ownerId = $userId;
        if ($ownerId <= 0) {
            setFlashMessage('Geçerli bir sorumlu seçin.', 'danger');
            redirect(BASE_URL . 'modules/email/action.php?message_id=' . $messageId . '&kind=' . urlencode($kind));
        }

        // Mail bir firmaya bağlıysa ve kullanıcı müşteri modülüne erişebiliyorsa aktiviteye de müşteri olarak yaz
        $customerId = null;
        if (emailCanAccessEntity('customer')) {
            $cStmt = $pdo->prepare("SELECT entity_id FROM mail_links WHERE message_id = ? AND entity_type = 'customer' ORDER BY id DESC LIMIT 1");
            $cStmt->execute([$messageId]);
            $cVal = $cStmt->fetchColumn();
            if ($cVal) {
                $cExists = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
                $cExists->execute([(int)$cVal]);
                if ($cExists->fetchColumn()) $customerId = (int)$cVal;
            }
        }
        $projectId = null;
        if ($customerId !== null) {
            $pStmt = $pdo->prepare('SELECT id FROM projects WHERE customer_id = ? LIMIT 1');
            $pStmt->execute([$customerId]);
            $pId = $pStmt->fetchColumn();
            if ($pId) $projectId = (int)$pId;
        }

        $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM activities')->fetchColumn();
        $activityNo = 'ACT-' . date('Y') . '-' . str_pad((string)$nextId, 6, '0', STR_PAD_LEFT);
        $notes = $kindLabels[$kind] . ' — maile dayalı oluşturuldu. Kaynak mail #' . $messageId . ': ' . (string)($msg['subject'] ?? '');

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO activities
                    (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
                     due_date, start_time, end_time, reminder_date, status, completed_at, notes,
                     billable, rate, customer_id, project_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'manual', NULL, ?, ?, ?, ?, NULL, 'pending', NULL, ?, 0, 0.00, ?, ?, NOW(), NOW())"
            );
            $stmt->execute([$activityNo, $kindTypes[$kind], $title, $description, $ownerId, $due, $start, $end, $notes, $customerId, $projectId]);
            $activityId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at)
                VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE created_by = VALUES(created_by)')
                ->execute([$messageId, 'activity', $activityId, $userId]);
        } catch (Throwable $e) {
            error_log('[email/action] aktivite kaydi: ' . $e->getMessage());
            setFlashMessage('Kayıt oluşturulamadı. Lütfen tekrar deneyin.', 'danger');
            redirect(BASE_URL . 'modules/email/action.php?message_id=' . $messageId . '&kind=' . urlencode($kind));
        }
        setFlashMessage($kindLabels[$kind] . ' oluşturuldu: ' . $activityNo, 'success');
        redirect($viewUrl);
    }

    if ($action === 'delete') {
        if ($msg['folder'] === 'drafts') {
            setFlashMessage('Taslaklar çöp kutusuna taşınmaz; Taslaklar klasöründen yönetin.', 'warning');
            redirect($viewUrl);
        }
        $pdo->prepare("UPDATE mail_messages SET folder = 'trash', updated_at = NOW() WHERE id = ? AND deleted_at IS NULL")
            ->execute([$messageId]);
        setFlashMessage('Mail çöp kutusuna taşındı.', 'info');
        redirect(BASE_URL . 'modules/email/index.php?folder=inbox');
    }

    if ($action === 'restore') {
        if ($msg['folder'] === 'trash') {
            $isDraft = $msg['direction'] === 'out' && in_array((string)($msg['send_status'] ?? ''), ['none', 'failed'], true);
            $target = $isDraft ? 'drafts' : ($msg['direction'] === 'out' ? 'sent' : 'inbox');
            $pdo->prepare('UPDATE mail_messages SET folder = ?, updated_at = NOW() WHERE id = ?')->execute([$target, $messageId]);
            setFlashMessage($isDraft ? 'Taslak Taslaklar klasörüne geri alındı.' : 'Mail geri alındı.', 'success');
            redirect(BASE_URL . 'modules/email/index.php?folder=' . $target);
        }
        redirect(BASE_URL . 'modules/email/index.php?folder=' . ($msg['direction'] === 'out' ? 'sent' : 'inbox'));
    }

    if ($action === 'purge') {
        if ($msg['folder'] === 'trash') {
            $pdo->prepare('DELETE FROM mail_attachments WHERE message_id = ?')->execute([$messageId]);
            $pdo->prepare('DELETE FROM mail_links WHERE message_id = ?')->execute([$messageId]);
            $pdo->prepare('DELETE FROM mail_messages WHERE id = ?')->execute([$messageId]);
            setFlashMessage('Mail kalıcı olarak silindi.', 'info');
        }
        redirect(BASE_URL . 'modules/email/index.php?folder=trash');
    }

    if ($action === 'mark_unread') {
        $pdo->prepare('UPDATE mail_messages SET is_read = 0, updated_at = NOW() WHERE id = ?')->execute([$messageId]);
        setFlashMessage('Mail okunmamış olarak işaretlendi.', 'info');
        redirect(BASE_URL . 'modules/email/index.php?folder=' . e((string)$msg['folder']));
    }

    if ($action === 'mark_read') {
        $pdo->prepare('UPDATE mail_messages SET is_read = 1, updated_at = NOW() WHERE id = ?')->execute([$messageId]);
        redirect($viewUrl);
    }
    redirect($viewUrl);
}

/* ---------- GET: aksiyon formu (görev / hatırlatma / toplantı) ---------- */
$kind = (string)($_GET['kind'] ?? 'task');
if (!isset($kindTypes[$kind])) {
    redirect($viewUrl);
}
if (!$canCreateActivity) {
    setFlashMessage('Aktivite oluşturmak için yönetim yetkiniz bulunmuyor.', 'danger');
    redirect($viewUrl);
}

$suggest = emailExtractSuggestions($msg);
$titleSuggestion = $kindLabels[$kind] . ': ' . $suggest['title'];
$users = $pdo->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_ASSOC);
$pageTitle = $kindLabels[$kind] . ' Oluştur';
require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi <?= $kind === 'meeting' ? 'bi-calendar-event' : ($kind === 'reminder' ? 'bi-alarm' : 'bi-check2-square') ?> me-2"></i><?= e($kindLabels[$kind]) ?> Oluştur</h1>
            <p>Mail içeriğinden önerilen bilgiler dolduruldu. Kaydetmeden önce düzenleyebilirsiniz.</p>
        </div>
        <a href="<?= e($viewUrl) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Maile dön</a>
    </div>

    <div class="card mb-4">
        <div class="card-body d-flex flex-wrap gap-2 align-items-center" style="font-size:13px;">
            <span class="email-badge"><i class="bi bi-envelope"></i> Kaynak mail #<?= (int)$msg['id'] ?></span>
            <span class="fw-semibold"><?= e((string)$msg['subject']) ?></span>
            <span class="text-muted"><?= e((string)$msg['from_email']) ?></span>
        </div>
    </div>

    <div class="card form-card email-form-card">
        <div class="card-header"><i class="bi bi-pencil-square me-2"></i><?= e($kindLabels[$kind]) ?> Bilgileri</div>
        <form method="POST" action="action.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_action">
            <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
            <input type="hidden" name="kind" value="<?= e($kind) ?>">
            <div class="card-body">
                <p class="form-section-title">Öneri mail içeriğinden çıkarıldı</p>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label" for="aTitle">Konu <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="aTitle" name="title" maxlength="255" required value="<?= e($titleSuggestion) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="aDate">Tarih <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="aDate" name="due_date" required value="<?= e($suggest['date']) ?>">
                    </div>
                    <?php if ($kind === 'meeting'): ?>
                    <div class="col-md-4">
                        <label class="form-label" for="aStart">Başlangıç saati</label>
                        <input type="time" class="form-control" id="aStart" name="start_time" value="<?= e($suggest['start'] ?: '09:00') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="aEnd">Bitiş saati</label>
                        <input type="time" class="form-control" id="aEnd" name="end_time" value="<?= e($suggest['end'] ?: '10:00') ?>">
                    </div>
                    <?php else: ?>
                    <div class="col-md-4">
                        <label class="form-label" for="aOwner">Sorumlu</label>
                        <select class="form-select" id="aOwner" name="owner_id">
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>" <?= (int)$u['id'] === $userId ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="aStartOpt">Saat (isteğe bağlı)</label>
                        <input type="time" class="form-control" id="aStartOpt" name="start_time" value="<?= e($suggest['start']) ?>">
                    </div>
                    <?php endif; ?>
                    <?php if ($kind === 'meeting'): ?>
                    <div class="col-md-4 offset-md-4">
                        <label class="form-label" for="aOwner2">Sorumlu</label>
                        <select class="form-select" id="aOwner2" name="owner_id">
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>" <?= (int)$u['id'] === $userId ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="col-12">
                        <label class="form-label" for="aDesc">Açıklama</label>
                        <textarea class="form-control" id="aDesc" name="description" rows="6"><?= e($suggest['description']) ?></textarea>
                        <div class="form-text">
                            <?php if ($kind === 'meeting'): ?>
                                Toplantı, Takvim'de etkinlik türü "Toplantı" olarak ve Aktivite Modülü'nde görünür.
                            <?php elseif ($kind === 'reminder'): ?>
                                Hatırlatma, Aktivite Modülü'nde "Hatırlatma" türünde kayıt olarak görünür.
                            <?php else: ?>
                                Görev, Aktivite Modülü'nde "Takip" türünde kayıt olarak görünür.
                            <?php endif; ?>
                            Kayıt bu maile bağlanır.
                        </div>
                    </div>
                </div>
            </div>
            <div class="email-compose-actions">
                <a href="<?= e($viewUrl) ?>" class="btn btn-outline-secondary">İptal</a>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i> <?= e($kindLabels[$kind]) ?> Oluştur</button>
            </div>
        </form>
    </div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
