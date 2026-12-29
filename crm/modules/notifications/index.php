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

// Delete all notifications
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_all'])) {
    try {
        $pdo->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable $e) {
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

// Bulk delete selected
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete']) && !empty($_POST['selected_ids']) && is_array($_POST['selected_ids'])) {
    $ids = array_filter(array_map('intval', $_POST['selected_ids']));
    if (!empty($ids)) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ? AND id IN ({$placeholders})")->execute(array_merge([$userId], $ids));
        } catch (Throwable $e) {
        }
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

// Mark single as read (stay on the list; use 'Kayda git' to open the record)
if (isset($_GET['read']) && ctype_digit((string)$_GET['read'])) {
    try {
        $pdo->prepare('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ?')->execute([(int)$_GET['read'], $userId]);
    } catch (Throwable $e) {
    }
    $goto = (string)($_GET['goto'] ?? '');
    if ($goto !== '' && (str_starts_with($goto, BASE_URL) || str_starts_with($goto, '/'))) {
        header('Location: ' . $goto);
        exit;
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

// Acknowledge (handled) a notification
if (isset($_GET['ack']) && ctype_digit((string)$_GET['ack'])) {
    if (function_exists('acknowledgeNotification')) {
        acknowledgeNotification($pdo, (int)$_GET['ack'], $userId);
    } else {
        try {
            $pdo->prepare('UPDATE notifications SET acknowledged_at = NOW() WHERE id = ? AND user_id = ? AND acknowledged_at IS NULL')->execute([(int)$_GET['ack'], $userId]);
        } catch (Throwable $e) {
        }
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

// Mark single as unread
if (isset($_GET['unread']) && ctype_digit((string)$_GET['unread'])) {
    try {
        $pdo->prepare('UPDATE notifications SET is_read = 0, read_at = NULL WHERE id = ? AND user_id = ?')->execute([(int)$_GET['unread'], $userId]);
    } catch (Throwable $e) {
    }
    header('Location: ' . BASE_URL . 'modules/notifications/index.php');
    exit;
}

$filter = $_GET['filter'] ?? 'all';
if (!in_array($filter, ['all', 'unread'], true)) {
    $filter = 'all';
}
$eventFilter = trim((string)($_GET['event'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 25;
$offset = ($page - 1) * $perPage;

$pageTitle = 'Bildirimler';
require_once __DIR__ . '/../../includes/header.php';

$rows = [];
$total = 0;
try {
    $where = 'user_id = ?';
    $params = [$userId];
    if ($filter === 'unread') {
        $where .= ' AND (is_read = 0 OR is_read IS NULL)';
    }
    if ($eventFilter !== '') {
        $where .= ' AND event = ?';
        $params[] = $eventFilter;
    }
    if ($q !== '') {
        $where .= ' AND (title LIKE ? OR body LIKE ? OR event LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    $cst = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$where}");
    $cst->execute($params);
    $total = (int)$cst->fetchColumn();
    $st = $pdo->prepare("SELECT * FROM notifications WHERE {$where} ORDER BY created_at DESC LIMIT {$perPage} OFFSET {$offset}");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $rows = [];
}
$totalPages = max(1, (int)ceil($total / $perPage));
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <h1 class="h4 mb-0"><i class="bi bi-bell me-2"></i>Bildirimler</h1>
        <div class="d-flex gap-2 flex-wrap">
            <a href="<?= BASE_URL ?>modules/notifications/preferences.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Tercihler</a>
            <form method="get" class="d-flex gap-1 m-0">
                <input type="hidden" name="filter" value="<?= e($filter) ?>">
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Ara..." style="width:160px">
                <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
            </form>
            <div class="btn-group btn-group-sm">
                <a href="<?= BASE_URL ?>modules/notifications/index.php?filter=all<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="btn btn-outline-secondary <?= $filter === 'all' ? 'active' : '' ?>">Tümü</a>
                <a href="<?= BASE_URL ?>modules/notifications/index.php?filter=unread<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="btn btn-outline-secondary <?= $filter === 'unread' ? 'active' : '' ?>">Okunmamış</a>
            </div>
            <form method="get" class="d-flex gap-1 m-0">
                <input type="hidden" name="filter" value="<?= e($filter) ?>">
                <select name="event" class="form-select form-select-sm" style="width:140px" onchange="this.form.submit()">
                    <option value="">Tüm türler</option>
                    <?php
                    $evStmt = $pdo->prepare('SELECT DISTINCT event FROM notifications WHERE user_id = ? ORDER BY event');
                    $evStmt->execute([$userId]);
                    foreach ($evStmt->fetchAll(PDO::FETCH_COLUMN) as $ev): ?>
                        <option value="<?= e($ev) ?>" <?= $eventFilter === $ev ? 'selected' : '' ?>><?= e($ev) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <form method="post" class="m-0">
                <button type="submit" name="mark_all_read" value="1" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-check2-all me-1"></i>Tümünü okundu işaretle
                </button>
            </form>
            <form method="post" class="m-0" onsubmit="return confirm('Tüm bildirimler silinecek. Emin misiniz?');">
                <button type="submit" name="delete_all" value="1" class="btn btn-sm btn-outline-danger">
                    <i class="bi bi-trash me-1"></i>Tümünü sil
                </button>
            </form>
        </div>
    </div>

    <?php if (empty($rows)): ?>
        <div class="alert alert-info">Henüz bildirim yok.</div>
    <?php else: ?>
        <div class="list-group">
            <?php foreach ($rows as $n): ?>
                <?php $url = notificationUrl((string)$n['event'], (string)($n['related_type'] ?? ''), (int)($n['related_id'] ?? 0)); ?>
                <div class="list-group-item <?= empty($n['is_read']) ? 'fw-bold' : '' ?>">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span><?= e((string)$n['title']) ?></span>
                            <small class="text-muted ms-2"><?= e((string)$n['created_at']) ?></small>
                            <?php if ($url !== ''): ?>
                                <small class="d-block mt-1"><a href="<?= BASE_URL ?>modules/notifications/index.php?read=<?= (int)$n['id'] ?>&goto=<?= urlencode($url) ?>" class="text-decoration-none"><i class="bi bi-box-arrow-up-right me-1"></i>Kayda git</a></small>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex gap-1">
                            <?php if (empty($n['is_read'])): ?>
                                <a href="<?= BASE_URL ?>modules/notifications/index.php?read=<?= (int)$n['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Okundu işaretle"><i class="bi bi-check2"></i></a>
                            <?php else: ?>
                                <a href="<?= BASE_URL ?>modules/notifications/index.php?unread=<?= (int)$n['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Okunmadı işaretle"><i class="bi bi-circle"></i></a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if (!empty($n['body'])): ?>
                        <small class="text-muted d-block mt-1"><?= e((string)$n['body']) ?></small>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="mt-3">
                <ul class="pagination pagination-sm">
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= BASE_URL ?>modules/notifications/index.php?filter=<?= e($filter) ?>&page=<?= $p ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>