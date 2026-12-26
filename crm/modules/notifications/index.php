<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

// Mark all as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read'])) {
    try {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable $e) {
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

// Mark single as read
if (isset($_GET['read']) && ctype_digit((string)$_GET['read'])) {
    try {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([(int)$_GET['read'], $userId]);
    } catch (Throwable $e) {
    }
    $redir = (string)($_GET['back'] ?? '');
    if ($redir !== '' && str_starts_with($redir, BASE_URL)) {
        header('Location: ' . $redir);
    } else {
        header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    }
    exit;
}

$pageTitle = 'Bildirimler';
require_once __DIR__ . '/../../includes/header.php';

$rows = [];
try {
    $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100');
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $rows = [];
}
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0"><i class="bi bi-bell me-2"></i>Bildirimler</h1>
        <div class="d-flex gap-2">
            <a href="<?= BASE_URL ?>modules/notifications/preferences.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Tercihler</a>
            <form method="post" class="m-0">
            <button type="submit" name="mark_all_read" value="1" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-check2-all me-1"></i>Tümünü okundu işaretle
            </button>
        </form>
        </div>
    </div>

    <?php if (empty($rows)): ?>
        <div class="alert alert-info">Henüz bildirim yok.</div>
    <?php else: ?>
        <div class="list-group">
            <?php foreach ($rows as $n): ?>
                <a href="<?= BASE_URL ?>modules/notifications/index.php?read=<?= (int)$n['id'] ?>&back=<?= urlencode(BASE_URL . 'modules/notifications/index.php') ?>"
                   class="list-group-item list-group-item-action <?= empty($n['is_read']) ? 'fw-bold' : '' ?>">
                    <div class="d-flex justify-content-between">
                        <span><?= e((string)$n['title']) ?></span>
                        <small class="text-muted"><?= e((string)$n['created_at']) ?></small>
                    </div>
                    <?php if (!empty($n['body'])): ?>
                        <small class="text-muted d-block mt-1"><?= e((string)$n['body']) ?></small>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>