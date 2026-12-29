<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

// Load dead-letter items
$deadCount = 0;
$items = [];
try {
    $deadCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE status = 'dead'")->fetchColumn();
    $stmt = $pdo->query("SELECT id, event, last_error, created_at, related_id, attempts, max_attempts FROM notification_queue WHERE status = 'dead' ORDER BY created_at DESC LIMIT 20");
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    error_log('Dead-letter admin: ' . $e->getMessage());
}

// Handle CSRF validation for POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        header('Location: ' . BASE_URL . 'modules/admin/notification_dead_letter.php');
        exit;
    }
}

// Handle dismiss
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dismiss_id'])) {
    $did = (int)$_POST['dismiss_id'];
    if ($did > 0) {
        try {
            $pdo->prepare("DELETE FROM notification_queue WHERE id = ? AND status = 'dead'")->execute([$did]);
            echo '<div class="alert alert-success">Bildirim silindi.</div>';
        } catch (Throwable $e) {
            echo '<div class="alert alert-danger">Silme hatası: ' . htmlspecialchars($e->getMessage()) . '</div>';
        }
        // Reload items
        try {
            $stmt2 = $pdo->query("SELECT id, event, last_error, created_at, related_id, attempts, max_attempts FROM notification_queue WHERE status = 'dead' ORDER BY created_at DESC LIMIT 20");
            $items = $stmt2->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
        }
    }
}

    // Handle retry
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['retry_id'])) {
    $rid = (int)$_POST['retry_id'];
    if ($rid > 0) {
        $success = false;
        try {
            // Check if it's a transient error or we've exceeded max attempts
            $check = $pdo->prepare("SELECT last_error FROM notification_queue WHERE id = ? AND status = 'dead'");
            $check->execute([$rid]);
            $row = $check->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['last_error']) {
                $isTransient = function_exists('emailIsTransientSmtpError') && emailIsTransientSmtpError($row['last_error']);
                if (!$isTransient) {
                    // Permanent error - cannot retry, just inform
                    $error = 'Permanent error: ' . htmlspecialchars($row['last_error']) . '. Cannot retry automatically.';
                } else {
                    // Transient error - retry
                    $success = retryDeadLetter($pdo, $rid);
                    $error = $success ? 'Retried successfully' : 'Retry failed - max attempts exceeded';
                }
            } else {
                // No error - retry anyway
                $success = retryDeadLetter($pdo, $rid);
                $error = $success ? 'Retried successfully' : 'Retry failed';
            }
        } catch (Throwable $e) {
            $error = 'Retry error: ' . $e->getMessage();
        }
        if ($success) {
            echo '<div class="alert alert-success">'.$error.'</div>';
        } else {
            echo '<div class="alert alert-danger">'.$error.'</div>';
        }
        // Reload items
        try {
            $stmt2 = $pdo->query("SELECT id, event, last_error, created_at, related_id, attempts, max_attempts FROM notification_queue WHERE status = 'dead' ORDER BY created_at DESC LIMIT 20");
            $items = $stmt2->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
        }
    }
}

$pageTitle = 'Ölü Bildirimler (Dead-Letter)';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-exclamation-triangle me-2"></i>Ölü Bildirimler (Dead-Letter)</h1>
    
    <?php if ($deadCount > 0): ?>
        <p class="text-muted small">
            <strong><?= $deadCount ?></strong> bildirim dead-letter durumunda. Aşağıdakiler retry edilebilir değildir (permanent hatalar veya max attempts aşıldı).
        </p>
        
        <div class="table-responsive">
            <table class="table table-sm table-striped">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Olay</th>
                        <th>Tries</th>
                        <th>Max</th>
                        <th>Hata</th>
                        <th class="text-end">Eylem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $i => $item): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= htmlspecialchars((string)($item['event'] ?? '')) ?></td>
                            <td><?= (int)($item['attempts'] ?? 0) ?></td>
                            <td><?= (int)($item['max_attempts'] ?? 5) ?></td>
                            <td title="<?= htmlspecialchars((string)($item['last_error'] ?? '')) ?>" class="small"><?= strlen($item['last_error'] ?? '') > 40 ? substr(htmlspecialchars($item['last_error']), 0, 40) . '...' : htmlspecialchars($item['last_error'] ?? '') ?></td>
                            <td class="text-end">
                                <form method="post" style="display:inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="retry_id" value="<?= (int)($item['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary" onclick="return confirm('Bu bildirimi tekrar dene?')" title="Retry">Retry</button>
                                </form>
                                <form method="post" style="display:inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="dismiss_id" value="<?= (int)($item['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Bu bildirimi kalıcı olarak sil?')" title="Dismiss">Dismiss</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <p class="text-muted small mt-3">
            Not: Sadece transient (geçici) SMTP hataları tekrar denenebilir. Permanent hatalar (invalid address, blocked domain) retry edilemez.
        </p>
    <?php else: ?>
        <div class="alert alert-info">
            Ölü bildirim bulunamadı. Tüm bildirimler işlenmiş veya elenmiştir.
        </div>
    <?php endif; ?>
    
    <div class="mt-3">
        <a href="<?= BASE_URL ?>modules/admin/notification_preferences.php" class="btn btn-sm btn-outline-secondary">← Terbirim Tercihleri</a>
        <a href="<?= BASE_URL ?>modules/admin/" class="btn btn-sm btn-outline-secondary">← Yönetim Paneli</a>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
