<?php
/**
 * Proars IT SM - Cihaz Detayı (garanti + servis geçmişi)
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.devices', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT d.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.phone, c.email
                       FROM customer_devices d JOIN customers c ON c.id = d.customer_id WHERE d.id = ?");
$stmt->execute([$id]);
$device = $stmt->fetch();

if (!$device) {
    setFlashMessage('Cihaz bulunamadı.', 'danger');
    redirect(ITSM_URL . 'devices.php');
}

$tickets = $pdo->prepare("SELECT id, ticket_no, subject, status, priority, created_at FROM tickets WHERE device_id = ? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 20");
$tickets->execute([$id]);
$tickets = $tickets->fetchAll();

$forms = $pdo->prepare("SELECT sf.*, u.full_name AS technician FROM service_forms sf LEFT JOIN users u ON u.id = sf.technician_id
                        WHERE sf.device_id = ? ORDER BY sf.created_at DESC LIMIT 20");
$forms->execute([$id]);
$forms = $forms->fetchAll();

$jobs = $pdo->prepare("SELECT j.*, u.full_name AS assignee FROM field_jobs j LEFT JOIN users u ON u.id = j.assigned_user_id
                       WHERE j.device_id = ? ORDER BY j.planned_start DESC LIMIT 20");
$jobs->execute([$id]);
$jobs = $jobs->fetchAll();

$deviceTypes = itsmDeviceTypes();
$deviceStatuses = itsmDeviceStatuses();
$warrantyTypes = itsmWarrantyTypes();
$statusLabels = itsmStatusLabels();
$statusBadges = itsmStatusBadges();
$priorityLabels = itsmPriorityLabels();
$priorityBadges = itsmPriorityBadges();
$jobStatuses = itsmJobStatuses();
$jobBadges = itsmJobStatusBadges();
$formTypes = itsmFormTypes();
$formStatuses = itsmFormStatuses();
$warranty = itsmWarrantyState($device);

$pageTitle = 'Cihaz · ' . (trim(($device['brand'] ?? '') . ' ' . ($device['model'] ?? '')) ?: ('#' . $id));
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>devices.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Cihaz Envanteri</a>
            · <?= e(getCustomerDisplayName($device)) ?>
        </div>
        <h1 class="h3 mb-1"><?= e(trim(($device['brand'] ?? '') . ' ' . ($device['model'] ?? '')) ?: 'Cihaz #' . $id) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-secondary"><?= e($deviceTypes[$device['device_type']] ?? $device['device_type']) ?></span>
            <span class="badge bg-<?= $warranty[1] ?>"><?= e($warranty[0]) ?></span>
            <span class="badge bg-<?= $device['status'] === 'active' ? 'success' : ($device['status'] === 'in_service' ? 'warning' : 'secondary') ?>"><?= e($deviceStatuses[$device['status']] ?? $device['status']) ?></span>
        </div>
    </div>
    <div class="d-flex gap-2">
        <?php if (canAccessModule('itsm.tickets', 'manage')): ?>
        <a href="<?= ITSM_URL ?>ticket_new.php?customer_id=<?= (int)$device['customer_id'] ?>&device_id=<?= $id ?>" class="btn btn-outline-primary">
            <i class="bi bi-headset me-1"></i> Çağrı Aç
        </a>
        <?php endif; ?>
        <?php if (canAccessModule('itsm.field', 'manage')): ?>
        <a href="<?= ITSM_URL ?>job_new.php?customer_id=<?= (int)$device['customer_id'] ?>&device_id=<?= $id ?>" class="btn btn-app">
            <i class="bi bi-geo-alt me-1"></i> Saha İşi
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Cihaz Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Müşteri</span><strong><?= e(getCustomerDisplayName($device)) ?></strong></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Seri No</span><code><?= e($device['serial_no'] ?? '—') ?></code></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Demirbaş No</span><span><?= e($device['asset_tag'] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Lokasyon</span><span><?= e($device['location'] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Alım Tarihi</span><span><?= formatDate($device['purchase_date']) ?></span></div>
                <hr>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Garanti</span><span><?= e($warrantyTypes[$device['warranty_type']] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Garanti Başlangıç</span><span><?= formatDate($device['warranty_start']) ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Garanti Bitiş</span><span><?= formatDate($device['warranty_end']) ?></span></div>
                <div class="alert alert-<?= $warranty[1] === 'secondary' ? 'secondary' : $warranty[1] ?> py-2 px-3 mt-2 mb-0 small">
                    <strong><?= e($warranty[0]) ?></strong><?= $warranty[2] !== '' ? ' · ' . e($warranty[2]) : '' ?>
                </div>
                <?php if (!empty($device['notes'])): ?>
                <hr><div class="text-muted">Not</div><div style="white-space:pre-line;"><?= e($device['notes']) ?></div>
                <?php endif; ?>
                <?php if (canAccessModule('itsm.devices', 'manage')): ?>
                <a href="<?= ITSM_URL ?>device_form.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary w-100 mt-3"><i class="bi bi-pencil me-1"></i>Düzenle</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-headset me-2"></i>Çağrılar</div>
            <div class="card-body p-0">
                <?php if (empty($tickets)): ?>
                    <div class="p-4 text-muted small">Bu cihaz için açılmış çağrı yok.</div>
                <?php else: ?>
                <div class="table-responsive"><table class="table table-hover mb-0 align-middle">
                    <thead><tr><th>Çağrı</th><th>Durum</th><th>Öncelik</th><th class="text-end">Tarih</th></tr></thead>
                    <tbody>
                    <?php foreach ($tickets as $t): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none fw-semibold"><?= e($t['subject']) ?></a>
                                <div class="small text-muted"><?= e($t['ticket_no']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= $statusBadges[$t['status']] ?? 'secondary' ?>"><?= e($statusLabels[$t['status']] ?? $t['status']) ?></span></td>
                            <td><span class="badge bg-<?= $priorityBadges[$t['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$t['priority']] ?? $t['priority']) ?></span></td>
                            <td class="text-end small text-muted"><?= formatDate($t['created_at'], 'd.m.Y H:i') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-geo-alt me-2"></i>Saha İşleri</div>
            <div class="card-body p-0">
                <?php if (empty($jobs)): ?>
                    <div class="p-4 text-muted small">Saha işi kaydı yok.</div>
                <?php else: ?>
                <div class="table-responsive"><table class="table mb-0 align-middle">
                    <thead><tr><th>İş</th><th>Teknisyen</th><th>Planlanan</th><th>Durum</th></tr></thead>
                    <tbody>
                    <?php foreach ($jobs as $j): ?>
                        <tr>
                            <td><a href="<?= ITSM_URL ?>job.php?id=<?= (int)$j['id'] ?>" class="text-decoration-none"><?= e($j['job_no']) ?></a></td>
                            <td class="small"><?= e($j['assignee'] ?? '—') ?></td>
                            <td class="small"><?= formatDate($j['planned_start'], 'd.m.Y H:i') ?></td>
                            <td><span class="badge bg-<?= $jobBadges[$j['status']] ?? 'secondary' ?>"><?= e($jobStatuses[$j['status']] ?? $j['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-clipboard-check me-2"></i>Servis Formları</div>
            <div class="card-body p-0">
                <?php if (empty($forms)): ?>
                    <div class="p-4 text-muted small">Servis formu yok.</div>
                <?php else: ?>
                <div class="table-responsive"><table class="table mb-0 align-middle">
                    <thead><tr><th>Form</th><th>Tip</th><th>Durum</th><th>İmza</th><th class="text-end">Tutar</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($forms as $f): ?>
                        <tr>
                            <td><a href="<?= ITSM_URL ?>service_form.php?id=<?= (int)$f['id'] ?>" class="text-decoration-none"><?= e($f['form_no']) ?></a>
                                <div class="small text-muted"><?= e($f['technician'] ?? '') ?></div></td>
                            <td class="small"><?= e($formTypes[$f['type']] ?? $f['type']) ?></td>
                            <td><span class="badge bg-<?= $f['status'] === 'approved' || $f['status'] === 'invoiced' ? 'success' : 'secondary' ?>"><?= e($formStatuses[$f['status']] ?? $f['status']) ?></span></td>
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
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
