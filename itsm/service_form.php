<?php
/**
 * Proars IT SM - Servis Formu (yerinde / uzaktan / atölye)
 * Müşteri imzası canvas ile alınır; imzalanınca bağlı çağrı ve saha işi kapanır.
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.field', 'view');

$pdo = getDBConnection();
$canManage = canAccessModule('itsm.field', 'manage');
$id = (int)($_GET['id'] ?? 0);

$form = [
    'id' => 0, 'form_no' => '', 'type' => 'onsite', 'ticket_id' => 0, 'field_job_id' => 0,
    'customer_id' => 0, 'device_id' => 0, 'reported_issue' => '', 'diagnosis' => '', 'work_done' => '',
    'parts_used' => '', 'parts_cost' => 0.0, 'is_warranty' => 0, 'labor_hours' => 0.0, 'labor_rate' => 0.0,
    'total_amount' => 0.0, 'currency' => 'TRY', 'vat_rate' => 20.0, 'technician_id' => (int)($_SESSION['user_id'] ?? 0),
    'customer_signature' => null, 'signed_by_name' => '', 'signed_at' => null, 'status' => 'draft',
];

if ($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM service_forms WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        setFlashMessage('Servis formu bulunamadı.', 'danger');
        redirect(ITSM_URL . 'jobs.php');
    }
    $form = $row;
} else {
    $jobId = (int)($_GET['job_id'] ?? $_POST['field_job_id'] ?? 0);
    $ticketId = (int)($_GET['ticket_id'] ?? $_POST['ticket_id'] ?? 0);

    if ($jobId > 0) {
        $stmt = $pdo->prepare("SELECT j.*, t.subject AS ticket_subject, t.description AS ticket_description
                               FROM field_jobs j LEFT JOIN tickets t ON t.id = j.ticket_id WHERE j.id = ?");
        $stmt->execute([$jobId]);
        if ($job = $stmt->fetch()) {
            $form['field_job_id'] = (int)$job['id'];
            $form['ticket_id'] = (int)($job['ticket_id'] ?? 0);
            $form['customer_id'] = (int)$job['customer_id'];
            $form['device_id'] = (int)($job['device_id'] ?? 0);
            $form['type'] = 'onsite';
            $form['reported_issue'] = trim(($job['ticket_subject'] ?? '') . "\n" . ($job['ticket_description'] ?? ''));
            $form['technician_id'] = (int)($job['assigned_user_id'] ?: ($_SESSION['user_id'] ?? 0));
            $form['labor_rate'] = 0;
        }
    } elseif ($ticketId > 0) {
        $stmt = $pdo->prepare("SELECT * FROM tickets WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$ticketId]);
        if ($ticket = $stmt->fetch()) {
            $form['ticket_id'] = (int)$ticket['id'];
            $form['customer_id'] = (int)$ticket['customer_id'];
            $form['device_id'] = (int)($ticket['device_id'] ?? 0);
            $form['reported_issue'] = trim($ticket['subject'] . "\n" . $ticket['description']);
            $form['technician_id'] = (int)($ticket['assigned_user_id'] ?: ($_SESSION['user_id'] ?? 0));
        }
    } elseif (!empty($_GET['customer_id'])) {
        $form['customer_id'] = (int)$_GET['customer_id'];
        $form['device_id'] = (int)($_GET['device_id'] ?? 0);
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız.';
    }
    if (!$canManage) {
        requireModuleAccess('itsm.field', 'manage');
    }

    $data = [
        'type' => $_POST['type'] ?? 'onsite',
        'ticket_id' => (int)($_POST['ticket_id'] ?? 0),
        'field_job_id' => (int)($_POST['field_job_id'] ?? 0),
        'customer_id' => (int)($_POST['customer_id'] ?? 0),
        'device_id' => (int)($_POST['device_id'] ?? 0),
        'reported_issue' => trim($_POST['reported_issue'] ?? ''),
        'diagnosis' => trim($_POST['diagnosis'] ?? ''),
        'work_done' => trim($_POST['work_done'] ?? ''),
        'parts_used' => trim($_POST['parts_used'] ?? ''),
        'parts_cost' => max(0, (float)str_replace(',', '.', $_POST['parts_cost'] ?? '0')),
        'is_warranty' => isset($_POST['is_warranty']) ? 1 : 0,
        'labor_hours' => max(0, (float)str_replace(',', '.', $_POST['labor_hours'] ?? '0')),
        'labor_rate' => max(0, (float)str_replace(',', '.', $_POST['labor_rate'] ?? '0')),
        'currency' => $_POST['currency'] ?? 'TRY',
        'vat_rate' => max(0, (float)str_replace(',', '.', $_POST['vat_rate'] ?? '20')),
        'technician_id' => (int)($_POST['technician_id'] ?? 0),
    ];
    $data['total_amount'] = round($data['labor_hours'] * $data['labor_rate'] + $data['parts_cost'], 2);
    $form = array_merge($form, $data);

    if (!array_key_exists($data['type'], itsmFormTypes())) {
        $form['type'] = 'onsite';
    }
    if (!array_key_exists($form['currency'], CURRENCIES)) {
        $form['currency'] = 'TRY';
    }
    if ($data['customer_id'] <= 0) {
        $errors[] = 'Müşteri zorunludur.';
    }
    if ($data['reported_issue'] === '' && $data['work_done'] === '') {
        $errors[] = 'Şikayet veya yapılan işlem alanlarından en az biri doldurulmalıdır.';
    }

    $action = $_POST['action'] ?? 'save';
    $signatureName = null;
    if ($action === 'sign') {
        if (trim($_POST['signed_by_name'] ?? '') === '') {
            $errors[] = 'İmzalayan kişinin adı zorunludur.';
        }
        $signatureName = itsmSaveSignature($_POST['signature_data'] ?? '');
        if (!$signatureName) {
            $errors[] = 'İmza alınamadı. Lütfen imza alanına tekrar imzalayın.';
        }
    }

    if (empty($errors)) {
        $status = $action === 'sign' ? 'approved' : 'draft';
        $signedAt = $action === 'sign' ? date('Y-m-d H:i:s') : null;

        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE service_forms SET type = ?, ticket_id = ?, field_job_id = ?, customer_id = ?, device_id = ?,
                                   reported_issue = ?, diagnosis = ?, work_done = ?, parts_used = ?, parts_cost = ?, is_warranty = ?,
                                   labor_hours = ?, labor_rate = ?, total_amount = ?, currency = ?, vat_rate = ?, technician_id = ?,
                                   customer_signature = COALESCE(?, customer_signature), signed_by_name = COALESCE(?, signed_by_name),
                                   signed_at = COALESCE(?, signed_at), status = IF(? = 'approved', 'approved', status)
                                   WHERE id = ?");
            $stmt->execute([$form['type'], $data['ticket_id'] ?: null, $data['field_job_id'] ?: null, $form['customer_id'],
                $data['device_id'] ?: null, $data['reported_issue'] ?: null, $data['diagnosis'] ?: null, $data['work_done'] ?: null,
                $data['parts_used'] ?: null, $data['parts_cost'], $data['is_warranty'], $data['labor_hours'], $data['labor_rate'],
                $data['total_amount'], $form['currency'], $form['vat_rate'], $data['technician_id'] ?: null,
                $signatureName, $signatureName ? trim($_POST['signed_by_name']) : null, $signedAt, $status, $id]);
        } else {
            $form['form_no'] = itsmNextFormNo();
            $stmt = $pdo->prepare("INSERT INTO service_forms (form_no, type, ticket_id, field_job_id, customer_id, device_id,
                                   reported_issue, diagnosis, work_done, parts_used, parts_cost, is_warranty, labor_hours, labor_rate,
                                   total_amount, currency, vat_rate, technician_id, customer_signature, signed_by_name, signed_at, status)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$form['form_no'], $form['type'], $data['ticket_id'] ?: null, $data['field_job_id'] ?: null,
                $form['customer_id'], $data['device_id'] ?: null, $data['reported_issue'] ?: null, $data['diagnosis'] ?: null,
                $data['work_done'] ?: null, $data['parts_used'] ?: null, $data['parts_cost'], $data['is_warranty'],
                $data['labor_hours'], $data['labor_rate'], $data['total_amount'], $form['currency'], $form['vat_rate'],
                $data['technician_id'] ?: null, $signatureName, $signatureName ? trim($_POST['signed_by_name']) : null,
                $signedAt, $status]);
            $id = (int)$pdo->lastInsertId();
        }

        auditLog('itsm.field', 'service_forms', $id, $action === 'sign' ? 'sign' : 'save', ['status' => $status]);
        if ($action === 'sign') {
            // Bağlı saha işi + çağrı kapanışı
            if ($data['field_job_id'] > 0) {
                $jobStmt = $pdo->prepare("SELECT actual_start FROM field_jobs WHERE id = ?");
                $jobStmt->execute([$data['field_job_id']]);
                $start = $jobStmt->fetchColumn();
                $minutes = $start ? max(0, (int)round((time() - strtotime($start)) / 60)) : null;
                $pdo->prepare("UPDATE field_jobs SET actual_end = NOW(), work_minutes = COALESCE(work_minutes, ?), status = 'done' WHERE id = ?")
                    ->execute([$minutes, $data['field_job_id']]);
                if ($data['ticket_id'] > 0) {
                    itsmLogEvent($data['ticket_id'], 'field', 'Saha işi tamamlandı ve servis formu imzalandı.');
                }
            }
            if ($data['ticket_id'] > 0) {
                $oldStatusStmt = $pdo->prepare("SELECT status FROM tickets WHERE id = ? AND deleted_at IS NULL LIMIT 1");
                $oldStatusStmt->execute([$data['ticket_id']]);
                $oldTicketStatus = (string)$oldStatusStmt->fetchColumn();
                $resolution = trim('Servis formu ' . $form['form_no'] . ' imzalandı. ' . ($data['work_done'] ?: $data['diagnosis']));
                $pdo->prepare("UPDATE tickets SET status = 'resolved', resolution = ?, resolved_at = COALESCE(resolved_at, NOW()),
                               first_response_at = COALESCE(first_response_at, NOW()) WHERE id = ?")
                    ->execute([$resolution, $data['ticket_id']]);
                itsmSlaHandleStatusChange($pdo, (int)$data['ticket_id'], $oldTicketStatus, 'resolved');
                itsmLogEvent($data['ticket_id'], 'resolve', 'Müşteri imzası alındı: ' . $form['form_no'] . ' (' . trim((string)$_POST['signed_by_name']) . ')');
                require_once CRM_PATH . 'includes/notifications.php';
                if (function_exists('resolveNotifications')) {
                    resolveNotifications($pdo, 'ticket', (int)$data['ticket_id']);
                }
            }
            setFlashMessage('Servis formu imzalandı ve kayıt kapatıldı.', 'success');
        } else {
            setFlashMessage('Servis formu kaydedildi (taslak).', 'success');
        }

        redirect(ITSM_URL . 'service_form.php?id=' . $id);
    }
}

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$devices = $pdo->query("SELECT id, customer_id, brand, model, serial_no FROM customer_devices ORDER BY brand, model")->fetchAll();
$techs = itsmAssignableUsers();

$isSigned = !empty($form['signed_at']);
$pageTitle = $form['form_no'] !== '' ? $form['form_no'] . ' · Servis Formu' : 'Yeni Servis Formu';

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <?php if ($form['field_job_id']): ?>
            <a href="<?= ITSM_URL ?>job.php?id=<?= (int)$form['field_job_id'] ?>" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Saha işi</a> ·
            <?php else: ?>
            <a href="<?= ITSM_URL ?>tickets.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrılar</a> ·
            <?php endif; ?>
            <?= e($form['form_no'] ?: 'Yeni form') ?>
        </div>
        <h1 class="h3 mb-1">Servis Formu</h1>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($form['form_no']): ?><span class="badge bg-secondary"><?= e($form['form_no']) ?></span><?php endif; ?>
            <span class="badge bg-<?= $isSigned ? 'success' : 'secondary' ?>"><?= e(itsmFormStatuses()[$form['status']] ?? $form['status']) ?></span>
            <?php if ($isSigned): ?><span class="badge bg-light text-dark border">İmza: <?= e($form['signed_by_name']) ?> · <?= formatDate($form['signed_at'], 'd.m.Y H:i') ?></span><?php endif; ?>
        </div>
    </div>
    <?php if ($form['id'] > 0): ?>
    <a href="<?= ITSM_URL ?>service_form_pdf.php?id=<?= (int)$form['id'] ?>" target="_blank" class="btn btn-outline-primary">
        <i class="bi bi-file-earmark-pdf me-1"></i> PDF
    </a>
    <?php endif; ?>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($isSigned): ?>
<div class="alert alert-success d-flex justify-content-between align-items-center">
    <span><i class="bi bi-patch-check me-1"></i>Form imzalanarak kapatıldı. Değişiklik için yeni bir form oluşturun.</span>
    <?php if ($form['field_job_id']): ?><a href="<?= ITSM_URL ?>job.php?id=<?= (int)$form['field_job_id'] ?>" class="btn btn-sm btn-outline-success">Saha işine dön</a><?php endif; ?>
</div>
<?php endif; ?>

<form method="POST" id="serviceForm" class="row g-4">
    <?= csrfField() ?>
    <input type="hidden" name="ticket_id" value="<?= (int)$form['ticket_id'] ?>">
    <input type="hidden" name="field_job_id" value="<?= (int)$form['field_job_id'] ?>">
    <input type="hidden" name="signature_data" id="signatureData" value="">

    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-card-text me-2"></i>Servis Bilgileri</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Müşteri <span class="text-danger">*</span></label>
                        <select name="customer_id" class="form-select" required <?= $isSigned ? 'disabled' : '' ?>>
                            <option value="">Müşteri seçin...</option>
                            <?php foreach ($customers as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)$form['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(getCustomerDisplayName($c)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Form Tipi</label>
                        <select name="type" class="form-select" <?= $isSigned ? 'disabled' : '' ?>>
                            <?php foreach (itsmFormTypes() as $key => $label): ?>
                            <option value="<?= $key ?>" <?= $form['type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Teknisyen</label>
                        <select name="technician_id" class="form-select" <?= $isSigned ? 'disabled' : '' ?>>
                            <option value="0">—</option>
                            <?php foreach ($techs as $u): ?>
                            <option value="<?= (int)$u['id'] ?>" <?= (int)$form['technician_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Cihaz</label>
                        <select name="device_id" class="form-select" <?= $isSigned ? 'disabled' : '' ?>>
                            <option value="0">Cihaz seçilmedi</option>
                            <?php foreach ($devices as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" data-customer="<?= (int)$d['customer_id'] ?>" <?= (int)$form['device_id'] === (int)$d['id'] ? 'selected' : '' ?>>
                                <?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?><?= $d['serial_no'] ? ' · ' . e($d['serial_no']) : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Müşterinin bildirdiği şikayet</label>
                        <textarea name="reported_issue" class="form-control" rows="3" <?= $isSigned ? 'disabled' : '' ?>><?= e($form['reported_issue']) ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Teşhis</label>
                        <textarea name="diagnosis" class="form-control" rows="2" <?= $isSigned ? 'disabled' : '' ?>><?= e($form['diagnosis']) ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Yapılan işlem</label>
                        <textarea name="work_done" class="form-control" rows="3" placeholder="Sürücü güncellendi, toner değişti, test baskısı alındı..." <?= $isSigned ? 'disabled' : '' ?>><?= e($form['work_done']) ?></textarea>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label">Kullanılan parçalar</label>
                        <textarea name="parts_used" class="form-control" rows="2" placeholder="Toner 1 adet, ethernet kablosu 2 m..." <?= $isSigned ? 'disabled' : '' ?>><?= e($form['parts_used']) ?></textarea>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Parça tutarı</label>
                        <input type="number" step="0.01" min="0" name="parts_cost" class="form-control money-field" value="<?= number_format((float)$form['parts_cost'], 2, '.', '') ?>" <?= $isSigned ? 'disabled' : '' ?>>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-cash-coin me-2"></i>Ücret</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">İşçilik (saat)</label>
                        <input type="number" step="0.25" min="0" name="labor_hours" class="form-control money-field" value="<?= number_format((float)$form['labor_hours'], 2, '.', '') ?>" <?= $isSigned ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Saat ücreti</label>
                        <input type="number" step="0.01" min="0" name="labor_rate" class="form-control money-field" value="<?= number_format((float)$form['labor_rate'], 2, '.', '') ?>" <?= $isSigned ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">KDV %</label>
                        <input type="number" step="0.01" min="0" name="vat_rate" class="form-control" value="<?= number_format((float)$form['vat_rate'], 2, '.', '') ?>" <?= $isSigned ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Para Birimi</label>
                        <select name="currency" class="form-select" <?= $isSigned ? 'disabled' : '' ?>>
                            <?php foreach (array_keys(CURRENCIES) as $code): ?>
                            <option value="<?= $code ?>" <?= $form['currency'] === $code ? 'selected' : '' ?>><?= $code ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Garanti</label>
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" name="is_warranty" id="isWarranty" <?= !empty($form['is_warranty']) ? 'checked' : '' ?> <?= $isSigned ? 'disabled' : '' ?>>
                            <label class="form-check-label small" for="isWarranty">Garanti içi</label>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="alert alert-light border mb-0 small">
                            Toplam: <strong id="formTotalText"><?= formatMoney((float)$form['total_amount'], $form['currency']) ?></strong>
                            (işçilik + parça, KDV hariç) · <span id="formTotalVatText">KDV dahil <?= formatMoney((float)$form['total_amount'] * (1 + (float)$form['vat_rate'] / 100), $form['currency']) ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-pen me-2"></i>Müşteri Onayı / İmza</div>
            <div class="card-body">
                <?php if ($form['customer_signature'] && file_exists(UPLOADS_PATH . 'service_signatures/' . $form['customer_signature'])): ?>
                    <img src="<?= BASE_URL ?>download.php?type=signature&id=<?= (int)$form['id'] ?>" alt="Müşteri imzası"
                         style="width:100%; max-height:180px; object-fit:contain; border:1px solid var(--app-border); border-radius:8px; background:#fff;">
                    <div class="small text-muted mt-2"><?= e($form['signed_by_name']) ?> · <?= formatDate($form['signed_at'], 'd.m.Y H:i') ?></div>
                <?php elseif ($isSigned): ?>
                    <div class="text-muted small">İmza kaydı bulunamadı.</div>
                <?php elseif ($canManage): ?>
                    <div class="text-muted small">Imza yöntemi belirtilmedi; canvas kaldırıldı. İmza kaydı PDF'ye eklenir veya upload entegresi yapıldıktan sonra wire.</div>
                <?php else: ?>
                    <div class="text-muted small">İmza almak için yönetim yetkisi gerekir.</div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canManage && !$isSigned): ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-check2-circle me-2"></i>Kaydet</div>
            <div class="card-body d-grid gap-2">
                <button type="submit" name="action" value="save" class="btn btn-outline-secondary">
                    <i class="bi bi-save me-1"></i> Taslak Olarak Kaydet
                </button>
                <button type="submit" name="action" value="sign" class="btn btn-app" id="btnSign">
                    <i class="bi bi-vector-pen me-1"></i> İmzala ve Kaydı Kapat
                </button>
                <div class="form-text text-center">
                    İmzalandığında bağlı saha işi tamamlanır<?= $form['ticket_id'] ? ' ve çağrı çözüldü olarak kapanır' : '' ?>.
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</form>

<?php if ($canManage && !$isSigned): ?>
<script>
(function () {
    var canvas = document.getElementById('sigPad');
    if (!canvas) return;
    var hidden = document.getElementById('signatureData');
    var ctx = canvas.getContext('2d');
    var drawing = false, hasInk = false;

    function fit() {
        var ratio = window.devicePixelRatio || 1;
        var rect = canvas.getBoundingClientRect();
        var snapshot = hasInk ? canvas.toDataURL('image/png') : null;
        canvas.width = Math.max(300, Math.floor(rect.width * ratio));
        canvas.height = Math.max(150, Math.floor(rect.height * ratio));
        ctx.scale(ratio, ratio);
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.strokeStyle = '#1b1b1b';
        if (snapshot) {
            var img = new Image();
            img.onload = function () { ctx.drawImage(img, 0, 0, rect.width, rect.height); };
            img.src = snapshot;
        }
    }

    function pos(evt) {
        var rect = canvas.getBoundingClientRect();
        var p = evt.touches ? evt.touches[0] : evt;
        return { x: p.clientX - rect.left, y: p.clientY - rect.top };
    }

    function start(evt) { evt.preventDefault(); drawing = true; var p = pos(evt); ctx.beginPath(); ctx.moveTo(p.x, p.y); }
    function move(evt) {
        if (!drawing) return;
        evt.preventDefault();
        var p = pos(evt);
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
        hasInk = true;
    }
    function end(evt) {
        if (!drawing) return;
        drawing = false;
        if (hasInk) hidden.value = canvas.toDataURL('image/png');
    }

    canvas.addEventListener('mousedown', start);
    canvas.addEventListener('mousemove', move);
    window.addEventListener('mouseup', end);
    canvas.addEventListener('touchstart', start, { passive: false });
    canvas.addEventListener('touchmove', move, { passive: false });
    canvas.addEventListener('touchend', end);

    document.getElementById('clearSig').addEventListener('click', function () {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        hasInk = false;
        hidden.value = '';
    });

    window.addEventListener('resize', fit);
    fit();

    document.getElementById('btnSign').addEventListener('click', function (evt) {
        if (!hidden.value) {
            evt.preventDefault();
            alert('Lütfen müşteri imzasını alın (imza alanına imzalayın).');
        }
    });

    // Toplam göstergesi
    function recalc() {
        var hours = parseFloat(document.querySelector('[name="labor_hours"]').value) || 0;
        var rate = parseFloat(document.querySelector('[name="labor_rate"]').value) || 0;
        var parts = parseFloat(document.querySelector('[name="parts_cost"]').value) || 0;
        var vat = parseFloat(document.querySelector('[name="vat_rate"]').value) || 0;
        var cur = document.querySelector('[name="currency"]').value;
        var total = hours * rate + parts;
        var sym = { TRY: '₺', USD: '$', EUR: '€', GBP: '£' }[cur] || cur;
        var fmt = function (v) { return v.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' ' + sym; };
        document.getElementById('formTotalText').textContent = fmt(total);
        document.getElementById('formTotalVatText').textContent = 'KDV dahil ' + fmt(total * (1 + vat / 100));
    }
    ['labor_hours', 'labor_rate', 'parts_cost', 'vat_rate', 'currency'].forEach(function (name) {
        var el = document.querySelector('[name="' + name + '"]');
        if (el) el.addEventListener('input', recalc);
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
