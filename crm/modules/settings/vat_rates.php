<?php
/**
 * Proars CRM - KDV Oranları Yönetimi
 */
$pageTitle = 'KDV Oranları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();

// Silme işlemi (yalnızca POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/vat_rates.php');
    }
    $id = (int) $_POST['delete_id'];
    $stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM products WHERE vat_rate_id = ?");
    $stmt->execute([$id]);
    if ($stmt->fetch()['cnt'] > 0) {
        setFlashMessage('Bu KDV oranı ürünlerde kullanılıyor, silinemez.', 'danger');
    } else {
        $stmt = $pdo->prepare("DELETE FROM vat_rates WHERE id = ?");
        $stmt->execute([$id]);
        setFlashMessage('KDV oranı silindi.', 'success');
    }
    redirect(BASE_URL . 'modules/settings/vat_rates.php');
}

// Ekleme / Güncelleme
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/vat_rates.php');
    }

    $name = trim($_POST['name'] ?? '');
    $rate = floatval($_POST['rate'] ?? 0);
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $sort_order = intval($_POST['sort_order'] ?? 0);
    $edit_id = intval($_POST['edit_id'] ?? 0);

    if (empty($name)) {
        setFlashMessage('KDV adı gereklidir.', 'danger');
    } else {
        if ($edit_id > 0) {
            $stmt = $pdo->prepare("UPDATE vat_rates SET name = ?, rate = ?, is_active = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$name, $rate, $is_active, $sort_order, $edit_id]);
            setFlashMessage('KDV oranı güncellendi.', 'success');
        } else {
            $stmt = $pdo->prepare("INSERT INTO vat_rates (name, rate, is_active, sort_order) VALUES (?, ?, ?, ?)");
            $stmt->execute([$name, $rate, $is_active, $sort_order]);
            setFlashMessage('Yeni KDV oranı eklendi.', 'success');
        }
    }
    redirect(BASE_URL . 'modules/settings/vat_rates.php');
}

$vatRates = $pdo->query("SELECT * FROM vat_rates ORDER BY sort_order ASC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-percent me-2"></i>KDV Oranları</h1>
        <div class="page-subtitle">Tekliflerde ve ürünlerde kullanılacak KDV oranlarını yönetin</div>
    </div>
    <button class="btn btn-app" data-bs-toggle="modal" data-bs-target="#vatModal" onclick="resetVatForm()">
        <i class="bi bi-plus-lg me-1"></i> Yeni KDV Oranı
    </button>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($vatRates)): ?>
            <div class="text-center text-muted py-4">Kayıt bulunamadı</div>
        <?php else: ?>
            <ul class="list-clean">
                <?php foreach ($vatRates as $vat): ?>
                <li class="list-row">
                    <span class="avatar-soft"><i class="bi bi-percent"></i></span>
                    <div class="list-main">
                        <div class="list-title"><strong><?= e($vat['name']) ?></strong> <span class="chip">%<?= number_format($vat['rate'], 2) ?></span></div>
                        <div class="list-meta">Sıra: <?= (int)$vat['sort_order'] ?></div>
                    </div>
                    <?php if ($vat['is_active']): ?>
                        <span class="chip" style="background:#ecfdf5;color:#047857;border-color:rgba(5,150,105,0.16);">Aktif</span>
                    <?php else: ?>
                        <span class="chip muted">Pasif</span>
                    <?php endif; ?>
                    <div class="btn-group btn-group-sm ms-auto">
                        <button class="btn btn-outline-secondary" title="Düzenle" onclick="editVat(<?= htmlspecialchars(json_encode($vat)) ?>)">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu KDV oranını silmek istediğinize emin misiniz?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="delete_id" value="<?= $vat['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="vatModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="edit_id" id="editId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title" id="vatModalTitle"><i class="bi bi-plus-lg me-2"></i>Yeni KDV Oranı</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Ad <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="name" id="vatName" required placeholder="Örn: KDV %20">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Oran (%) <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" name="rate" id="vatRate" step="0.01" min="0" max="100" required placeholder="20">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Sıra No</label>
                        <input type="number" class="form-control" name="sort_order" id="vatSort" value="0">
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="is_active" id="vatActive" checked>
                        <label class="form-check-label" for="vatActive">Aktif</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-app">Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$pageScripts = <<<'JS'
<script>
function editVat(vat) {
    document.getElementById('editId').value = vat.id;
    document.getElementById('vatName').value = vat.name;
    document.getElementById('vatRate').value = vat.rate;
    document.getElementById('vatSort').value = vat.sort_order;
    document.getElementById('vatActive').checked = vat.is_active == 1;
    document.getElementById('vatModalTitle').innerHTML = '<i class="bi bi-pencil me-2"></i>KDV Oranı Düzenle';
    new bootstrap.Modal(document.getElementById('vatModal')).show();
}
function resetVatForm() {
    document.getElementById('editId').value = 0;
    document.getElementById('vatName').value = '';
    document.getElementById('vatRate').value = '';
    document.getElementById('vatSort').value = 0;
    document.getElementById('vatActive').checked = true;
    document.getElementById('vatModalTitle').innerHTML = '<i class="bi bi-plus-lg me-2"></i>Yeni KDV Oranı';
}
</script>
JS;

require_once INCLUDES_PATH . 'footer.php';
?>
