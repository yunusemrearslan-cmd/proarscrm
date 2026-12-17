<?php
/** -----------------------------------------------------------
 * Proars CRM - Servis Formu
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

// ------- CSRF token -------------------------------------------------
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="utf-8">
<title>Servis Formu</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head>
<body>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-tools me-2"></i>Servis Formu</h1>
    </div>
</div>

<form method="POST" action="<?= BASE_URL ?>modules/service/save.php" class="card shadow-sm">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="service_form">

    <div class="card-body">
        <div class="row g-3">

            <!-- Form No -->
            <div class="col-md-4">
                <label class="form-label">Form No</label>
                <input type="text" name="form_no" class="form-control" required>
            </div>

            <!-- Type -->
            <div class="col-md-4">
                <label class="form-label">Tip</label>
                <select name="type" class="form-select">
                    <option value="onsite">Acil Servis (On-site)</option>
                    <option value="remote">Uzak Destek</option>
                    <option value="workshop">Atölye Servisi</option>
                </select>
            </div>

            <!-- Ticket -->
            <div class="col-md-4">
                <label class="form-label">İlişkilı Ticket</label>
                <select name="ticket_id" class="form-select">
                    <option value="">Seçiniz</option>
                    <?php
                    // Tickets listesi
                    $pdo = getDBConnection();
                    $tickets = $pdo->query('SELECT id, ticket_no, subject FROM tickets WHERE status IN (\'assigned\', \'in_progress\', \'waiting_customer\') ORDER BY created_at DESC')->fetchAll();
                    foreach ($tickets as $t) {
                        echo '<option value="' . $t['id'] . '">' . e($t['ticket_no']) . ' - ' . e($t['subject']) . '</option>';
                    }
                    ?>
                </select>
            </div>

            <!-- Customer -->
            <div class="col-md-4">
                <label class="form-label">Müşteri</label>
                <select name="customer_id" class="form-select">
                    <option value="">Seçiniz</option>
                    <?php
                    $custs = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name")->fetchAll();
                    foreach ($custs as $c) {
                        echo '<option value="' . $c['id'] . '">' . e(getCustomerDisplayName($c)) . '</option>';
                    }
                    ?>
                </select>
            </div>

            <!-- Device -->
            <div class="col-md-4">
                <label class="form-label">Cihaz</label>
                <select name="device_id" class="form-select">
                    <option value="">Seçiniz</option>
                    <?php
                    // Devices from customer_devices or similar
                    $devices = $pdo->query("SELECT id, brand, model, serial_no FROM customer_devices WHERE customer_id = " . (int)($_POST['customer_id'] ?? 0) . " ORDER BY model")->fetchAll();
                    foreach ($devices as $d) {
                        $label = trim(((string)($d['brand'] ?? '')) . ' ' . ((string)($d['model'] ?? '')) . ' - ' . ((string)($d['serial_no'] ?? '')));
                        echo '<option value="' . (int)$d['id'] . '">' . e($label) . '</option>';
                    }
                    ?>
                </select>
            </div>

            <!-- Reported Issue -->
            <div class="col-md-8">
                <label class="form-label"> Raporlanan Arıza</label>
                <textarea name="reported_issue" class="form-control" rows="3"></textarea>
            </div>

            <!-- Diagnosis -->
            <div class="col-md-8">
                <label class="form-label">Tanı</label>
                <textarea name="diagnosis" class="form-control" rows="3"></textarea>
            </div>

            <!-- Work Done -->
            <div class="col-md-8">
                <label class="form-label">Yapılan Çalışma</label>
                <textarea name="work_done" class="form-control" rows="3"></textarea>
            </div>

            <!-- Parts Used (JSON) -->
            <div class="col-12">
                <label class="form-label">Kullanılan Parçalar</label>
                <p class="text-muted small">
                    <!-- Product-linked parts selected via product picker -->
                    <br>
                    Parça seçtikten quantity girin. Stok miktarı otomatik azaltılır.
                </p>
<input type="hidden" name="parts_used" id="partsUsedJson" value="[]">
                    <small class="text-muted d-block mt-1">
                        Parça seçtikten quantity girin. Stok miktarı otomika azaltılır.
                    </small>
                </textarea>
            </div>

            <!-- Labor -->
            <div class="col-md-4">
                <label class="form-label">İş Saati</label>
                <input type="number" step="0.5" name="labor_hours" class="form-control" value="0">
            </div>
            <div class="col-md-4">
                <label class="form-label">Saatlik Ücret</label>
                <input type="number" step="0.01" name="labor_rate" class="form-control" value="0">
            </div>

            <!-- Warranty -->
            <div class="col-md-4">
                <label class="form-label">Garanti</label>
                <select name="is_warranty" class="form-select">
                    <option value="0">Hayır</option>
                    <option value="1">Evet</option>
                </select>
            </div>

            <!-- Status -->
            <div class="col-md-4">
                <label class="form-label">Status</label>
                <select name="status" class="form-select">
                    <option value="draft">Taslak</option>
                    <option value="pending_pending">Beklemede Onay</option>
                    <option value="approved">Onaylandı</option>
                    <option value="invoiced">Fatura Çıkarıldı</option>
                </select>
            </div>

            <!-- Currency -->
            <div class="col-md-4">
                <label class="form-label">Para Birimi</label>
                <select name="currency" class="form-select">
                    <option value="TRY">TRY</option>
                    <option value="USD">USD</option>
                    <option value="EUR">EUR</option>
                </select>
            </div>

            <!-- Submit -->
            <div class="col-12">
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> Kaydet</button>
            </div>
        </div>
    </div>
</form>

<?php include INCLUDES_PATH . 'footer.php'; ?></body></html>"