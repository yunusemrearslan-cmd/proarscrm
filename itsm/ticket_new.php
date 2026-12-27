<?php
/**
 * Proars IT SM - Yeni Çağrı
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.tickets', 'manage');

$pdo = getDBConnection();
$pageTitle = 'Yeni Çağrı';
$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers WHERE deleted_at IS NULL ORDER BY company_name, first_name")->fetchAll();
$devices = $pdo->query("SELECT id, customer_id, brand, model, serial_no FROM customer_devices ORDER BY brand, model")->fetchAll();
$categories = $pdo->query("SELECT id, name FROM ticket_categories WHERE is_active = 1 ORDER BY sort_order")->fetchAll();
$assignableUsers = itsmAssignableUsers();

$prefillCallId = (int)($_GET['call_id'] ?? $_POST['call_id'] ?? 0);
$prefillCall = null;
if ($prefillCallId > 0 && canAccessModule('itsm.calls', 'view')) {
    try {
        require_once INCLUDES_PATH . 'calls.php';
        $prefillCall = callsGet($pdo, $prefillCallId);
        if (!$prefillCall || !callsCanAccess($prefillCall, (int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['user_role'] ?? 'user'))) {
            $prefillCall = null;
            $prefillCallId = 0;
        }
    } catch (Throwable $e) {
        $prefillCall = null;
        $prefillCallId = 0;
    }
} elseif ($prefillCallId > 0) {
    $prefillCallId = 0;
}

$errors = [];
$form = [
    'customer_id' => (int)($_POST['customer_id'] ?? ($_GET['customer_id'] ?? ($prefillCall['customer_id'] ?? 0))),
    'device_id' => (int)($_POST['device_id'] ?? ($_GET['device_id'] ?? 0)),
    'category_id' => (int)($_POST['category_id'] ?? 0),
    'priority' => $_POST['priority'] ?? 'normal',
    'channel' => $_POST['channel'] ?? 'phone',
    'assigned_user_id' => (int)($_POST['assigned_user_id'] ?? 0),
    'subject' => trim($_POST['subject'] ?? ($prefillCall ? ('Telefon çağrısı · ' . ($prefillCall['customer_name'] ?: ($prefillCall['from_number'] ?: 'Müşteri'))) : '')),
    'description' => trim($_POST['description'] ?? ($prefillCall ? (string)($prefillCall['interaction_note'] ?? '') : '')),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    if ($form['customer_id'] <= 0) {
        $errors[] = 'Müşteri seçimi zorunludur.';
    }
    if ($form['subject'] === '') {
        $errors[] = 'Konu zorunludur.';
    }
    if (!array_key_exists($form['priority'], itsmPriorityLabels())) {
        $form['priority'] = 'normal';
    }
    if (!array_key_exists($form['channel'], itsmChannelLabels())) {
        $form['channel'] = 'phone';
    }
    if ($form['category_id'] > 0 && !array_filter($categories, fn($c) => (int)$c['id'] === $form['category_id'])) {
        $form['category_id'] = 0;
    }
    if ($form['device_id'] > 0) {
        $devStmt = $pdo->prepare("SELECT id FROM customer_devices WHERE id = ? AND customer_id = ?");
        $devStmt->execute([$form['device_id'], $form['customer_id']]);
        if (!$devStmt->fetchColumn()) {
            $form['device_id'] = 0;
        }
    }

    if ($form['assigned_user_id'] > 0 && !isManagerOrOwner()) {
        $form['assigned_user_id'] = 0;
    }

    // Check warranty expiry and set billable flag
    if ($form['device_id'] > 0) {
        $warrantyCheck = $pdo->prepare("SELECT warranty_end FROM customer_devices WHERE id = ?");
        $warrantyCheck->execute([$form['device_id']]);
        $device = $warrantyCheck->fetch();
        if (!empty($device['warranty_end']) && $device['warranty_end'] < date('Y-m-d')) {
            $form['billable'] = 1;
            setFlashMessage('Bu cihazın garanti süresi dolmuş. Ücretli onarım gerekli.', 'warning');
        } elseif ($device) {
            $form['billable'] = 0;
        }
    }

    if (empty($errors)) {
        [$responseDue, $resolveDue] = itsmSlaComputeDue($form['priority'], time());
        $status = $form['assigned_user_id'] > 0 ? 'assigned' : 'new';

        $ticketNo = itsmNextTicketNo();
        $stmt = $pdo->prepare("INSERT INTO tickets (ticket_no, customer_id, device_id, subject, description, channel, category_id, priority, status,
                                assigned_user_id, created_by, response_due_at, resolve_due_at, billable)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $ticketNo, $form['customer_id'], $form['device_id'] ?: null, $form['subject'], $form['description'] ?: null,
            $form['channel'], $form['category_id'] ?: null, $form['priority'], $status,
            $form['assigned_user_id'] ?: null, (int)$_SESSION['user_id'], $responseDue, $resolveDue, (int)($form['billable'] ?? 0),
        ]);
        $ticketId = (int)$pdo->lastInsertId();

        if ($prefillCallId > 0 && $prefillCall && empty($prefillCall['ticket_id']) && (int)$prefillCall['customer_id'] === (int)$form['customer_id']) {
            $linkedType = ($prefillCall['linked_type'] ?? 'none') === 'none' ? 'ticket' : (string)$prefillCall['linked_type'];
            $linkedId = $linkedType === 'ticket' ? $ticketId : (int)($prefillCall['linked_id'] ?? 0);
            $pdo->prepare('UPDATE calls SET ticket_id = ?, linked_type = ?, linked_id = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$ticketId, $linkedType, $linkedId ?: null, $prefillCallId]);
            callsLogEvent($pdo, $prefillCallId, (int)$_SESSION['user_id'], 'ticket_created', 'ITSM çağrısı oluşturuldu: ' . $ticketNo, ['ticket_id' => $ticketId]);
            callsSyncActivity($pdo, $prefillCallId);
        }

        itsmLogEvent($ticketId, 'create', 'Çağrı oluşturuldu. Öncelik: ' . (itsmPriorityLabels()[$form['priority']] ?? $form['priority']));

        // Audit log
        require_once INCLUDES_PATH . 'audit.php';
        auditLog('itsm.tickets', 'tickets', $ticketId, 'create',
            ['ticket_no' => $ticketNo, 'subject' => $form['subject'], 'priority' => $form['priority'], 'status' => $status],
            null,
            (int)($_SESSION['user_id'] ?? 0));
        if ($form['assigned_user_id'] > 0) {
            itsmLogEvent($ticketId, 'assign', 'Çağrı oluşturulurken atandı.', null, (string)$form['assigned_user_id']);
        }

        require_once INCLUDES_PATH . 'notifications.php';
        $recipients = portalRecipientsForCustomer($pdo, (int)$form['customer_id']);
        notify('ticket.created', [
            'id' => $ticketId,
            'subject' => $form['subject'],
        ], $recipients);

        require_once INCLUDES_PATH . 'integrations.php';
        integrationDispatch('ticket.created', [
            'ticket_no' => $ticketNo,
            'subject' => $form['subject'],
            'priority' => $form['priority'],
            'channel' => $form['channel'],
        ]);

        setFlashMessage('Çağrı oluşturuldu.', 'success');
        redirect(ITSM_URL . 'ticket.php?id=' . $ticketId);
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<a name="main-content"></a>
<div class="page-header">
    <div>
        <h1><i class="bi bi-plus-circle me-2"></i>Yeni Çağrı</h1>
        <p class="text-muted mb-0">Müşteri talebini kaydedin; SLA süresi önceliğe göre otomatik başlar.</p>
    </div>
    <a href="<?= ITSM_URL ?>tickets.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Çağrılar</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <input type="hidden" name="call_id" value="<?= (int)$prefillCallId ?>">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Talep Bilgileri</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label" for="customer_id">Müşteri <span class="text-danger">*</span></label>
                        <select name="customer_id" class="form-select" id="customer_id" required>
                            <option value="">Müşteri seçin...</option>
                            <?php foreach ($customers as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= $form['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= e(getCustomerDisplayName($c)) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ticketDevice">Cihaz</label>
                        <select name="device_id" id="ticketDevice" class="form-select">
                            <option value="0">Cihaz seçilmedi</option>
                            <?php foreach ($devices as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" data-customer="<?= (int)$d['customer_id'] ?>" <?= (int)$form['device_id'] === (int)$d['id'] ? 'selected' : '' ?>>
                                <?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?><?= $d['serial_no'] ? ' · ' . e($d['serial_no']) : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="category_id">Kategori</label>
                        <select name="category_id" class="form-select" id="category_id">
                            <option value="0">Seçiniz</option>
                            <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>" <?= $form['category_id'] === (int)$cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="subject">Konu <span class="text-danger">*</span></label>
                        <input type="text" name="subject" class="form-control" id="subject" maxlength="255" value="<?= e($form['subject']) ?>" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="description">Açıklama</label>
                        <textarea name="description" class="form-control" id="description" rows="6" placeholder="Müşterinin bildirdiği sorun, hata mesajı, yapılan ilk kontroller..."><?= e($form['description']) ?></textarea>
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
                    <label class="form-label" for="priority">Öncelik</label>
                    <select name="priority" class="form-select" id="priority">
                        <?php foreach (itsmPriorityLabels() as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $form['priority'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php $sla = itsmSlaPolicy($form['priority']); ?>
                    <div class="form-text">Yanıt: <?= itsmDurationText($sla[0] * 60) ?> · Çözüm: <?= itsmDurationText($sla[1] * 60) ?></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="billable">Billable</label>
                    <select name="billable" class="form-select" id="billable">
                        <option value="1" <?= ($form['billable'] ?? 0) == 1 ? 'selected' : '' ?>>Evet</option>
                        <option value="0" <?= ($form['billable'] ?? 0) == 0 ? 'selected' : '' ?>>Hayır</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="channel">Kanal</label>
                    <select name="channel" class="form-select" id="channel">
                        <?php foreach (itsmChannelLabels() as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $form['channel'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (isManagerOrOwner()): ?>
                <div class="mb-3">
                    <label class="form-label" for="assigned_user_id">Atanan</label>
                    <select name="assigned_user_id" class="form-select" id="assigned_user_id">
                        <option value="0">Atanmadı</option>
                        <?php foreach ($assignableUsers as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $form['assigned_user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> Çağrıyı Kaydet</button>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    var customer = document.getElementById('customer_id');
    var device = document.getElementById('ticketDevice');
    if (!customer || !device) return;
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
