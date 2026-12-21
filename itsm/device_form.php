<?php
/**
 * Proars IT SM - Cihaz Ekle / Düzenle
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.devices', 'manage');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$pageTitle = $id ? 'Cihaz Düzenle' : 'Yeni Cihaz';

$device = [
    'id' => 0, 'customer_id' => (int)($_GET['customer_id'] ?? 0), 'device_type' => 'pc',
    'brand' => '', 'model' => '', 'serial_no' => '', 'asset_tag' => '', 'location' => '',
    'purchase_date' => '', 'warranty_start' => '', 'warranty_end' => '', 'warranty_type' => 'none',
    'status' => 'active', 'notes' => '',
];

if ($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM customer_devices WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        setFlashMessage('Cihaz bulunamadı.', 'danger');
        redirect(ITSM_URL . 'devices.php');
    }
    $device = $row;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız.';
    }

    $data = [
        'customer_id' => (int)($_POST['customer_id'] ?? 0),
        'device_type' => $_POST['device_type'] ?? 'other',
        'brand' => trim($_POST['brand'] ?? ''),
        'model' => trim($_POST['model'] ?? ''),
        'serial_no' => trim($_POST['serial_no'] ?? ''),
        'asset_tag' => trim($_POST['asset_tag'] ?? ''),
        'location' => trim($_POST['location'] ?? ''),
        'purchase_date' => ($_POST['purchase_date'] ?? '') ?: null,
        'warranty_start' => ($_POST['warranty_start'] ?? '') ?: null,
        'warranty_end' => ($_POST['warranty_end'] ?? '') ?: null,
        'warranty_type' => $_POST['warranty_type'] ?? 'none',
        'status' => $_POST['status'] ?? 'active',
        'notes' => trim($_POST['notes'] ?? ''),
    ];

    if ($data['customer_id'] <= 0) {
        $errors[] = 'Müşteri seçimi zorunludur.';
    }
    if ($data['brand'] === '' && $data['model'] === '') {
        $errors[] = 'Marka veya model alanlarından en az biri doldurulmalıdır.';
    }
    if (!array_key_exists($data['device_type'], itsmDeviceTypes())) {
        $data['device_type'] = 'other';
    }
    if (!array_key_exists($data['warranty_type'], itsmWarrantyTypes())) {
        $data['warranty_type'] = 'none';
    }
    if (!array_key_exists($data['status'], itsmDeviceStatuses())) {
        $data['status'] = 'active';
    }
    if ($data['warranty_start'] && $data['warranty_end'] && $data['warranty_end'] < $data['warranty_start']) {
        $errors[] = 'Garanti bitiş tarihi başlangıçtan önce olamaz.';
    }

    $device = array_merge($device, $data);

    if (empty($errors)) {
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE customer_devices SET customer_id = ?, device_type = ?, brand = ?, model = ?, serial_no = ?,
                                   asset_tag = ?, location = ?, purchase_date = ?, warranty_start = ?, warranty_end = ?, warranty_type = ?,
                                   status = ?, notes = ? WHERE id = ?");
            $stmt->execute([$data['customer_id'], $data['device_type'], $data['brand'] ?: null, $data['model'] ?: null,
                $data['serial_no'] ?: null, $data['asset_tag'] ?: null, $data['location'] ?: null,
                $data['purchase_date'], $data['warranty_start'], $data['warranty_end'], $data['warranty_type'],
                $data['status'], $data['notes'] ?: null, $id]);
            setFlashMessage('Cihaz güncellendi.', 'success');
            auditLog('itsm.devices', 'customer_devices', $id, 'update');
        } else {
            $stmt = $pdo->prepare("INSERT INTO customer_devices (customer_id, device_type, brand, model, serial_no, asset_tag, location,
                                   purchase_date, warranty_start, warranty_end, warranty_type, status, notes)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$data['customer_id'], $data['device_type'], $data['brand'] ?: null, $data['model'] ?: null,
                $data['serial_no'] ?: null, $data['asset_tag'] ?: null, $data['location'] ?: null,
                $data['purchase_date'], $data['warranty_start'], $data['warranty_end'], $data['warranty_type'],
                $data['status'], $data['notes'] ?: null]);
            $id = (int)$pdo->lastInsertId();
            auditLog('itsm.devices', 'customer_devices', $id, 'create');
            setFlashMessage('Cihaz envantere eklendi.', 'success');
        }
        redirect(ITSM_URL . 'device.php?id=' . $id);
    }
}

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-pc-display me-2"></i><?= e($pageTitle) ?></h1>
        <p class="text-muted mb-0">Seri no ve garanti bilgileri servis formlarında otomatik kullanılır.</p>
    </div>
    <a href="<?= ITSM_URL ?>devices.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Envanter</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-hdd-stack me-2"></i>Cihaz Bilgileri</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label">Müşteri <span class="text-danger">*</span></label>
                        <select name="customer_id" class="form-select" required>
                            <option value="">Müşteri seçin...</option>
                            <?php foreach ($customers as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)$device['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(getCustomerDisplayName($c)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Cihaz Tipi</label>
                        <select name="device_type" class="form-select">
                            <?php foreach (itsmDeviceTypes() as $key => $label): ?>
                            <option value="<?= $key ?>" <?= $device['device_type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Marka</label>
                        <input type="text" name="brand" class="form-control" value="<?= e($device['brand']) ?>" placeholder="HP, Dell, APC...">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Model</label>
                        <input type="text" name="model" class="form-control" value="<?= e($device['model']) ?>" placeholder="ProLiant DL380">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Seri No</label>
                        <input type="text" name="serial_no" class="form-control" value="<?= e($device['serial_no']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Demirbaş / Etiket No</label>
                        <input type="text" name="asset_tag" class="form-control" value="<?= e($device['asset_tag']) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label">Lokasyon</label>
                        <input type="text" name="location" class="form-control" value="<?= e($device['location']) ?>" placeholder="Merkez / 2. kat sunucu odası">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Durum</label>
                        <select name="status" class="form-select">
                            <?php foreach (itsmDeviceStatuses() as $key => $label): ?>
                            <option value="<?= $key ?>" <?= $device['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Notlar</label>
                        <textarea name="notes" class="form-control" rows="3"><?= e($device['notes']) ?></textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-shield-check me-2"></i>Garanti</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Garanti Tipi</label>
                    <select name="warranty_type" class="form-select">
                        <?php foreach (itsmWarrantyTypes() as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $device['warranty_type'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Garanti Başlangıç</label>
                    <input type="date" name="warranty_start" class="form-control" value="<?= e($device['warranty_start'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Garanti Bitiş</label>
                    <input type="date" name="warranty_end" class="form-control" value="<?= e($device['warranty_end'] ?? '') ?>">
                    <div class="form-text">Bitişe 30 gün kala envanterde uyarı olarak görünür.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Satın Alma Tarihi</label>
                    <input type="date" name="purchase_date" class="form-control" value="<?= e($device['purchase_date'] ?? '') ?>">
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> Kaydet</button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
