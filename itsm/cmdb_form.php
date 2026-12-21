<?php
/**
 * Proars IT SM - CMDB Öğesi Oluştur / Düzenle
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.cmdb', 'manage');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$item = null;
if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM cmdb_items WHERE id = ?");
    $st->execute([$id]);
    $item = $st->fetch();
    if (!$item) {
        setFlashMessage('CMDB öğesi bulunamadı.', 'danger');
        redirect(ITSM_URL . 'cmdb.php');
    }
}
$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$devices = $pdo->query("SELECT id, customer_id, brand, model, serial_no FROM customer_devices ORDER BY brand, model")->fetchAll();

$form = [
    'name' => $item['name'] ?? '',
    'ci_type' => $item['ci_type'] ?? 'server',
    'status' => $item['status'] ?? 'in_use',
    'environment' => $item['environment'] ?? 'production',
    'criticality' => $item['criticality'] ?? 'medium',
    'customer_id' => (int)($item['customer_id'] ?? 0),
    'device_id' => (int)($item['device_id'] ?? 0),
    'location' => $item['location'] ?? '',
    'manufacturer' => $item['manufacturer'] ?? '',
    'model' => $item['model'] ?? '',
    'serial_no' => $item['serial_no'] ?? '',
    'ip_address' => $item['ip_address'] ?? '',
    'support_group' => $item['support_group'] ?? '',
    'notes' => $item['notes'] ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    foreach (['name', 'location', 'manufacturer', 'model', 'serial_no', 'ip_address', 'support_group', 'notes'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    foreach (['ci_type', 'status', 'environment', 'criticality'] as $f) {
        $form[$f] = (string)($_POST[$f] ?? '');
    }
    $form['customer_id'] = (int)($_POST['customer_id'] ?? 0);
    $form['device_id'] = (int)($_POST['device_id'] ?? 0);

    if ($form['name'] === '') {
        $errors[] = 'Ad zorunludur.';
    }
    if (!array_key_exists($form['ci_type'], itsmCiTypes())) {
        $form['ci_type'] = 'other';
    }
    if (!array_key_exists($form['status'], itsmCiStatuses())) {
        $form['status'] = 'in_use';
    }
    if (!array_key_exists($form['environment'], itsmCiEnvironments())) {
        $form['environment'] = 'production';
    }
    if (!array_key_exists($form['criticality'], itsmRiskLabels())) {
        $form['criticality'] = 'medium';
    }
    if ($form['ip_address'] !== '' && filter_var($form['ip_address'], FILTER_VALIDATE_IP) === false) {
        $errors[] = 'IP adresi geçersiz.';
    }
    if ($form['customer_id'] <= 0) {
        $form['customer_id'] = 0;
    }
    if ($form['device_id'] > 0) {
        $st = $pdo->prepare("SELECT id FROM customer_devices WHERE id = ?");
        $st->execute([$form['device_id']]);
        if (!$st->fetchColumn()) {
            $form['device_id'] = 0;
        }
    }

    if (empty($errors)) {
        if ($item) {
            $pdo->prepare("UPDATE cmdb_items SET name=?, ci_type=?, status=?, environment=?, criticality=?, customer_id=?, device_id=?,
                                  location=?, manufacturer=?, model=?, serial_no=?, ip_address=?, support_group=?, notes=?
                            WHERE id = ?")
                ->execute([
                    $form['name'], $form['ci_type'], $form['status'], $form['environment'], $form['criticality'],
                    $form['customer_id'] ?: null, $form['device_id'] ?: null, $form['location'] ?: null, $form['manufacturer'] ?: null,
                    $form['model'] ?: null, $form['serial_no'] ?: null, $form['ip_address'] ?: null, $form['support_group'] ?: null,
                    $form['notes'] ?: null, $id,
                ]);
            setFlashMessage('CMDB öğesi güncellendi.', 'success');
            auditLog('itsm.cmdb', 'cmdb_items', $id, 'update');
            redirect(ITSM_URL . 'cmdb_view.php?id=' . $id);
        }
        $no = itsmNextModuleNo('cmdb_items', 'CI');
        $pdo->prepare("INSERT INTO cmdb_items (ci_no, name, ci_type, status, environment, criticality, customer_id, device_id,
                              location, manufacturer, model, serial_no, ip_address, support_group, notes, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $no, $form['name'], $form['ci_type'], $form['status'], $form['environment'], $form['criticality'],
                $form['customer_id'] ?: null, $form['device_id'] ?: null, $form['location'] ?: null, $form['manufacturer'] ?: null,
                $form['model'] ?: null, $form['serial_no'] ?: null, $form['ip_address'] ?: null, $form['support_group'] ?: null,
                $form['notes'] ?: null, (int)$_SESSION['user_id'],
            ]);
        setFlashMessage('CMDB öğesi oluşturuldu: ' . $no, 'success');
        auditLog('itsm.cmdb', 'cmdb_items', (int)$pdo->lastInsertId(), 'create');
        redirect(ITSM_URL . 'cmdb_view.php?id=' . (int)$pdo->lastInsertId());
    }
}

$pageTitle = $item ? 'CMDB Öğesini Düzenle · ' . $item['ci_no'] : 'Yeni CMDB Öğesi';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-hdd-network me-2"></i><?= $item ? 'CMDB Öğesini Düzenle' : 'Yeni CMDB Öğesi' ?></h1>
        <p class="text-muted mb-0"><?= $item ? e($item['ci_no']) : 'Yapılandırma öğesi bilgilerini girin' ?></p>
    </div>
    <a href="<?= $item ? ITSM_URL . 'cmdb_view.php?id=' . (int)$item['id'] : ITSM_URL . 'cmdb.php' ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Öğe Bilgileri</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="name">Ad <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="name" class="form-control" maxlength="190" value="<?= e($form['name']) ?>" required>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="manufacturer">Üretici</label>
                        <input type="text" name="manufacturer" id="manufacturer" class="form-control" value="<?= e($form['manufacturer']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="model">Model</label>
                        <input type="text" name="model" id="model" class="form-control" value="<?= e($form['model']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="serial_no">Seri No</label>
                        <input type="text" name="serial_no" id="serial_no" class="form-control" value="<?= e($form['serial_no']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ip_address">IP Adresi</label>
                        <input type="text" name="ip_address" id="ip_address" class="form-control" value="<?= e($form['ip_address']) ?>" placeholder="10.0.0.10">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="location">Konum</label>
                        <input type="text" name="location" id="location" class="form-control" value="<?= e($form['location']) ?>" placeholder="Merkez sunucu odası, 2. kat...">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="support_group">Destek grubu</label>
                        <input type="text" name="support_group" id="support_group" class="form-control" value="<?= e($form['support_group']) ?>" placeholder="Altyapı, Ağ ekibi...">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="notes">Notlar</label>
                        <textarea name="notes" id="notes" class="form-control" rows="3"><?= e($form['notes']) ?></textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i>Sınıflandırma ve İlişki</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="ci_type">Tür</label>
                    <select name="ci_type" id="ci_type" class="form-select">
                        <?php foreach (itsmCiTypes() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['ci_type'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label" for="status">Durum</label>
                        <select name="status" id="status" class="form-select">
                            <?php foreach (itsmCiStatuses() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="environment">Ortam</label>
                        <select name="environment" id="environment" class="form-select">
                            <?php foreach (itsmCiEnvironments() as $k => $l): ?>
                            <option value="<?= $k ?>" <?= $form['environment'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="criticality">Kritiklik</label>
                    <select name="criticality" id="criticality" class="form-select">
                        <?php foreach (itsmRiskLabels() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['criticality'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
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
                    <label class="form-label" for="device_id">Cihaz kaydı (opsiyonel)</label>
                    <select name="device_id" id="device_id" class="form-select">
                        <option value="0">Bağlı değil</option>
                        <?php foreach ($devices as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= $form['device_id'] === (int)$d['id'] ? 'selected' : '' ?>>
                            <?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? '')) . ($d['serial_no'] ? ' · ' . $d['serial_no'] : '')) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> <?= $item ? 'Güncelle' : 'Öğeyi Kaydet' ?></button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
