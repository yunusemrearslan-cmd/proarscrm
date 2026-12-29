<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

// Gather stats
$stats = [];
try {
    $stats['total_notifications'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $stats['unread'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE is_read = 0 OR is_read IS NULL')->fetchColumn();
    $stats['read'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE is_read = 1')->fetchColumn();
    $stats['acknowledged'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE acknowledged_at IS NOT NULL')->fetchColumn();
    $stats['resolved'] = (int)$pdo->query('SELECT COUNT(*) FROM notifications WHERE resolved_at IS NOT NULL')->fetchColumn();
} catch (Throwable $e) {
    $stats = [];
}

// Queue stats
$qStats = [];
try {
    foreach (['queued', 'processing', 'sent', 'failed', 'dead'] as $s) {
        $qStats[$s] = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE status = '$s'")->fetchColumn();
    }
} catch (Throwable $e) {
    $qStats = [];
}

// Per-event counts
$eventCounts = [];
try {
    $st = $pdo->query('SELECT event, COUNT(*) as cnt FROM notifications GROUP BY event ORDER BY cnt DESC');
    $eventCounts = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $eventCounts = [];
}

// Daily trend (last 7 days)
$dailyTrend = [];
try {
    $st = $pdo->query("SELECT DATE(created_at) as d, COUNT(*) as cnt FROM notifications WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(created_at) ORDER BY d");
    $dailyTrend = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $dailyTrend = [];
}

// Channel success (mail_outbox)
$mailStats = [];
try {
    $mailStats['total'] = (int)$pdo->query('SELECT COUNT(*) FROM mail_outbox')->fetchColumn();
    $mailStats['sent'] = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'sent'")->fetchColumn();
    $mailStats['failed'] = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'")->fetchColumn();
} catch (Throwable $e) {
    $mailStats = [];
}

$pageTitle = 'Bildirim Analitik';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-bar-chart me-2"></i>Bildirim Analitik Panosu</h1>

    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h3 class="mb-0"><?= number_format($stats['total_notifications'] ?? 0) ?></h3>
                    <small class="text-muted">Toplam Bildirim</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h3 class="mb-0"><?= number_format($stats['unread'] ?? 0) ?></h3>
                    <small class="text-muted">Okunmamış</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h3 class="mb-0"><?= number_format($stats['acknowledged'] ?? 0) ?></h3>
                    <small class="text-muted">Onaylanmış</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h3 class="mb-0"><?= number_format($stats['resolved'] ?? 0) ?></h3>
                    <small class="text-muted">Çözülmüş</small>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><strong>Kuyruk Durumu</strong></div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tbody>
                            <?php foreach ($qStats as $s => $c): ?>
                                <tr><td><?= e($s) ?></td><td class="text-end"><?= number_format($c) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><strong>E-posta Teslimat</strong></div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tbody>
                            <?php foreach ($mailStats as $s => $c): ?>
                                <tr><td><?= e($s) ?></td><td class="text-end"><?= number_format($c) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><strong>Olay Bazlı Dağılım</strong></div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Olay</th><th class="text-end">Adet</th></tr></thead>
                        <tbody>
                            <?php foreach ($eventCounts as $ec): ?>
                                <tr><td><?= e($ec['event']) ?></td><td class="text-end"><?= number_format($ec['cnt']) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><strong>Son 7 Gün Trendi</strong></div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Tarih</th><th class="text-end">Adet</th></tr></thead>
                        <tbody>
                            <?php foreach ($dailyTrend as $dt): ?>
                                <tr><td><?= e($dt['d']) ?></td><td class="text-end"><?= number_format($dt['cnt']) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
