<?php
/**
 * Proars IT SM - Saha İşi Detayı (check-in/out, durum, servis formu)
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.field', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$canManage = canAccessModule('itsm.field', 'manage');

$stmt = $pdo->prepare("SELECT j.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.phone AS customer_phone,
                              u.full_name AS assignee, d.brand AS device_brand, d.model AS device_model, d.serial_no AS device_serial,
                              d.warranty_end AS device_warranty_end, t.ticket_no, t.subject AS ticket_subject, t.id AS ticket_ref
                       FROM field_jobs j
                       JOIN customers c ON c.id = j.customer_id
                       LEFT JOIN users u ON u.id = j.assigned_user_id
                       LEFT JOIN customer_devices d ON d.id = j.device_id
                       LEFT JOIN tickets t ON t.id = j.ticket_id
                       WHERE j.id = ?");
$stmt->execute([$id]);
$job = $stmt->fetch();

if (!$job) {
    setFlashMessage('Saha işi bulunamadı.', 'danger');
    redirect(ITSM_URL . 'jobs.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'job.php?id=' . $id);
    }
    if (!$canManage) {
        requireModuleAccess('itsm.field', 'manage');
    }

    $action = $_POST['action'] ?? '';
    $jobStatuses = itsmJobStatuses();

    if ($action === 'status') {
        $newStatus = $_POST['status'] ?? '';
        if (array_key_exists($newStatus, $jobStatuses)) {
            $pdo->prepare("UPDATE field_jobs SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
            auditLog('itsm.field', 'field_jobs', $id, 'status', ['status' => $newStatus]);
            if ($job['ticket_id']) {
                itsmLogEvent((int)$job['ticket_id'], 'field', 'Saha işi durumu: ' . $jobStatuses[$newStatus], $jobStatuses[$job['status']] ?? null, $jobStatuses[$newStatus]);
            }
            setFlashMessage('Saha işi durumu: ' . $jobStatuses[$newStatus], 'success');
        }
    } elseif ($action === 'checkin') {
        $pdo->prepare("UPDATE field_jobs SET actual_start = COALESCE(actual_start, NOW()), status = 'on_site' WHERE id = ?")->execute([$id]);
        auditLog('itsm.field', 'field_jobs', $id, 'checkin');
        if ($job['ticket_id']) {
            itsmLogEvent((int)$job['ticket_id'], 'field', 'Takım sahada: giriş kaydedildi.');
        }
        setFlashMessage('Sahaya giriş kaydedildi.', 'success');
    } elseif ($action === 'checkout') {
        $start = $job['actual_start'] ?: date('Y-m-d H:i:s');
        $minutes = max(0, (int)round((time() - strtotime($start)) / 60));
        $pdo->prepare("UPDATE field_jobs SET actual_end = NOW(), work_minutes = ?, status = IF(status IN ('planned','en_route','on_site'), 'done', status) WHERE id = ?")
            ->execute([$minutes, $id]);
        auditLog('itsm.field', 'field_jobs', $id, 'checkout', ['minutes' => $minutes]);
        if ($job['ticket_id']) {
            itsmLogEvent((int)$job['ticket_id'], 'time', 'Saha çalışması tamamlandı: ' . itsmDurationText($minutes * 60));
        }
        setFlashMessage('Çıkış kaydedildi. İmzalı servis formu ile çağrıyı kapatabilirsiniz.', 'success');
    } elseif ($action === 'note') {
        $message = trim($_POST['message'] ?? '');
        if ($message !== '') {
            $pdo->prepare("UPDATE field_jobs SET notes = CONCAT(COALESCE(notes, ''), '\n', ?) WHERE id = ?")
                ->execute(['[' . date('d.m.Y H:i') . '] ' . $message, $id]);
            auditLog('itsm.field', 'field_jobs', $id, 'note');
            if ($job['ticket_id']) {
                itsmLogEvent((int)$job['ticket_id'], 'field', 'Saha notu: ' . $message);
            }
            setFlashMessage('Not eklendi.', 'success');
        }
    }

    redirect(ITSM_URL . 'job.php?id=' . $id);
}

$forms = $pdo->prepare("SELECT sf.*, u.full_name AS technician FROM service_forms sf LEFT JOIN users u ON u.id = sf.technician_id
                        WHERE sf.field_job_id = ? ORDER BY sf.created_at DESC");
$forms->execute([$id]);
$forms = $forms->fetchAll();

$jobStatuses = itsmJobStatuses();
$jobBadges = itsmJobStatusBadges();
$formStatuses = itsmFormStatuses();
$warranty = itsmWarrantyState(['warranty_end' => $job['device_warranty_end']]);

$pageTitle = $job['job_no'] . ' · Saha İşi';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>jobs.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Saha Servisi</a>
            · <?= e($job['job_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e(getCustomerDisplayName($job)) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-<?= $jobBadges[$job['status']] ?? 'secondary' ?>"><?= e($jobStatuses[$job['status']] ?? $job['status']) ?></span>
            <?php if ($job['ticket_id']): ?>
            <a class="badge bg-light text-dark border text-decoration-none" href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$job['ticket_id'] ?>">
                <?= e($job['ticket_no']) ?> · <?= e($job['ticket_subject']) ?>
            </a>
            <?php endif; ?>
            <?php if (!empty($job['device_id'])): ?>
            <a class="badge bg-light text-dark border text-decoration-none" href="<?= ITSM_URL ?>device.php?id=<?= (int)$job['device_id'] ?>">
                <?= e(trim(($job['device_brand'] ?? '') . ' ' . ($job['device_model'] ?? ''))) ?><?= $job['device_serial'] ? ' · ' . e($job['device_serial']) : '' ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($canManage): ?>
    <a href="<?= ITSM_URL ?>service_form.php?job_id=<?= $id ?>" class="btn btn-app">
        <i class="bi bi-clipboard-check me-1"></i> Servis Formu / İmza
    </a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>İş Bilgileri</div>
            <div class="card-body small">
                <div class="row g-3">
                    <div class="col-sm-6"><span class="text-muted d-block">Teknisyen</span><strong><?= e($job['assignee'] ?? '—') ?></strong></div>
                    <div class="col-sm-6"><span class="text-muted d-block">Planlanan</span><?= formatDate($job['planned_start'], 'd.m.Y H:i') ?><?= $job['planned_end'] ? ' → ' . formatDate($job['planned_end'], 'H:i') : '' ?></div>
                    <div class="col-sm-6"><span class="text-muted d-block">Sahaya giriş</span><?= $job['actual_start'] ? formatDate($job['actual_start'], 'd.m.Y H:i') : '—' ?></div>
                    <div class="col-sm-6"><span class="text-muted d-block">Sahadan çıkış</span><?= $job['actual_end'] ? formatDate($job['actual_end'], 'd.m.Y H:i') : '—' ?></div>
                    <?php if (!empty($job['work_minutes'])): ?>
                    <div class="col-sm-6"><span class="text-muted d-block">Sahada geçen süre</span><?= itsmDurationText((int)$job['work_minutes'] * 60) ?></div>
                    <?php endif; ?>
                    <div class="col-sm-6"><span class="text-muted d-block">Garanti</span><span class="badge bg-<?= $warranty[1] ?>"><?= e($warranty[0]) ?></span></div>
                    <div class="col-12"><span class="text-muted d-block">Adres</span><?= e($job['address'] ?? '—') ?></div>
                    <div class="col-12"><span class="text-muted d-block">İlgili kişi</span><?= e($job['contact_name'] ?? '—') ?><?= $job['contact_phone'] ? ' · ' . e($job['contact_phone']) : '' ?></div>
                    <?php if (!empty($job['notes'])): ?>
                    <div class="col-12"><span class="text-muted d-block">Notlar</span><div style="white-space:pre-line;"><?= e($job['notes']) ?></div></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-clipboard-check me-2"></i>Servis Formları</div>
            <div class="card-body p-0">
                <?php if (empty($forms)): ?>
                    <div class="p-4 text-muted small">
                        Henüz servis formu yok. <?= $canManage ? 'İş tamamlandığında <strong>Servis Formu / İmza</strong> ile müşteri imzasını alın; çağrı bu form ile kapanır.' : '' ?>
                    </div>
                <?php else: ?>
                <div class="table-responsive"><table class="table mb-0 align-middle">
                    <thead><tr><th>Form</th><th>Durum</th><th>İmza</th><th class="text-end">Tutar</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($forms as $f): ?>
                        <tr>
                            <td><a href="<?= ITSM_URL ?>service_form.php?id=<?= (int)$f['id'] ?>" class="text-decoration-none"><?= e($f['form_no']) ?></a>
                                <div class="small text-muted"><?= e($f['technician'] ?? '') ?></div></td>
                            <td><span class="badge bg-<?= in_array($f['status'], ['approved', 'invoiced'], true) ? 'success' : 'secondary' ?>"><?= e($formStatuses[$f['status']] ?? $f['status']) ?></span></td>
                            <td class="small"><?= $f['signed_at'] ? formatDate($f['signed_at'], 'd.m.Y H:i') : '—' ?></td>
                            <td class="text-end small"><?= formatMoney((float)$f['total_amount'], $f['currency']) ?></td>
                            <td class="text-end"><a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= ITSM_URL ?>service_form_pdf.php?id=<?= (int)$f['id'] ?>"><i class="bi bi-file-earmark-pdf"></i></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <?php if ($canManage): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-geo me-2"></i>Saha İşlemleri</div>
            <div class="card-body">
                <div class="d-flex gap-2 mb-3">
                    <form method="POST" class="flex-fill">
                        <?= csrfField() ?><input type="hidden" name="action" value="checkin">
                        <button class="btn btn-outline-primary w-100" type="submit" <?= $job['actual_start'] ? 'disabled' : '' ?>>
                            <i class="bi bi-box-arrow-in-right me-1"></i> Sahaya Giriş
                        </button>
                    </form>
                    <form method="POST" class="flex-fill">
                        <?= csrfField() ?><input type="hidden" name="action" value="checkout">
                        <button class="btn btn-outline-success w-100" type="submit" <?= ($job['actual_start'] && !$job['actual_end']) ? '' : 'disabled' ?>>
                            <i class="bi bi-box-arrow-right me-1"></i> Sahadan Çıkış
                        </button>
                    </form>
                </div>
                <form method="POST">
                    <?= csrfField() ?><input type="hidden" name="action" value="status">
                    <label class="form-label small">Durum</label>
                    <div class="input-group">
                        <select name="status" class="form-select">
                            <?php foreach ($jobStatuses as $key => $label): ?>
                            <option value="<?= $key ?>" <?= $job['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-primary" type="submit">Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-sticky me-2"></i>Saha Notu</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?><input type="hidden" name="action" value="note">
                    <textarea name="message" class="form-control mb-2" rows="3" placeholder="Yapılan işlem, kullanılan parça..." required></textarea>
                    <button class="btn btn-outline-primary w-100" type="submit"><i class="bi bi-plus-lg me-1"></i>Not Ekle</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
