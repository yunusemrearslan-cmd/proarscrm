<?php
/** Proars CRM - Aktivite Modülü Giriş Sayfası
 * Aktivite listesini gösterir ve detay sayfasına yönlendirme sağlar
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));

$total = (int)$pdo->query("SELECT COUNT(*) FROM activities WHERE deleted_at IS NULL")->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// LIMIT/OFFSET are integers built from validated values, not user strings.
$stmt = $pdo->query("
    SELECT a.id, a.activity_type, a.title, a.due_date, a.status,
           a.created_at, a.completed_at,
           u.full_name as user_name
    FROM activities a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.deleted_at IS NULL
    ORDER BY a.due_date ASC, a.id ASC
    LIMIT $perPage OFFSET $offset
");
$activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

$completionStats = $pdo->query("
    SELECT COUNT(*) AS completed_count,
           COALESCE(SUM(CASE WHEN due_date IS NOT NULL THEN 1 ELSE 0 END), 0) AS due_count,
           COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(completed_at) <= due_date THEN 1 ELSE 0 END), 0) AS on_time_count
    FROM activities
    WHERE deleted_at IS NULL
      AND status = 'completed'
      AND completed_at IS NOT NULL
")->fetch(PDO::FETCH_ASSOC);

$completedCount = (int)($completionStats['completed_count'] ?? 0);
$dueCount = (int)($completionStats['due_count'] ?? 0);
$onTimeCount = (int)($completionStats['on_time_count'] ?? 0);
$onTimePct = $dueCount > 0 ? (int)round($onTimeCount / $dueCount * 100) : null;

function formatActivityDuration(?string $start, ?string $end): string
{
    if (!$start || !$end) {
        return '—';
    }

    $seconds = strtotime($end) - strtotime($start);
    if ($seconds < 0) {
        return '—';
    }

    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        return $days . ' gün ' . $hours . ' saat';
    }
    if ($hours > 0) {
        return $hours . ' saat ' . $minutes . ' dk';
    }
    return max(1, $minutes) . ' dk';
}
?>

<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Aktiviteler</title>
    <style>
        body {font-family: Arial, sans-serif; margin: 2rem;}
        table {width: 100%; border-collapse: collapse; margin-top: 1rem;}
        th, td {padding: 0.5rem; text-align: left; border-bottom: 1px solid #ddd;}
        .status-pending {color: #856404;}
        .status-completed {color: #155724;}
        .status-cancelled {color: #721c25;}
        .btn {display: inline-block; padding: 0.5rem 1rem; background: #007bff; color: white; text-decoration: none; border-radius: 4px; margin-right: 0.5rem;}
        .btn-secondary {background: #6c757d;}
        .pager {display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; font-size: 0.95rem;}
        .pager a {color: #007bff; text-decoration: none;}
        .summary {margin: 0.5rem 0 1rem; color: #555;}
    </style>
</head>
<body>

<h1>Aktivite Listesi</h1>

<p class="summary">
    <?php if ($onTimePct !== null): ?>
        Zamanında tamamlama: <strong>%<?= $onTimePct ?></strong>
        <span>(<?= $onTimeCount ?>/<?= $dueCount ?> · teslim tarihi olan)</span>
    <?php else: ?>
        Zamanında tamamlama için henüz tamamlanma kaydı yok.
    <?php endif; ?>
</p>

<table>
    <thead>
        <tr>
            <th>Başlık</th>
            <th>Tip</th>
            <th>Sorumlu</th>
            <th>Due Date</th>
            <th>Durum</th>
            <th>Süre</th>
            <th>Detay</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($activities as $act): ?>
        <tr>
            <td><?= htmlspecialchars($act['title'] ?? '') ?></td>
            <td><?= htmlspecialchars($act['activity_type'] ?? '') ?></td>
            <td><?= htmlspecialchars($act['user_name'] ?? '') ?></td>
            <td><?= $act['due_date'] ? date('d.m.Y', strtotime($act['due_date'])) : '—' ?></td>
            <td>
                <span class="status-<?= $act['status'] ?>">
                    <?= $act['status'] ?>
                </span>
            </td>
            <td><?= htmlspecialchars(formatActivityDuration($act['created_at'] ?? null, $act['completed_at'] ?? null)) ?></td>
            <td>
                <a href="<?= BASE_URL . 'modules/activities/detail.php?id=' . $act['id'] ?>" class="btn">Detay</a>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<?php if ($totalPages > 1): ?>
<nav class="pager">
    <span>Sayfa <?= $page ?> / <?= $totalPages ?> · <?= $total ?> aktivite</span>
    <span>
        <?php if ($page > 1): ?>
            <a href="<?= BASE_URL ?>modules/activities/index.php?page=<?= $page - 1 ?>">← Önceki</a>
        <?php endif; ?>
        <?php if ($page < $totalPages): ?>
            <a href="<?= BASE_URL ?>modules/activities/index.php?page=<?= $page + 1 ?>">Sonraki →</a>
        <?php endif; ?>
    </span>
</nav>
<?php endif; ?>

<p><a href="<?= BASE_URL . 'modules/activities/form.php' ?>">Yeni Aktivite</a></p>

</body>
</html>