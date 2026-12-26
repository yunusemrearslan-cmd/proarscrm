<?php
/**
 * Proars IT SM - Çağrı Detayı ve İşlemleri
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.tickets', 'view');
require_once INCLUDES_PATH . 'sla_escalation.php';
require_once INCLUDES_PATH . 'audit.php';
require_once __DIR__ . '/includes/ticket_notifications.php';

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$canManage = canAccessModule('itsm.tickets', 'manage');

$stmt = $pdo->prepare("SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.phone, c.email, c.city,
                              cat.name AS category_name, u.full_name AS assignee,
                              d.brand AS device_brand, d.model AS device_model, d.serial_no AS device_serial
                       FROM tickets t
                       JOIN customers c ON c.id = t.customer_id
                       LEFT JOIN ticket_categories cat ON cat.id = t.category_id
                       LEFT JOIN users u ON u.id = t.assigned_user_id
                       LEFT JOIN customer_devices d ON d.id = t.device_id
                       WHERE t.id = ? AND t.deleted_at IS NULL");
$stmt->execute([$id]);
$ticket = $stmt->fetch();

if (!$ticket) {
    setFlashMessage('Çağrı bulunamadı.', 'danger');
    redirect(ITSM_URL . 'tickets.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'ticket.php?id=' . $id);
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'note') {
        $message = trim($_POST['message'] ?? '');
        $internal = isset($_POST['is_internal']) ? 1 : 0;
        if ($message !== '') {
            try {
                $pdo->beginTransaction();
                itsmLogEvent($id, 'note', $message, null, null, (bool)$internal);
                if (empty($ticket['first_response_at'])) {
                    $pdo->prepare("UPDATE tickets SET first_response_at = NOW() WHERE id = ?")->execute([$id]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[itsm-ticket-note] ' . $e->getMessage());
                setFlashMessage('Not eklenirken bir hata oluştu.', 'danger');
                redirect(ITSM_URL . 'ticket.php?id=' . $id);
            }
            itsmTicketNotify($pdo, $id, 'comment', [
                'message' => $message,
                'internal' => (bool)$internal,
                'actor_user_id' => (int)($_SESSION['user_id'] ?? 0),
            ]);
            setFlashMessage('Not eklendi.', 'success');
        } else {
            setFlashMessage('Not metni boş olamaz.', 'warning');
        }
        redirect(ITSM_URL . 'ticket.php?id=' . $id);
    }

    if (!$canManage) {
        requireModuleAccess('itsm.tickets', 'manage');
    }

    if ($action === 'status') {
        $newStatus = $_POST['status'] ?? '';
        $resolution = trim($_POST['resolution'] ?? '');
        $statusLabels = itsmStatusLabels();

        if (!array_key_exists($newStatus, $statusLabels)) {
            setFlashMessage('Geçersiz durum.', 'danger');
            redirect(ITSM_URL . 'ticket.php?id=' . $id);
        }

        $oldStatus = $ticket['status'];
        $resolvedAt = $ticket['resolved_at'];
        $closedAt = $ticket['closed_at'];

        if (in_array($newStatus, ['resolved', 'closed'], true)) {
            $resolvedAt = $resolvedAt ?: date('Y-m-d H:i:s');
            if ($newStatus === 'closed') {
                $closedAt = $closedAt ?: date('Y-m-d H:i:s');
            }
        }
        if ($newStatus === 'cancelled') {
            $closedAt = $closedAt ?: date('Y-m-d H:i:s');
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE tickets SET status = ?, resolution = COALESCE(NULLIF(?, ''), resolution),
                                   resolved_at = ?, closed_at = ?, first_response_at = COALESCE(first_response_at, NOW()) WHERE id = ?");
            $stmt->execute([$newStatus, $resolution, $resolvedAt, $closedAt, $id]);
            if ($oldStatus !== $newStatus) {
                itsmSlaHandleStatusChange($pdo, $id, (string)$oldStatus, (string)$newStatus);
            }

            itsmLogEvent($id, 'status', ($resolution !== '' ? 'Çözüm: ' . $resolution : null),
                $statusLabels[$oldStatus] ?? $oldStatus, $statusLabels[$newStatus]);
            $pdo->commit();

            // Portal kullanıcılarına e-posta bildirimi (bilet durumu değiştiğinde)
            require_once CRM_PATH . 'includes/mailer.php';
            $puStmt = $pdo->prepare('SELECT pu.email, pu.full_name FROM portal_users pu JOIN customers c ON c.id = pu.customer_id WHERE c.id = (SELECT customer_id FROM tickets WHERE id = ?) AND pu.is_active = 1');
            $puStmt->execute([$id]);
            foreach ($puStmt->fetchAll(PDO::FETCH_ASSOC) as $pu) {
                $email = trim((string)($pu['email'] ?? ''));
                if ($email === '') continue;
                $name = trim((string)($pu['full_name'] ?? ''));
                $subject = 'Biletiniz güncellendi: #' . $id;
                $body = '<p>Sayın ' . htmlspecialchars($name) . ',</p>'
                    . '<p><strong>#' . (int)$id . '</strong> numaralı biletinizin durumu güncellendi: '
                    . htmlspecialchars($statusLabels[$newStatus] ?? $newStatus) . '</p>'
                    . '<p>Detaylar için portalınıza giriş yapabilirsiniz.</p>';
                sendMailWithSettings($pdo, [
                    'to' => $email,
                    'subject' => $subject,
                    'body' => $body,
                    'context' => 'ticket',
                    'related_type' => 'ticket',
                    'related_id' => $id,
                ]);
            }

            // Audit log
            auditLog('itsm.tickets', 'tickets', (int)$id, 'status_change',
                ['new_status' => $newStatus, 'old_status' => $oldStatus, 'resolution' => $resolution],
                null,
                (int)($_SESSION['user_id'] ?? 0));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[itsm-ticket-status] ' . $e->getMessage());
            setFlashMessage('Çağrı durumu güncellenirken bir hata oluştu.', 'danger');
            redirect(ITSM_URL . 'ticket.php?id=' . $id);
        }

        if ($oldStatus !== $newStatus) {
            require_once INCLUDES_PATH . 'integrations.php';
            integrationDispatch('ticket.status_changed', [
                'ticket_no' => $ticket['ticket_no'],
                'subject' => $ticket['subject'],
                'eski' => $statusLabels[$oldStatus] ?? $oldStatus,
                'yeni' => $statusLabels[$newStatus] ?? $newStatus,
            ]);
        }

        $wasResolved = in_array($oldStatus, ['resolved', 'closed'], true);
        $isResolved = in_array($newStatus, ['resolved', 'closed'], true);
        if (!$wasResolved && $isResolved) {
            itsmTicketNotify($pdo, $id, 'resolved', [
                'resolution' => $resolution,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'actor_user_id' => (int)($_SESSION['user_id'] ?? 0),
            ]);
        }

        setFlashMessage('Çağrı durumu güncellendi: ' . $statusLabels[$newStatus], 'success');
        redirect(ITSM_URL . 'ticket.php?id=' . $id);
    }

    if ($action === 'assign') {
        $assigneeId = (int)($_POST['assigned_user_id'] ?? 0);
        $assignee = null;
        if ($assigneeId > 0) {
            $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ? AND is_active = 1");
            $stmt->execute([$assigneeId]);
            $assignee = $stmt->fetchColumn() ?: null;
            if (!$assignee) {
                $assigneeId = 0;
            }
        }

        $validStatus = in_array($ticket['status'], ['new', 'assigned'], true);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE tickets SET assigned_user_id = ?, status = ? WHERE id = ?");
            $stmt->execute([
                $assigneeId ?: null,
                ($assigneeId > 0 && $validStatus) ? 'assigned' : $ticket['status'],
                $id,
            ]);

            itsmLogEvent($id, 'assign', null, $ticket['assignee'] ?? 'Atanmadı', $assignee ?? 'Atanmadı');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[itsm-ticket-assign] ' . $e->getMessage());
            setFlashMessage('Çağrı atanırken bir hata oluştu.', 'danger');
            redirect(ITSM_URL . 'ticket.php?id=' . $id);
        }
        if ($assigneeId > 0 && $assigneeId !== (int)($ticket['assigned_user_id'] ?? 0)) {
            itsmTicketNotify($pdo, $id, 'assigned', [
                'actor_user_id' => (int)($_SESSION['user_id'] ?? 0),
            ]);
        }
        setFlashMessage($assigneeId ? 'Çağrı ' . $assignee . ' kullanıcısına atandı.' : 'Atama kaldırıldı.', 'success');
        redirect(ITSM_URL . 'ticket.php?id=' . $id);
    }

    redirect(ITSM_URL . 'ticket.php?id=' . $id);
}

// Açık çağrıların ihlal durumu itsmSlaStateV2 içinde ayrıca hesaplanır;
// kalıcı işaret listelerde ve SLA worker tarafından güncellenir.
$events = $pdo->prepare("SELECT e.*, u.full_name AS user_name FROM ticket_events e LEFT JOIN users u ON u.id = e.user_id
                         WHERE e.ticket_id = ? ORDER BY e.created_at ASC, e.id ASC");
$events->execute([$id]);
$events = $events->fetchAll();

$jobStmt = $pdo->prepare("SELECT j.*, u.full_name AS assignee FROM field_jobs j LEFT JOIN users u ON u.id = j.assigned_user_id
                          WHERE j.ticket_id = ? ORDER BY j.planned_start DESC");
$jobStmt->execute([$id]);
$ticketJobs = $jobStmt->fetchAll();

$formStmt = $pdo->prepare("SELECT sf.*, u.full_name AS technician FROM service_forms sf LEFT JOIN users u ON u.id = sf.technician_id
                           WHERE sf.ticket_id = ? ORDER BY sf.created_at DESC");
$formStmt->execute([$id]);
$ticketForms = $formStmt->fetchAll();
$jobStatuses = itsmJobStatuses();
$jobBadges = itsmJobStatusBadges();
$formStatuses = itsmFormStatuses();

$assignableUsers = itsmAssignableUsers();
$statusLabels = itsmStatusLabels();
$statusBadges = itsmStatusBadges();
$priorityLabels = itsmPriorityLabels();
$priorityBadges = itsmPriorityBadges();
$channelLabels = itsmChannelLabels();
$eventLabels = ['create' => 'Oluşturuldu', 'note' => 'Not', 'status' => 'Durum', 'assign' => 'Atama', 'mail' => 'Mail', 'time' => 'Süre', 'resolve' => 'Çözüm', 'escalation' => 'Eskalasyon'];
$slaState = itsmSlaStateV2($ticket);
$escalationOverview = itsmEscalationOverview($pdo, $ticket);

$linkedCalls = [];
$canSeeLinkedCalls = canAccessModule('itsm.calls', 'view');
try {
    if ($canSeeLinkedCalls) {
        require_once INCLUDES_PATH . 'calls.php';
        $lcUserId = (int)($_SESSION['user_id'] ?? 0);
        $lcRole = (string)($_SESSION['user_role'] ?? 'user');
        $lcSql = "SELECT c.*, co.label AS outcome_label, co.badge AS outcome_badge
            FROM calls c LEFT JOIN call_outcomes co ON co.id = c.outcome_id
            WHERE (c.ticket_id = ? OR (c.linked_type = 'ticket' AND c.linked_id = ?))";
        $lcParams = [$id, $id];
        if ($lcRole !== 'admin') {
            $lcSql .= ' AND (c.agent_user_id = ? OR c.agent_user_id IS NULL OR c.created_by = ?)';
            $lcParams[] = $lcUserId;
            $lcParams[] = $lcUserId;
        }
        $lcSql .= ' ORDER BY c.id DESC';
        $lcStmt = $pdo->prepare($lcSql);
        $lcStmt->execute($lcParams);
        $linkedCalls = $lcStmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $linkedCalls = [];
}

$pageTitle = $ticket['ticket_no'] . ' · ' . $ticket['subject'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>tickets.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrılar</a>
            · <?= e($ticket['ticket_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e($ticket['subject']) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-<?= $statusBadges[$ticket['status']] ?? 'secondary' ?>"><?= e($statusLabels[$ticket['status']] ?? $ticket['status']) ?></span>
            <span class="badge bg-<?= $priorityBadges[$ticket['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$ticket['priority']] ?? $ticket['priority']) ?></span>
            <span class="badge bg-<?= $slaState[1] ?>"><?= e($slaState[0]) ?></span>
            <span class="badge bg-light text-dark border"><?= e(getCustomerDisplayName($ticket)) ?></span>
            <?php if (!empty($ticket['device_id'])): ?>
            <a class="badge bg-light text-dark border text-decoration-none" href="<?= ITSM_URL ?>device.php?id=<?= (int)$ticket['device_id'] ?>">
                <i class="bi bi-pc-display me-1"></i><?= e(trim(($ticket['device_brand'] ?? '') . ' ' . ($ticket['device_model'] ?? ''))) ?><?= $ticket['device_serial'] ? ' · ' . e($ticket['device_serial']) : '' ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (canAccessModule('itsm.calls', 'manage') && !empty($ticket['phone'])): ?>
        <button type="button" class="btn btn-outline-primary" data-call-start="1"
                data-call-customer="<?= (int)$ticket['customer_id'] ?>"
                data-call-phone="<?= e($ticket['phone']) ?>"
                data-call-linked-type="ticket" data-call-linked-id="<?= $id ?>">
            <i class="bi bi-telephone me-1"></i> Ara
        </button>
        <?php endif; ?>
        <?php if (canAccessModule('itsm.field', 'manage')): ?>
        <a href="<?= ITSM_URL ?>job_new.php?ticket_id=<?= $id ?>" class="btn btn-app">
            <i class="bi bi-geo-alt me-1"></i> Yerinde İş Oluştur
        </a>
        <a href="<?= ITSM_URL ?>service_form.php?ticket_id=<?= $id ?>" class="btn btn-outline-primary">
            <i class="bi bi-clipboard-check me-1"></i> Servis Formu
        </a>
        <?php endif; ?>
        <?php if ($canManage): ?>
        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu çağrı silinecek. Silinenler listesinden geri yükleyebilirsiniz. Emin misiniz?')">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash me-1"></i>Sil</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-card-text me-2"></i>Talep</div>
            <div class="card-body">
                <?php if (!empty($ticket['description'])): ?>
                    <p class="mb-0" style="white-space:pre-line;"><?= e($ticket['description']) ?></p>
                <?php else: ?>
                    <p class="text-muted mb-0">Açıklama girilmemiş.</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canSeeLinkedCalls): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-telephone me-2"></i>Bağlı Aramalar</div>
            <div class="card-body p-0">
                <?php if (!$linkedCalls): ?>
                <div class="p-3 text-muted small">Bu çağrıya bağlı telefon araması yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead><tr><th>Tarih</th><th>Yön</th><th>Numara</th><th>Durum</th><th>Kapanış</th><th>Not</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($linkedCalls as $lc): ?>
                            <tr>
                                <td class="small text-muted text-nowrap"><?= formatDate($lc['started_at'], 'd.m.Y H:i') ?><div><?= e($lc['call_no']) ?></div></td>
                                <td><span class="badge bg-<?= $lc['direction'] === 'inbound' ? 'success' : 'primary' ?>"><?= $lc['direction'] === 'inbound' ? 'Gelen' : 'Giden' ?></span></td>
                                <td class="text-nowrap"><?= e($lc['direction'] === 'inbound' ? $lc['from_number'] : $lc['to_number']) ?></td>
                                <td class="small"><?= e(callsFormatDuration((int)$lc['duration_seconds'])) ?></td>
                                <td><?php if (!empty($lc['outcome_label'])): ?><span class="badge bg-<?= e($lc['outcome_badge'] ?: 'secondary') ?>"><?= e($lc['outcome_label']) ?></span><?php else: ?>—<?php endif; ?></td>
                                <td class="small"><?= e($lc['interaction_note'] ?: '—') ?></td>
                                <td class="text-end"><?php if (canAccessModule('itsm.calls', 'view')): ?><a href="<?= ITSM_URL ?>call.php?id=<?= (int)$lc['id'] ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-eye"></i></a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>Zaman Çizelgesi</div>
            <div class="card-body">
                <div class="timeline">
                    <?php foreach ($events as $ev): ?>
                    <div class="d-flex gap-3 mb-3">
                        <div class="text-muted small" style="min-width:110px;"><?= formatDate($ev['created_at'], 'd.m.Y H:i') ?></div>
                        <div>
                            <div class="fw-semibold small">
                                <?= e($eventLabels[$ev['type']] ?? $ev['type']) ?>
                                <?php if (!empty($ev['user_name'])): ?><span class="text-muted">· <?= e($ev['user_name']) ?></span><?php endif; ?>
                                <?php if ((int)$ev['is_internal'] === 1 && $ev['type'] === 'note'): ?><span class="badge bg-secondary ms-1">iç not</span><?php endif; ?>
                            </div>
                            <?php if (!empty($ev['message'])): ?>
                                <div class="small" style="white-space:pre-line;"><?= e($ev['message']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($ev['old_value']) || !empty($ev['new_value'])): ?>
                                <div class="small text-muted"><?= e($ev['old_value'] ?? '—') ?> → <?= e($ev['new_value'] ?? '—') ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <hr>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="note">
                    <label class="form-label small" for="message">Not / yapılan işlem</label>
                    <textarea name="message" class="form-control mb-2" rows="3" placeholder="Uzaktan bağlantı yapıldı, yazıcı sürücüsü güncellendi..." required></textarea>
                    <div class="d-flex justify-content-between align-items-center">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_internal" id="isInternal" checked>
                            <label class="form-check-label small" for="isInternal">İç not (müşteriye gösterilmez)</label>
                        </div>
                        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-send me-1"></i>Not Ekle</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-diagram-2 me-2"></i>SLA Eskalasyonu</span>
                <span class="small text-muted">SLA penceresi: <?= e((string)$escalationOverview['window_hours']) ?> saat</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive"><table class="table mb-0 align-middle">
                    <thead><tr><th scope="col">Seviye</th><th scope="col">Eşik</th><th scope="col">Alıcı</th><th scope="col">Durum</th><th scope="col">Bildirim</th></tr></thead>
                    <tbody>
                    <?php foreach ($escalationOverview['items'] as $esc): ?>
                        <tr>
                            <td><span class="fw-semibold"><?= (int)$esc['level']['level'] ?>.</span> <?= e($esc['level']['label']) ?></td>
                            <td class="small text-muted">SLA'nın %<?= e((string)(float)$esc['level']['threshold_pct']) ?></td>
                            <td class="small"><?= e($esc['recipient'] !== '' ? $esc['recipient'] : ($esc['level']['recipient'] === 'assignee' ? 'Atanan kişi' : 'Tanımsız')) ?></td>
                            <td><span class="badge bg-<?= e($esc['color']) ?>"><?= e($esc['label']) ?></span></td>
                            <td class="small text-muted"><?= $esc['at'] ? e(formatDate($esc['at'], 'd.m.Y H:i')) : '' ?><?= !empty($esc['note']) ? ' · ' . e($esc['note']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php if (!$escalationOverview['enabled']): ?>
                    <div class="p-3 small text-muted">Eskalasyon yapılandırması kapalı.</div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-geo-alt me-2"></i>Saha İşleri ve Servis Formları</div>
            <div class="card-body p-0">
                <?php if (empty($ticketJobs) && empty($ticketForms)): ?>
                    <div class="p-4 text-muted small">Bu çağrı için saha işi veya servis formu yok.</div>
                <?php else: ?>
                <div class="table-responsive"><table class="table mb-0 align-middle">
                    <thead><tr><th scope="col">Kayıt</th><th scope="col">Durum</th><th scope="col">İmza</th><th scope="col"></th></tr></thead>
                    <tbody>
                    <?php foreach ($ticketJobs as $j): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>job.php?id=<?= (int)$j['id'] ?>" class="text-decoration-none fw-semibold"><?= e($j['job_no']) ?></a>
                                <div class="small text-muted">Saha · <?= formatDate($j['planned_start'], 'd.m.Y H:i') ?> · <?= e($j['assignee'] ?? '—') ?></div>
                            </td>
                            <td><span class="badge bg-<?= $jobBadges[$j['status']] ?? 'secondary' ?>"><?= e($jobStatuses[$j['status']] ?? $j['status']) ?></span></td>
                            <td class="small text-muted">—</td>
                            <td class="text-end">
                                <?php if (canAccessModule('itsm.field', 'manage')): ?>
                                <a class="btn btn-sm btn-outline-primary" href="<?= ITSM_URL ?>service_form.php?job_id=<?= (int)$j['id'] ?>">Servis formu</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($ticketForms as $f): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>service_form.php?id=<?= (int)$f['id'] ?>" class="text-decoration-none fw-semibold"><?= e($f['form_no']) ?></a>
                                <div class="small text-muted">Form · <?= e($f['technician'] ?? '') ?> · <?= e(itsmFormTypes()[$f['type']] ?? $f['type']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= in_array($f['status'], ['approved', 'invoiced'], true) ? 'success' : 'secondary' ?>"><?= e($formStatuses[$f['status']] ?? $f['status']) ?></span></td>
                            <td class="small"><?= $f['signed_at'] ? formatDate($f['signed_at'], 'd.m.Y H:i') : '—' ?></td>
                            <td class="text-end"><a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= ITSM_URL ?>service_form_pdf.php?id=<?= (int)$f['id'] ?>" aria-label="PDF indir"><i class="bi bi-file-earmark-pdf"></i></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Çağrı Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Müşteri</span><strong><?= e(getCustomerDisplayName($ticket)) ?></strong></div>
                <?php if (!empty($ticket['phone'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Telefon</span><span><?= e($ticket['phone']) ?></span></div>
                <?php endif; ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Kategori</span><span><?= e($ticket['category_name'] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Cihaz</span><span><?= e(trim(($ticket['device_brand'] ?? '') . ' ' . ($ticket['device_model'] ?? '')) ?: '—') ?><?= $ticket['device_serial'] ? ' · ' . e($ticket['device_serial']) : '' ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Kanal</span><span><?= e($channelLabels[$ticket['channel']] ?? $ticket['channel']) ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Atanan</span><span><?= e($ticket['assignee'] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Açılış</span><span><?= formatDate($ticket['created_at'], 'd.m.Y H:i') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Yanıt SLA</span><span><?= formatDate($ticket['response_due_at'], 'd.m.Y H:i') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Çözüm SLA</span><span><?= formatDate($ticket['resolve_due_at'], 'd.m.Y H:i') ?></span></div>
                <?php if (!empty($ticket['sla_paused_at']) || !empty($ticket['sla_paused_seconds'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Beklemede geçen süre</span><span><?= e(itsmDurationText(itsmSlaPausedSeconds($ticket))) ?></span></div>
                <?php endif; ?>
                <?php if (!empty($ticket['resolved_at'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Çözüldü</span><span><?= formatDate($ticket['resolved_at'], 'd.m.Y H:i') ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canManage): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-arrow-repeat me-2"></i>Durum Güncelle</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="status">
                    <select name="status" class="form-select mb-2">
                        <?php foreach ($statusLabels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <textarea name="resolution" class="form-control mb-2" rows="2" placeholder="Çözüm notu (çözüldü/kapatıldı)"><?= e($ticket['resolution'] ?? '') ?></textarea>
                    <button class="btn btn-primary w-100" type="submit"><i class="bi bi-check2-circle me-1"></i>Kaydet</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-person-check me-2"></i>Ata</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="assign">
                    <select name="assigned_user_id" class="form-select mb-2">
                        <option value="0">Atanmadı</option>
                        <?php foreach ($assignableUsers as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= (int)$ticket['assigned_user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-person-check me-1"></i>Ata</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
