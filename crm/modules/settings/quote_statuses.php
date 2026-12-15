<?php
/**
 * Proars CRM - Teklif Durumları Yönetimi
 */
$pageTitle = 'Teklif Durumları';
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
        redirect(BASE_URL . 'modules/settings/quote_statuses.php');
    }
    $id = (int) $_POST['delete_id'];
    
    // Status kodunu al
    $stmt = $pdo->prepare("SELECT code FROM quote_statuses WHERE id = ?");
    $stmt->execute([$id]);
    $statusRow = $stmt->fetch();
    
    if ($statusRow) {
        $code = $statusRow['code'];
        // Tekliflerde kullanılıyor mu kontrolü
        $stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quotes WHERE status = ?");
        $stmt->execute([$code]);
        if ($stmt->fetch()['cnt'] > 0) {
            setFlashMessage('Bu durum tekliflerde kullanılıyor, silinemez.', 'danger');
        } else {
            $stmt = $pdo->prepare("DELETE FROM quote_statuses WHERE id = ?");
            $stmt->execute([$id]);
            setFlashMessage('Teklif durumu silindi.', 'success');
        }
    }
    redirect(BASE_URL . 'modules/settings/quote_statuses.php');
}

// Ekleme / Güncelleme
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/quote_statuses.php');
    }

    $label = trim($_POST['label'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $badge = trim($_POST['badge'] ?? 'secondary');
    $icon = trim($_POST['icon'] ?? 'bi-circle');
    $sort_order = intval($_POST['sort_order'] ?? 0);
    $edit_id = intval($_POST['edit_id'] ?? 0);

    // Kodu küçük harfe çevirip boşlukları temizle (eğer yeni ekleniyorsa)
    if (empty($code)) {
        $code = strtolower(str_replace(' ', '_', $label));
    } else {
        $code = strtolower(str_replace(' ', '_', $code));
    }

    if (empty($label)) {
        setFlashMessage('Durum adı gereklidir.', 'danger');
    } else {
        try {
            if ($edit_id > 0) {
                // Mevcut kaydı düzenle
                $stmt = $pdo->prepare("UPDATE quote_statuses SET label = ?, badge = ?, icon = ?, sort_order = ? WHERE id = ?");
                $stmt->execute([$label, $badge, $icon, $sort_order, $edit_id]);
                setFlashMessage('Durum güncellendi.', 'success');
            } else {
                // Yeni kayıt ekle
                $stmt = $pdo->prepare("INSERT INTO quote_statuses (code, label, badge, icon, sort_order) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$code, $label, $badge, $icon, $sort_order]);
                setFlashMessage('Yeni durum eklendi.', 'success');
            }
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                 setFlashMessage('Bu kısa kod zaten kullanılıyor.', 'danger');
            } else {
                 setFlashMessage('Veritabanı hatası.', 'danger');
            }
        }
    }
    redirect(BASE_URL . 'modules/settings/quote_statuses.php');
}

$statuses = $pdo->query("SELECT * FROM quote_statuses ORDER BY sort_order ASC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-tags me-2"></i>Teklif Durumları</h1>
        <div class="page-subtitle">Tekliflerde kullanılan durum seçeneklerini yönetin</div>
    </div>
    <button type="button" class="btn btn-app" data-bs-toggle="modal" data-bs-target="#statusModal">
        <i class="bi bi-plus-lg me-1"></i> Yeni Durum
    </button>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-app mb-0">
                <thead>
                    <tr>
                        <th>Sıra</th>
                        <th>Kısa Kod</th>
                        <th>Ad / Görünüm</th>
                        <th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($statuses)): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">Kayıt bulunamadı</td></tr>
                    <?php else: ?>
                        <?php foreach ($statuses as $st): ?>
                        <tr>
                            <td><?= $st['sort_order'] ?></td>
                            <td><span class="text-muted"><?= e($st['code']) ?></span></td>
                            <td>
                                <span class="badge bg-<?= e($st['badge']) ?> px-2 py-1 fs-6">
                                    <i class="bi <?= e($st['icon']) ?> me-1"></i> <?= e($st['label']) ?>
                                </span>
                            </td>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-outline-primary" 
                                        data-bs-toggle="modal" 
                                        data-bs-target="#statusModal"
                                        data-status='<?= htmlspecialchars(json_encode($st), ENT_QUOTES, 'UTF-8') ?>'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu durumu silmek istediğinize emin misiniz? (Kullanımdaysa silinmeyecektir)')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="delete_id" value="<?= $st['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Durum Modal -->
<div class="modal fade" id="statusModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="" method="post">
                <?= csrfField() ?>
                <input type="hidden" name="edit_id" id="edit_id" value="0">
                
                <div class="modal-header">
                    <h5 class="modal-title" id="modalTitle">Yeni Durum</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Durum Adı</label>
                        <input type="text" class="form-control" name="label" id="label" required>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Kısa Kod</label>
                        <input type="text" class="form-control" name="code" id="code" placeholder="Otomatik oluşturulur" pattern="[a-zA-Z0-9_-]+">
                        <small class="text-muted">Boş bırakılırsa Durum Adı'ndan oluşturulur. Mevcut kayıtta kod değiştirilemez.</small>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Renk (Badge)</label>
                                <select class="form-select" name="badge" id="badge">
                                    <option value="primary">Mavi (primary)</option>
                                    <option value="secondary">Gri (secondary)</option>
                                    <option value="success">Yeşil (success)</option>
                                    <option value="danger">Kırmızı (danger)</option>
                                    <option value="warning">Sarı (warning)</option>
                                    <option value="info">Açık Mavi (info)</option>
                                    <option value="dark">Siyah (dark)</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">İkon (Bootstrap Icon)</label>
                                <input type="text" class="form-control" name="icon" id="icon" placeholder="bi-circle" value="bi-circle">
                                <small class="text-muted"><a href="https://icons.getbootstrap.com/" target="_blank">İkonlar</a></small>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Sıra Numarası</label>
                        <input type="number" class="form-control" name="sort_order" id="sort_order" value="0">
                    </div>
                </div>
                
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-app">Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var statusModal = document.getElementById('statusModal');
    if (statusModal) {
        statusModal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            var statusData = button.getAttribute('data-status');
            
            if (statusData) {
                // Edit mode
                try {
                    var data = JSON.parse(statusData);
                    document.getElementById('edit_id').value = data.id || '0';
                    document.getElementById('label').value = data.label || '';
                    document.getElementById('code').value = data.code || '';
                    document.getElementById('code').readOnly = true;
                    document.getElementById('badge').value = data.badge || 'secondary';
                    document.getElementById('icon').value = data.icon || 'bi-circle';
                    document.getElementById('sort_order').value = data.sort_order || '0';
                    document.getElementById('modalTitle').textContent = 'Durumu Düzenle';
                } catch (e) {
                    console.error("JSON parse error", e);
                }
            } else {
                // New mode
                document.getElementById('edit_id').value = '0';
                document.getElementById('label').value = '';
                document.getElementById('code').value = '';
                document.getElementById('code').readOnly = false;
                document.getElementById('badge').value = 'secondary';
                document.getElementById('icon').value = 'bi-circle';
                document.getElementById('sort_order').value = '0';
                document.getElementById('modalTitle').textContent = 'Yeni Durum';
            }
        });
    }
});
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
