<?php
/**
 * Proars CRM - Ekip Yönetimi
 */
$pageTitle = 'Ekip';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();
$users = $pdo->query("SELECT u.*, d.name AS department_name, m.full_name AS manager_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    LEFT JOIN users m ON m.id = u.manager_id
    ORDER BY u.is_active DESC, u.full_name ASC")->fetchAll();

$totalUsers = count($users);
$adminCount = 0;
$activeCount = 0;
foreach ($users as $u) {
    if ($u['role'] === 'admin') $adminCount++;
    if ($u['is_active']) $activeCount++;
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-people-fill"></i>Ekip Yönetimi</h1>
        <div class="page-subtitle">Sisteme erişim yetkisi olan kullanıcıları yönetin</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <span class="chip"><i class="bi bi-people"></i> <?= $totalUsers ?> kişi</span>
        <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Kullanıcı</a>
    </div>
</div>

<!-- Ekip Özeti -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); margin-bottom: 1.25rem;">
    <div class="kpi-card" style="padding: 0.95rem 1rem;">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-people"></i></span>
        </div>
        <div class="kpi-label">Toplam Kullanıcı</div>
        <div class="kpi-value" style="font-size:1.5rem;"><?= $totalUsers ?></div>
    </div>
    <div class="kpi-card" style="padding: 0.95rem 1rem;">
        <div class="kpi-top">
            <span class="kpi-icon is-green"><i class="bi bi-person-check"></i></span>
        </div>
        <div class="kpi-label">Aktif Hesap</div>
        <div class="kpi-value" style="font-size:1.5rem;"><?= $activeCount ?></div>
    </div>
    <div class="kpi-card" style="padding: 0.95rem 1rem;">
        <div class="kpi-top">
            <span class="kpi-icon is-violet"><i class="bi bi-shield-lock"></i></span>
        </div>
        <div class="kpi-label">Yönetici</div>
        <div class="kpi-value" style="font-size:1.5rem;"><?= $adminCount ?></div>
    </div>
</div>

<!-- Ekip Kartları -->
<div class="team-grid">
    <?php foreach ($users as $u):
        $initial = mb_strtoupper(mb_substr($u['full_name'], 0, 1, 'UTF-8'), 'UTF-8');
        $isMe = ((int)$u['id'] === (int)$_SESSION['user_id']);
    ?>
    <div class="team-card">
        <div class="d-flex align-items-start gap-3">
            <div class="team-avatar <?= $u['is_active'] ? '' : 'is-muted' ?>"><?= e($initial) ?></div>
            <div class="flex-grow-1 min-w-0">
                <div class="d-flex align-items-center gap-1">
                    <div class="fw-semibold text-truncate" title="<?= e($u['full_name']) ?>" style="font-size:0.95rem;">
                        <?= e($u['full_name']) ?>
                    </div>
                    <?php if ($isMe): ?><span class="chip muted" style="font-size:0.62rem;">siz</span><?php endif; ?>
                </div>
                <div class="text-muted text-truncate" style="font-size:0.78rem;">@<?= e($u['username']) ?></div>
            </div>
            <?php if (!$u['is_active']): ?>
                <span class="badge bg-danger badge-status">Pasif</span>
            <?php endif; ?>
        </div>

        <div class="team-meta">
            <div class="team-meta-row">
                <i class="bi bi-envelope"></i>
                <span class="text-truncate" title="<?= e($u['email']) ?>"><?= e($u['email']) ?></span>
            </div>
            <div class="team-meta-row">
                <i class="bi bi-diagram-3"></i>
                <span><?= e($u['department_name'] ?? 'Departman yok') ?></span>
            </div>
            <div class="team-meta-row">
                <i class="bi bi-person-badge"></i>
                <span><?= e($u['manager_name'] ?? 'Yönetici yok') ?></span>
            </div>
            <div class="team-meta-row">
                <i class="bi bi-clock-history"></i>
                <span><?= $u['last_login'] ? 'Son giriş ' . formatDate($u['last_login'], 'd.m.Y H:i') : 'Henüz giriş yapmadı' ?></span>
            </div>
        </div>

        <div class="team-actions">
            <span class="badge bg-<?= $u['role'] === 'admin' ? 'primary' : ($u['role'] === 'manager' ? 'info' : 'secondary') ?> badge-status">
                <i class="bi <?= $u['role'] === 'admin' ? 'bi-shield-check' : ($u['role'] === 'manager' ? 'bi-person-badge' : 'bi-person') ?> me-1"></i><?= $u['role'] === 'admin' ? 'Yönetici' : ($u['role'] === 'manager' ? 'İşletme Yöneticisi' : 'Kullanıcı') ?>
            </span>
            <div class="ms-auto d-flex gap-1">
                <?php if (!empty($u['email']) && $u['is_active']): ?>
                <form method="POST" action="send_reset.php" class="d-inline"
                      onsubmit="return confirm('<?= e($u['full_name']) ?> için şifre sıfırlama bağlantısı e-posta ile gönderilsin mi?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="Sıfırlama bağlantısı gönder">
                        <i class="bi bi-envelope-paper"></i>
                    </button>
                </form>
                <?php endif; ?>
                <a href="form.php?id=<?= $u['id'] ?>" class="btn btn-sm btn-outline-app" title="Düzenle">
                    <i class="bi bi-pencil"></i>
                </a>
                <?php if (!$isMe): ?>
                <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('<?= e($u['full_name']) ?> kullanıcısını silmek istediğinize emin misiniz?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <a href="form.php" class="team-card team-card-add text-decoration-none">
        <span class="team-add-icon"><i class="bi bi-person-plus"></i></span>
        <div class="fw-semibold" style="font-size:0.92rem;">Yeni Kullanıcı Ekle</div>
        <div class="team-add-sub">Ekibe yeni bir hesap tanımlayın</div>
    </a>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
