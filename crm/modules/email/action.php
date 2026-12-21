<?php
/** Proars CRM - E-posta: mailden aksiyon (görev / hatırlatma / toplantı) + bağlantı/silme işlemleri */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'audit.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();

$messageId = (int)($_POST['message_id'] ?? $_GET['message_id'] ?? 0);
$folderActions = ['folder_add', 'folder_rename', 'folder_delete', 'folder_reorder', 'saved_search_save', 'saved_search_delete'];
$requestedAction = (string)($_POST['action'] ?? '');
$noMessageAction = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($requestedAction, $folderActions, true);
// GET aksiyon formudur; POST'ta yalnız create_action aktivite yönetim yetkisi ister.
if ($_SERVER['REQUEST_METHOD'] === 'GET' || $requestedAction === 'create_action') {
    requireModuleAccess('crm.activities', 'manage');
}
$msg = $noMessageAction ? null : emailFindVisibleMessage($pdo, $messageId);
if (!$noMessageAction && !$msg) {
    setFlashMessage('Mail bulunamadı veya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/email/index.php');
}
$viewUrl = BASE_URL . 'modules/email/view.php?id=' . $messageId;
$isAjax = !empty($_POST['ajax']) || !empty($_GET['ajax']);
$jsonOut = static function (array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

$kindLabels = ['task' => 'Görev', 'reminder' => 'Hatırlatma', 'meeting' => 'Toplantı'];
$kindTypes = ['task' => 'follow_up', 'reminder' => 'reminder', 'meeting' => 'meeting'];

/* ---------- POST işlemleri ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // AJAX işlemleri aynı oturumdaki diğer sekmeleri/iframe'i (ör. açık compose formu) bozmasın diye token tüketilmez.
    if (!validateCSRFToken(!$isAjax)) {
        if ($isAjax) {
            $jsonOut(['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], 403);
        }
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect($viewUrl);
    }
    $action = $requestedAction;

    if ($action === 'link_add') {
        $type = (string)($_POST['entity_type'] ?? '');
        $entityId = (int)($_POST['entity_id'] ?? 0);
        $types = emailEntityTypes();
        if (!isset($types[$type]) || $entityId <= 0) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Bağlanacak kayıt seçilmedi.'], 422);
            setFlashMessage('Bağlanacak kayıt seçilmedi.', 'warning');
            redirect($viewUrl);
        }
        if (!emailCanAccessEntity($type)) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Bu kayıt türüne erişim yetkiniz yok.'], 403);
            setFlashMessage('Bu kayıt türüne erişim yetkiniz yok.', 'danger');
            redirect($viewUrl);
        }
        $summary = emailEntitySummary($pdo, $type, $entityId);
        if (empty($summary['exists'])) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Seçilen kayıt bulunamadı.'], 404);
            setFlashMessage('Seçilen kayıt bulunamadı.', 'danger');
            redirect($viewUrl);
        }
        $stmt = $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE created_by = VALUES(created_by)');
        $stmt->execute([$messageId, $type, $entityId, $userId]);
        if ($isAjax) {
            $jsonOut(['ok' => true, 'message' => $types[$type]['short'] . ' bağlandı: ' . $summary['title'], 'links' => emailMessageLinks($pdo, $messageId), 'csrf_token' => generateCSRFToken()]);
        }
        setFlashMessage($types[$type]['short'] . ' bağlandı: ' . $summary['title'], 'success');
        redirect($viewUrl);
    }

    if ($action === 'link_remove') {
        $type = (string)($_POST['entity_type'] ?? '');
        $entityId = (int)($_POST['entity_id'] ?? 0);
        if (isset(emailEntityTypes()[$type]) && $entityId > 0 && emailCanAccessEntity($type)) {
            $pdo->prepare('DELETE FROM mail_links WHERE message_id = ? AND entity_type = ? AND entity_id = ?')
                ->execute([$messageId, $type, $entityId]);
            auditLog('crm.email', 'mail_links', $messageId, 'unlink', ['entity_type' => $type, 'entity_id' => $entityId]);
            if ($isAjax) {
                $jsonOut(['ok' => true, 'message' => 'Bağlantı kaldırıldı.', 'links' => emailMessageLinks($pdo, $messageId), 'csrf_token' => generateCSRFToken()]);
            }
            setFlashMessage('Bağlantı kaldırıldı.', 'info');
        }
        if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Bağlantı bulunamadı.'], 404);
        redirect($viewUrl);
    }

    if ($action === 'create_action') {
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
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Taslaklar çöp kutusuna taşınmaz; Taslaklar klasöründen yönetin.'], 422);
            setFlashMessage('Taslaklar çöp kutusuna taşınmaz; Taslaklar klasöründen yönetin.', 'warning');
            redirect($viewUrl);
        }
        // Bağlı kayıtlar: mail önce her bir bağlı kayda kopyalanır, sonra çöp kutusuna taşınır.
        $copyLinks = [];
        foreach (emailMessageLinks($pdo, $messageId) as $l) {
            if (!empty($l['exists'])) {
                $copyLinks[] = $l;
            }
        }
        $copyCount = 0;
        $origFolder = (string)$msg['folder'];
        $pdo->beginTransaction();
        try {
            foreach ($copyLinks as $l) {
                emailCopyMessageToEntity($pdo, $msg, (string)$l['type'], (int)$l['id'], $userId);
                $copyCount++;
            }
            $prevFolder = $origFolder !== 'trash' ? $origFolder : ($msg['folder_before_trash'] ?? null);
            $pdo->prepare("UPDATE mail_messages SET folder_before_trash = ?, folder = 'trash', updated_at = NOW() WHERE id = ? AND deleted_at IS NULL")
                ->execute([$prevFolder, $messageId]);
            $pdo->commit();
            // Sunucuda da silindi olarak isaretle (en iyi caba).
            emailPushImapFlags($pdo, $messageId, ['\\Seen', '\\Deleted'], []);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[email/action] delete copy: ' . $e->getMessage());
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Mail silinemedi. Lütfen tekrar deneyin.'], 500);
            setFlashMessage('Mail silinemedi. Lütfen tekrar deneyin.', 'danger');
            redirect($viewUrl);
        }
        $notice = $copyCount > 0 ? 'Mail bağlı kayda kopyalandı, ardından silindi.' : 'Mail çöp kutusuna taşındı.';
        if ($isAjax) {
            $jsonOut([
                'ok' => true,
                'copied' => $copyCount > 0,
                'copy_count' => $copyCount,
                'links' => $copyLinks,
                'message' => $notice,
                'csrf_token' => generateCSRFToken(),
            ]);
        }
        setFlashMessage($notice, $copyCount > 0 ? 'success' : 'info');
        $backFolder = ($msg['folder'] ?? 'inbox');
        $backCf = trim((string)($msg['custom_folder'] ?? ''));
        if ($backCf !== '') {
            redirect(BASE_URL . 'modules/email/index.php?cf=' . rawurlencode($backCf));
        }
        redirect(BASE_URL . 'modules/email/index.php?folder=' . rawurlencode(in_array($backFolder, ['inbox', 'sent', 'drafts'], true) ? $backFolder : 'inbox'));
    }

    if ($action === 'restore') {
        if ($msg['folder'] === 'trash') {
            $isDraft = $msg['direction'] === 'out' && in_array((string)($msg['send_status'] ?? ''), ['none', 'failed'], true);
            $prev = (string)($msg['folder_before_trash'] ?? '');
            if (in_array($prev, ['inbox', 'sent', 'drafts'], true)) {
                $target = $prev;
            } else {
                $target = $isDraft ? 'drafts' : ($msg['direction'] === 'out' ? 'sent' : 'inbox');
            }
            $pdo->prepare('UPDATE mail_messages SET folder = ?, folder_before_trash = NULL, updated_at = NOW() WHERE id = ?')->execute([$target, $messageId]);
            emailPushImapFlags($pdo, $messageId, [], ['\\Deleted']);
            if ($isAjax) $jsonOut(['ok' => true, 'message' => $isDraft ? 'Taslak Taslaklar klasörüne geri alındı.' : 'Mail geri alındı.', 'folder' => $target, 'csrf_token' => generateCSRFToken()]);
            setFlashMessage($isDraft ? 'Taslak Taslaklar klasörüne geri alındı.' : 'Mail geri alındı.', 'success');
            $cfBack = trim((string)($msg['custom_folder'] ?? ''));
            if ($cfBack !== '') {
                redirect(BASE_URL . 'modules/email/index.php?cf=' . rawurlencode($cfBack));
            }
            redirect(BASE_URL . 'modules/email/index.php?folder=' . $target);
        }
        redirect(BASE_URL . 'modules/email/index.php?folder=' . ($msg['direction'] === 'out' ? 'sent' : 'inbox'));
    }

    if ($action === 'purge') {
        if ($msg['folder'] !== 'trash') {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Yalnızca çöp kutusundaki mailler kalıcı olarak silinebilir.', 'csrf_token' => generateCSRFToken()], 422);
            setFlashMessage('Yalnızca çöp kutusundaki mailler kalıcı olarak silinebilir.', 'warning');
            redirect($viewUrl);
        }
        if (!emailPurgeMessage($pdo, $messageId)) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Mail kalıcı olarak silinemedi.', 'csrf_token' => generateCSRFToken()], 500);
            setFlashMessage('Mail kalıcı olarak silinemedi.', 'error');
            redirect($viewUrl);
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Mail kalıcı olarak silindi.', 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Mail kalıcı olarak silindi.', 'info');
        redirect(BASE_URL . 'modules/email/index.php?folder=trash');
    }

    if ($action === 'snooze') {
        $snoozeUntil = trim((string)($_POST['snooze_until'] ?? ''));
        if ($snoozeUntil === '') {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Erteleme zamanı belirtilmedi.', 'csrf_token' => generateCSRFToken()], 422);
            setFlashMessage('Erteleme zamanı belirtilmedi.', 'warning');
            redirect($viewUrl);
        }
        $ts = strtotime($snoozeUntil);
        if ($ts === false || $ts <= time()) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Geçersiz erteleme zamanı.', 'csrf_token' => generateCSRFToken()], 422);
            setFlashMessage('Geçersiz erteleme zamanı.', 'warning');
            redirect($viewUrl);
        }
        $snoozeDt = date('Y-m-d H:i:s', $ts);
        $pdo->prepare("UPDATE mail_messages SET folder_before_trash = folder, folder = 'snoozed', snooze_until = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL")
            ->execute([$snoozeDt, $messageId]);
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Mail ertelendi.', 'snooze_until' => $snoozeDt, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Mail ertelendi: ' . $snoozeDt, 'info');
        redirect(BASE_URL . 'modules/email/index.php?folder=inbox');
    }

    if ($action === 'mark_unread') {
        $pdo->prepare('UPDATE mail_messages SET is_read = 0, updated_at = NOW() WHERE id = ?')->execute([$messageId]);
        emailPushImapFlags($pdo, $messageId, [], ['\\Seen']);
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Mail okunmadı olarak işaretlendi.', 'is_read' => 0, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Mail okunmadı olarak işaretlendi.', 'info');
        redirect(BASE_URL . 'modules/email/index.php?folder=' . e((string)$msg['folder']));
    }

    if ($action === 'mark_read') {
        $pdo->prepare('UPDATE mail_messages SET is_read = 1, updated_at = NOW() WHERE id = ?')->execute([$messageId]);
        emailPushImapFlags($pdo, $messageId, ['\\Seen'], []);
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Mail okundu olarak işaretlendi.', 'is_read' => 1, 'csrf_token' => generateCSRFToken()]);
        redirect($viewUrl);
    }

    if ($action === 'star') {
        $newStar = (int)!($msg['is_starred'] ?? 0);
        $pdo->prepare('UPDATE mail_messages SET is_starred = ?, updated_at = NOW() WHERE id = ?')->execute([$newStar, $messageId]);
        emailPushImapFlags($pdo, $messageId, $newStar ? ['\\Flagged'] : [], $newStar ? [] : ['\\Flagged']);
        if ($isAjax) $jsonOut(['ok' => true, 'is_starred' => $newStar, 'csrf_token' => generateCSRFToken()]);
        redirect($viewUrl);
    }

    if ($action === 'attach_to_entity') {
        $type = (string)($_POST['entity_type'] ?? '');
        $entityId = (int)($_POST['entity_id'] ?? 0);
        $attachmentId = (int)($_POST['attachment_id'] ?? 0);
        $res = emailAttachAttachmentToEntity($pdo, $type, $entityId, $attachmentId, $messageId, $userId);
        if ($isAjax) {
            $jsonOut(['ok' => !empty($res['ok']), 'message' => (string)($res['message'] ?? ''), 'error' => (string)($res['error'] ?? ''), 'csrf_token' => generateCSRFToken()], !empty($res['ok']) ? 200 : 422);
        }
        setFlashMessage(!empty($res['ok']) ? (string)$res['message'] : (string)($res['error'] ?? 'Ek eklenemedi.'), !empty($res['ok']) ? 'success' : 'danger');
        redirect($viewUrl);
    }

    if ($action === 'folder_add') {
        $name = trim((string)($_POST['name'] ?? ''));
        $name = preg_replace('/\\s+/u', ' ', $name) ?? $name;
        if ($name === '' || mb_strlen($name, 'UTF-8') > 60) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Klasör adı 1-60 karakter olmalı.'], 422);
            setFlashMessage('Klasör adı 1-60 karakter olmalı.', 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        }
        $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order) + 1, 0) FROM mail_folders WHERE user_id = ?');
        $maxStmt->execute([$userId]);
        $sortOrder = (int)$maxStmt->fetchColumn();
        $pdo->prepare('INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE name = VALUES(name)')
            ->execute([$userId, $name, $sortOrder]);
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Klasör oluşturuldu: ' . $name, 'folder' => $name, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Klasör oluşturuldu: ' . $name, 'success');
        redirect(BASE_URL . 'modules/email/index.php?cf=' . rawurlencode($name));
    }

    if ($action === 'folder_rename') {
        $oldName = trim((string)($_POST['old_name'] ?? ''));
        $oldName = preg_replace('/\s+/u', ' ', $oldName) ?? $oldName;
        $newName = trim((string)($_POST['new_name'] ?? ''));
        $newName = preg_replace('/\s+/u', ' ', $newName) ?? $newName;
        $failRename = static function (string $error, int $code) use ($isAjax, $jsonOut): void {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => $error], $code);
            setFlashMessage($error, 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        };
        if ($oldName === '' || $newName === '' || mb_strlen($newName, 'UTF-8') > 60) {
            $failRename('Klasör adı 1-60 karakter olmalı.', 422);
        }
        $folders = emailUserFolders($pdo, $userId, emailIsAdmin());
        if (!in_array($oldName, $folders, true)) {
            $failRename('Klasör bulunamadı.', 404);
        }
        if ($newName !== $oldName && in_array($newName, $folders, true)) {
            $failRename('Bu adla bir klasör zaten var.', 422);
        }
        try {
            $pdo->beginTransaction();
            if ($newName !== $oldName) {
                $upd = $pdo->prepare('UPDATE mail_folders SET name = ? WHERE user_id = ? AND name = ?');
                $upd->execute([$newName, $userId, $oldName]);
                if ($upd->rowCount() === 0) {
                    $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order) + 1, 0) FROM mail_folders WHERE user_id = ?');
                    $maxStmt->execute([$userId]);
                    $pdo->prepare('INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, ?, NOW())')
                        ->execute([$userId, $newName, (int)$maxStmt->fetchColumn()]);
                }
                $stmt = $pdo->prepare("UPDATE mail_messages m SET m.custom_folder = ?, m.updated_at = NOW() WHERE m.user_id = ? AND m.custom_folder = ?");
                $stmt->execute([$newName, $userId, $oldName]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $failRename('Klasör adı değiştirilemedi. Bu adla başka bir klasör olabilir.', 409);
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Klasör yeniden adlandırıldı: ' . $newName, 'old_name' => $oldName, 'folder' => $newName, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Klasör yeniden adlandırıldı: ' . $newName, 'success');
        redirect(BASE_URL . 'modules/email/index.php?cf=' . rawurlencode($newName));
    }

    if ($action === 'folder_delete') {
        $name = trim((string)($_POST['name'] ?? ''));
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $failDelete = static function (string $error, int $code) use ($isAjax, $jsonOut): void {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => $error], $code);
            setFlashMessage($error, 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        };
        if ($name === '') {
            $failDelete('Klasör bulunamadı.', 404);
        }
        if (!in_array($name, emailUserFolders($pdo, $userId, emailIsAdmin()), true)) {
            $failDelete('Klasör bulunamadı.', 404);
        }
        try {
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM mail_folders WHERE user_id = ? AND name = ?')->execute([$userId, $name]);
            auditLog('crm.email', 'mail_folders', $userId, 'delete', ['name' => $name]);
            $stmt = $pdo->prepare("UPDATE mail_messages m SET m.custom_folder = NULL, m.updated_at = NOW() WHERE m.user_id = ? AND m.custom_folder = ?");
            $stmt->execute([$userId, $name]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $failDelete('Klasör silinemedi.', 500);
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Klasör silindi: ' . $name, 'folder' => $name, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Klasör silindi: ' . $name, 'success');
        redirect(BASE_URL . 'modules/email/index.php');
    }

    if ($action === 'folder_reorder') {
        $raw = $_POST['order'] ?? [];
        if (is_string($raw)) {
            $dec = json_decode($raw, true);
            $raw = is_array($dec) ? $dec : [];
        }
        if (!is_array($raw)) $raw = [];
        $allowed = emailUserFolders($pdo, $userId, emailIsAdmin());
        $ordered = [];
        foreach ($raw as $n) {
            if (!is_string($n)) continue;
            $n = trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
            if ($n !== '' && in_array($n, $allowed, true) && !in_array($n, $ordered, true)) $ordered[] = $n;
        }
        foreach ($allowed as $n) {
            if (!in_array($n, $ordered, true)) $ordered[] = $n;
        }
        if (!$ordered) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Sıralanacak klasör yok.'], 422);
            setFlashMessage('Sıralanacak klasör yok.', 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        }
        try {
            $pdo->beginTransaction();
            $ins = $pdo->prepare('INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order)');
            foreach ($ordered as $i => $n) $ins->execute([$userId, $n, (int)$i]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Klasör sırası kaydedilemedi.'], 500);
            setFlashMessage('Klasör sırası kaydedilemedi.', 'danger');
            redirect(BASE_URL . 'modules/email/index.php');
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Klasör sırası kaydedildi.', 'order' => $ordered, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Klasör sırası kaydedildi.', 'success');
        redirect(BASE_URL . 'modules/email/index.php');
    }

    if ($action === 'saved_search_save') {
        $name = trim((string)($_POST['name'] ?? ''));
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $failSaved = static function (string $error, int $code) use ($isAjax, $jsonOut): void {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => $error], $code);
            setFlashMessage($error, 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        };
        if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
            $failSaved('Arama adı 1-80 karakter olmalı.', 422);
        }
        $rawFilters = $_POST['filters'] ?? '{}';
        $in = is_array($rawFilters) ? $rawFilters : json_decode((string)$rawFilters, true);
        if (!is_array($in)) $in = [];
        $validDate = static function (string $d): bool {
            $dt = DateTime::createFromFormat('Y-m-d', $d);
            return $dt && $dt->format('Y-m-d') === $d;
        };
        $dateFrom = trim((string)($in['date_from'] ?? ''));
        $dateTo = trim((string)($in['date_to'] ?? ''));
        if ($dateFrom !== '' && !$validDate($dateFrom)) $dateFrom = '';
        if ($dateTo !== '' && !$validDate($dateTo)) $dateTo = '';
        $linked = trim((string)($in['linked'] ?? ''));
        if ($linked !== '' && !emailCanAccessEntity($linked)) $linked = '';
        $read = (string)($in['read'] ?? '');
        if (!in_array($read, ['read', 'unread'], true)) $read = '';
        $att = (string)($in['att'] ?? '');
        $attFilename = trim((string)($in['att_filename'] ?? ''));
        // Backward compat: if 'att' holds a filename (not 0/1/empty), move it to att_filename
        if ($att !== '' && !in_array($att, ['0', '1'], true)) {
            if ($attFilename === '') $attFilename = $att;
            $att = '';
        }
        $filters = [
            'q' => mb_substr(trim((string)($in['q'] ?? '')), 0, 300, 'UTF-8'),
            'from' => mb_substr(trim((string)($in['from'] ?? '')), 0, 190, 'UTF-8'),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'att' => $att,
            'att_filename' => mb_substr($attFilename, 0, 190, 'UTF-8'),
            'linked' => $linked,
            'read' => $read,
        ];
        $json = json_encode($filters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $st = $pdo->prepare('SELECT id FROM mail_saved_searches WHERE user_id = ? AND name = ? LIMIT 1');
            $st->execute([$userId, $name]);
            $existingId = (int)$st->fetchColumn();
            if ($existingId > 0) {
                $pdo->prepare('UPDATE mail_saved_searches SET filters = ? WHERE id = ? AND user_id = ?')->execute([$json, $existingId, $userId]);
                $savedId = $existingId;
                $savedMsg = 'Kayıtlı arama güncellendi: ' . $name;
            } else {
                $pdo->prepare('INSERT INTO mail_saved_searches (user_id, name, filters, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute([$userId, $name, $json]);
                $savedId = (int)$pdo->lastInsertId();
                $savedMsg = 'Arama kaydedildi: ' . $name;
            }
        } catch (Throwable $e) {
            $failSaved('Arama kaydedilemedi.', 500);
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => $savedMsg, 'id' => $savedId, 'name' => $name, 'filters' => $filters, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage($savedMsg, 'success');
        redirect(BASE_URL . 'modules/email/index.php');
    }

    if ($action === 'saved_search_delete') {
        $savedId = (int)($_POST['id'] ?? 0);
        $deleted = 0;
        try {
            $st = $pdo->prepare('DELETE FROM mail_saved_searches WHERE id = ? AND user_id = ?');
            $st->execute([$savedId, $userId]);
            $deleted = $st->rowCount();
            if ($deleted > 0) { auditLog('crm.email', 'mail_saved_searches', $savedId, 'delete'); }
        } catch (Throwable $e) {
            $deleted = 0;
        }
        if ($deleted === 0) {
            if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Kayıtlı arama bulunamadı.'], 404);
            setFlashMessage('Kayıtlı arama bulunamadı.', 'warning');
            redirect(BASE_URL . 'modules/email/index.php');
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => 'Kayıtlı arama silindi.', 'id' => $savedId, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage('Kayıtlı arama silindi.', 'success');
        redirect(BASE_URL . 'modules/email/index.php');
    }

    if ($action === 'move_message') {
        $target = trim((string)($_POST['target_folder'] ?? ''));
        if ($target === '') {
            $pdo->prepare('UPDATE mail_messages SET custom_folder = NULL, updated_at = NOW() WHERE id = ?')->execute([$messageId]);
        } else {
            if (!in_array($target, emailUserFolders($pdo, $userId, emailIsAdmin()), true)) {
                if ($isAjax) $jsonOut(['ok' => false, 'error' => 'Klasör bulunamadı.'], 404);
                setFlashMessage('Klasör bulunamadı.', 'warning');
                redirect($viewUrl);
            }
            $pdo->prepare('UPDATE mail_messages SET custom_folder = ?, updated_at = NOW() WHERE id = ?')->execute([$target, $messageId]);
        }
        if ($isAjax) $jsonOut(['ok' => true, 'message' => $target !== '' ? 'Mail taşındı: ' . $target : 'Mail Gelen Kutusu\'na taşındı.', 'custom_folder' => $target ?: null, 'csrf_token' => generateCSRFToken()]);
        setFlashMessage($target !== '' ? 'Mail taşındı: ' . $target : 'Mail taşındı.', 'success');
        redirect(BASE_URL . 'modules/email/index.php');
    }
    redirect($viewUrl);
}

/* ---------- GET: aksiyon formu (görev / hatırlatma / toplantı) ---------- */
$kind = (string)($_GET['kind'] ?? 'task');
if (!isset($kindTypes[$kind])) {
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
