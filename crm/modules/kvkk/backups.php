<?php
/**
 * Proars CRM - Veritabanı yedekleri
 *
 * Yedekler storage/backups altında tutulur; indirme yalnızca bu sayfa
 * üzerinden ve oturum açmış kullanıcı için yapılır (doğrudan URL yok).
 */
$pageTitle = 'Yedekler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'kvkk.php';

$pdo = getDBConnection();
$canManage = canAccessModule('crm.kvkk', 'manage');
$retentionDays = kvkkRetentionDays($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $note = trim((string)($_POST['note'] ?? ''));
        $result = kvkkCreateBackup($pdo, $note !== '' ? mb_substr($note, 0, 255) : null);

        if ($result['ok']) {
            auditLog('crm.kvkk', 'backups', (int)$result['id'], 'create', ['filename' => $result['filename']]);
            $removed = kvkkApplyRetention($pdo);
            setFlashMessage($result['message'] . ($removed > 0 ? ' (' . $removed . ' eski yedek saklama süresi nedeniyle silindi.)' : ''), 'success');
        } else {
            setFlashMessage($result['message'], 'danger');
        }
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT filename FROM backups WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $filename = $stmt->fetchColumn();

        if ($filename === false) {
            setFlashMessage('Yedek bulunamadı.', 'danger');
        } elseif (kvkkDeleteBackup($pdo, $id)) {
            auditLog('crm.kvkk', 'backups', $id, 'delete', null, ['filename' => $filename]);
            setFlashMessage('Yedek silindi.', 'success');
        } else {
            setFlashMessage('Yedek silinemedi.', 'danger');
        }
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }

    if ($action === 'retention') {
        $removed = kvkkApplyRetention($pdo);
        setFlashMessage($removed > 0 ? $removed . ' yedek saklama süresi nedeniyle silindi.' : 'Silinecek eski yedek yok.', 'success');
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }

    setFlashMessage('İşlem uygulanamadı.', 'danger');
    redirect(BASE_URL . 'modules/kvkk/backups.php');
}

// İndirme: oturum + yetki kontrolü bu dosyada yapılır, dosya yolu dışarı verilmez.
if (($_GET['download'] ?? '') !== '') {
    if (!$canManage) {
        setFlashMessage('Yedek indirmek için yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }
    $id = (int)$_GET['download'];
    $path = kvkkBackupPath($pdo, $id);

    if ($path === null) {
        setFlashMessage('Yedek dosyası bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/backups.php');
    }

    auditLog('crm.kvkk', 'backups', $id, 'download');
    $filename = basename($path);
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

$backups = $pdo->query('SELECT b.*, u.full_name FROM backups b LEFT JOIN users u ON u.id = b.created_by ORDER BY b.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
$binary = kvkkMysqldumpBinary();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-hdd me-2"></i>Yedekler</h1>
        <p class="text-muted mb-0">Saklama süresi <?= (int)$retentionDays ?> gün · klasör: storage/backups (HTTP erişimine kapalı)</p>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>KVKK</a>
        <?php if ($canManage): ?>
            <form method="POST" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="retention">
                <button class="btn btn-outline-secondary" title="Saklama süresini uygula"><i class="bi bi-clock-history me-1"></i>Eski yedekleri sil</button>
            </form>
            <form method="POST" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create">
                <button class="btn btn-app"><i class="bi bi-download me-1"></i>Yedek al</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($binary === null): ?>
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle me-1"></i>
        <strong>mysqldump bulunamadı.</strong> Yedek alabilmek için MySQL istemci araçlarının kurulu ve yolu tanımlı olmalıdır
        (<code>C:/xampp/mysql/bin/mysqldump.exe</code>, <code>/usr/bin/mysqldump</code>).
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$backups): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-hdd display-5 d-block mb-2 opacity-50"></i>
                Henüz yedek alınmadı.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Dosya</th>
                            <th>Tarih</th>
                            <th class="text-end">Boyut</th>
                            <th>Durum</th>
                            <th>Silinme</th>
                            <th class="text-end">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($backups as $row): ?>
                        <?php
                        $isFile = kvkkBackupPath($pdo, (int)$row['id']) !== null;
                        $expiresIn = (int)kvkkDaysLeft(date('Y-m-d', strtotime($row['created_at'] . ' +' . $retentionDays . ' days')));
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold small text-break"><?= e($row['filename']) ?></div>
                                <?php if ($row['note']): ?><small class="text-muted"><?= e($row['note']) ?></small><?php endif; ?>
                                <?php if ($row['checksum_sha256']): ?>
                                    <div class="small text-muted font-monospace" title="SHA-256"><?= e(substr($row['checksum_sha256'], 0, 16)) ?>…</div>
                                <?php endif; ?>
                            </td>
                            <td class="small text-nowrap">
                                <?= formatDate($row['created_at'], 'd.m.Y H:i') ?>
                                <?php if ($row['full_name']): ?><div class="text-muted"><?= e($row['full_name']) ?></div><?php endif; ?>
                            </td>
                            <td class="text-end small text-nowrap"><?= number_format((int)$row['size_bytes'] / 1024, 0, ',', '.') ?> KB</td>
                            <td>
                                <?php if ($row['status'] === 'success'): ?>
                                    <span class="badge bg-success">Başarılı</span>
                                    <?php if (!$isFile): ?><span class="badge bg-warning text-dark">Dosya yok</span><?php endif; ?>
                                <?php else: ?>
                                    <span class="badge bg-danger">Hatalı</span>
                                    <?php if ($row['error_message']): ?>
                                        <div class="small text-danger text-break" style="max-width:260px;"><?= e($row['error_message']) ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="small text-nowrap <?= $expiresIn <= 0 ? 'text-danger' : 'text-muted' ?>">
                                <?php if ($row['status'] === 'success'): ?>
                                    <?= $expiresIn > 0 ? $expiresIn . ' gün sonra' : 'süresi doldu' ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($isFile): ?>
                                    <a href="backups.php?download=<?= (int)$row['id'] ?>" class="btn btn-sm btn-outline-secondary" title="İndir"><i class="bi bi-download"></i></a>
                                <?php endif; ?>
                                <?php if ($canManage): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Yedek dosyası kalıcı olarak silinsin mi?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <div class="card-footer small text-muted">
        Yedekler veritabanı parolası kullanılarak <code>mysqldump --single-transaction</code> ile alınır; parola komut satırında görünmez.
        Geri yükleme, güvenlik nedeniyle bu ekrandan yapılmaz — indirilen dosya <code>mysql</code> istemcisiyle elle geri yüklenir.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
