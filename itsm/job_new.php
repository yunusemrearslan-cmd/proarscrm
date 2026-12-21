<?php
/**
 * Proars IT SM - Yeni Saha İşi (çağrıdan veya bağımsız)
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.field', 'manage');

$pdo = getDBConnection();
$pageTitle = 'Yeni Saha İşi';

$ticketId = (int)($_GET['ticket_id'] ?? $_POST['ticket_id'] ?? 0);
$ticket = null;
if ($ticketId > 0) {
    $stmt = $pdo->prepare("SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name, c.phone, c.address, c.city
                           FROM tickets t JOIN customers c ON c.id = t.customer_id WHERE t.id = ? AND t.deleted_at IS NULL");
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch();
    if (!$ticket) {
        $ticketId = 0;
    }
}

$defaultStart = date('Y-m-d\TH:i', strtotime('+1 hour'));
$form = [
    'ticket_id' => $ticketId,
    'customer_id' => (int)($_GET['customer_id'] ?? $_POST['customer_id'] ?? ($ticket['customer_id'] ?? 0)),
    'device_id' => (int)($_GET['device_id'] ?? $_POST['device_id'] ?? ($ticket['device_id'] ?? 0)),
    'assigned_user_id' => (int)($_POST['assigned_user_id'] ?? ($_SESSION['user_id'] ?? 0)),
    'planned_start' => $_POST['planned_start'] ?? $defaultStart,
    'planned_end' => $_POST['planned_end'] ?? '',
    'address' => trim($_POST['address'] ?? ($ticket['address'] ?? '')),
    'contact_name' => trim($_POST['contact_name'] ?? ''),
    'contact_phone' => trim($_POST['contact_phone'] ?? ($ticket['phone'] ?? '')),
    'notes' => trim($_POST['notes'] ?? ($ticket ? 'Çağrı: ' . $ticket['ticket_no'] . ' — ' . $ticket['subject'] : '')),
];

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name, address FROM customers ORDER BY company_name, first_name")->fetchAll();
$devices = $pdo->query("SELECT id, customer_id, brand, model, serial_no FROM customer_devices ORDER BY brand, model")->fetchAll();
$techs = itsmAssignableUsers();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız.';
    }
    if ($form['customer_id'] <= 0) {
        $errors[] = 'Müşteri seçimi zorunludur.';
    }
    if ($form['planned_start'] === '') {
        $errors[] = 'Planlanan tarih/saat zorunludur.';
    }
    if ($form['planned_end'] !== '' && $form['planned_end'] < $form['planned_start']) {
        $errors[] = 'Bitiş zamanı başlangıçtan önce olamaz.';
    }

    if (empty($errors)) {
        // Teknisyen çakışma kontrolü
        $uid = $form['assigned_user_id'];
        $s = $form['planned_start'];
        $e = $form['planned_end'];
        if ($uid > 0 && $s !== '' && $e !== '') {
            $cStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM field_jobs 
                 WHERE assigned_user_id = :uid 
                   AND planned_start <= :end 
                   AND planned_end >= :start"
            );
            $cStmt->execute(['uid' => $uid, 'start' => $s, 'end' => $e]);
            if ($cStmt->fetchColumn() > 0) {
                $errors[] = 'Bu teknisyen zaten bu saate sahip başka bir iş üzerinde.';
            }
        }
    
        $stmt = $pdo->prepare("INSERT INTO field_jobs (job_no, ticket_id, customer_id, device_id, assigned_user_id,
                               planned_start, planned_end, status, address, contact_name, contact_phone, notes)
                               VALUES (?, ?, ?, ?, ?, ?, ?, 'planned', ?, ?, ?, ?)");
        $stmt->execute([
            itsmNextJobNo(), $form['ticket_id'] ?: null, $form['customer_id'], $form['device_id'] ?: null,
            $form['assigned_user_id'] ?: null,
            str_replace('T', ' ', $form['planned_start']) . ':00',
            $form['planned_end'] !== '' ? str_replace('T', ' ', $form['planned_end']) . ':00' : null,
            $form['address'] ?: null, $form['contact_name'] ?: null, $form['contact_phone'] ?: null, $form['notes'] ?: null,
        ]);
        $jobId = (int)$pdo->lastInsertId();

        if ($form['ticket_id']) {
            itsmLogEvent($form['ticket_id'], 'field', 'Yerinde saha işi oluşturuldu.',
                null, (string)$form['planned_start']);
            $pdo->prepare("UPDATE tickets SET status = CASE WHEN status = 'new' THEN 'assigned' ELSE status END WHERE id = ?")
                ->execute([$form['ticket_id']]);
        }

        auditLog('itsm.field', 'field_jobs', $jobId, 'create');
        setFlashMessage('Saha işi oluşturuldu.', 'success');
        redirect(ITSM_URL . 'job.php?id=' . $jobId);
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-geo-alt me-2"></i>Yeni Saha İşi</h1>
        <p class="text-muted mb-0">
            <?= $ticket ? 'Çağrı: ' . e($ticket['ticket_no']) . ' — ' . e($ticket['subject']) : 'Bağımsız yerinde destek randevusu' ?>
        </p>
    </div>
    <a href="<?= $ticket ? ITSM_URL . 'ticket.php?id=' . (int)$ticket['id'] : ITSM_URL . 'jobs.php' ?>" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> Geri
    </a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <input type="hidden" name="ticket_id" value="<?= (int)$form['ticket_id'] ?>">

    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-building me-2"></i>Müşteri ve Cihaz</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-7">
                        <label class="form-label">Müşteri <span class="text-danger">*</span></label>
                        <select name="customer_id" id="jobCustomer" class="form-select" required>
                            <option value="">Müşteri seçin...</option>
                            <?php foreach ($customers as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)$form['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= e(getCustomerDisplayName($c)) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">Cihaz</label>
                        <select name="device_id" id="jobDevice" class="form-select">
                            <option value="0">Cihaz seçilmedi</option>
                            <?php foreach ($devices as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" data-customer="<?= (int)$d['customer_id'] ?>" <?= (int)$form['device_id'] === (int)$d['id'] ? 'selected' : '' ?>>
                                <?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?><?= $d['serial_no'] ? ' · ' . e($d['serial_no']) : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Liste seçilen müşteriye göre filtrelenir.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Adres</label>
                        <textarea name="address" class="form-control" rows="2"><?= e($form['address']) ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">İlgili kişi</label>
                        <input type="text" name="contact_name" class="form-control" value="<?= e($form['contact_name']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Telefon</label>
                        <input type="text" name="contact_phone" class="form-control" value="<?= e($form['contact_phone']) ?>">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><i class="bi bi-calendar-event me-2"></i>Planlama</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Teknisyen</label>
                    <select name="assigned_user_id" class="form-select">
                        <option value="0">Atanmadı</option>
                        <?php foreach ($techs as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= (int)$form['assigned_user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Planlanan başlangıç <span class="text-danger">*</span></label>
                    <input type="datetime-local" name="planned_start" class="form-control" value="<?= e($form['planned_start']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Planlanan bitiş</label>
                    <input type="datetime-local" name="planned_end" class="form-control" value="<?= e($form['planned_end']) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Not</label>
                    <textarea name="notes" class="form-control" rows="3"><?= e($form['notes']) ?></textarea>
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> İşi Oluştur</button>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    var customer = document.getElementById('jobCustomer');
    var device = document.getElementById('jobDevice');
    function filterDevices() {
        var cid = customer.value;
        Array.prototype.forEach.call(device.options, function (opt) {
            if (!opt.value || opt.value === '0') return;
            var match = !cid || opt.getAttribute('data-customer') === cid;
            opt.hidden = !match;
            opt.disabled = !match;
            if (!match && opt.selected) { device.value = '0'; }
        });
    }
    customer.addEventListener('change', filterDevices);
    filterDevices();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
