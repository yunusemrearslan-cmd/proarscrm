<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ev = (string)($_POST['event'] ?? '');
    if ($ev !== '') {
        try {
            $pdo->prepare('DELETE FROM notification_templates WHERE event = ?')->execute([$ev]);
        } catch (Throwable $e) {
        }
    }
    header('Location: ' . BASE_URL . 'modules/admin/notification_templates.php?reset=1');
    exit;
}

$rows = [];
try {
    $stmt = $pdo->query('SELECT event, subject, body FROM notification_templates ORDER BY event');
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$pageTitle = 'Bildirim Şablonları (Özel)';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-file-earmark-text me-2"></i>Bildirim Şablonları (Özel)</h1>
    <?php if (isset($_GET['reset'])): ?>
        <div class="alert alert-success">Varsayılana sıfırlandı.</div>
    <?php endif; ?>
    <p class="text-muted small">Aşağıdaki özel şablonlar varsayılanın (kod içi) yerine kullanılır. Sıfırlamak varsayılan şablonu geri getirir.</p>

    <?php if (empty($rows)): ?>
        <div class="alert alert-info">Özel şablon yok. Tüm olaylar varsayılan şablonu kullanır.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle">
                <thead>
                    <tr>
                        <th>Olay</th>
                        <th>Konu</th>
                        <th>Gövde</th>
                        <th class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><code><?= e($r['event']) ?></code></td>
                            <td><?= e($r['subject']) ?></td>
                            <td class="small text-muted"><?= e(mb_substr((string)$r['body'], 0, 80)) ?></td>
                            <td class="text-end">
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="event" value="<?= e($r['event']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Varsayılana sıfırla</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>