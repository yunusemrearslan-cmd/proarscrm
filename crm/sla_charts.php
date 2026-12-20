<?php
/**
 * Proars CRM - SLA Compliance Charts
 *
 * Charts showing SLA compliance by team, category, and time period
 * with trend reports on breach causes.
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
if (!canAccessModule('itsm.reports', 'view') && !canAccessModule('crm.reports', 'view')) {
    http_response_code(403);
    exit('Yetkisiz erişim.');
}

$period = in_array($_GET['period'] ?? '', ['7d', '30d', '90d'], true) ? $_GET['period'] : '30d';
$periodDays = $period === '7d' ? 7 : ($period === '90d' ? 90 : 30);
$startDate = date('Y-m-d H:i:s', strtotime("-{$periodDays} days"));

$pdo = getDBConnection();

$byTeam = $pdo->prepare("
    SELECT COALESCE(u.full_name, 'Atanmadı') AS team, COUNT(*) AS total,
           SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
           SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t LEFT JOIN users u ON u.id = t.assigned_user_id
    WHERE t.created_at >= ? GROUP BY t.assigned_user_id ORDER BY breached DESC");
$byTeam->execute([$startDate]);
$teamData = $byTeam->fetchAll(PDO::FETCH_ASSOC);

$byCategory = $pdo->prepare("
    SELECT COALESCE(tc.name, 'Kategorisiz') AS category, COUNT(*) AS total,
           SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
           SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t LEFT JOIN ticket_categories tc ON tc.id = t.category_id
    WHERE t.created_at >= ? GROUP BY t.category_id ORDER BY breached DESC");
$byCategory->execute([$startDate]);
$categoryData = $byCategory->fetchAll(PDO::FETCH_ASSOC);

$byPriority = $pdo->prepare("
    SELECT t.priority, COUNT(*) AS total,
           SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached,
           SUM(CASE WHEN t.sla_breached = 0 THEN 1 ELSE 0 END) AS compliant
    FROM tickets t WHERE t.created_at >= ? GROUP BY t.priority
    ORDER BY FIELD(t.priority, 'critical', 'high', 'normal', 'low')");
$byPriority->execute([$startDate]);
$priorityData = $byPriority->fetchAll(PDO::FETCH_ASSOC);

$trend = $pdo->prepare("
    SELECT DATE(t.created_at) AS date, COUNT(*) AS total,
           SUM(CASE WHEN t.sla_breached = 1 THEN 1 ELSE 0 END) AS breached
    FROM tickets t WHERE t.created_at >= ? GROUP BY DATE(t.created_at) ORDER BY date ASC");
$trend->execute([$startDate]);
$trendData = $trend->fetchAll(PDO::FETCH_ASSOC);

$breachCauses = $pdo->prepare("
    SELECT COALESCE(te.message, 'Bilinmeyen') AS cause, COUNT(*) AS count
    FROM ticket_events te JOIN tickets t ON t.id = te.ticket_id
    WHERE t.sla_breached = 1 AND t.created_at >= ? AND te.type IN ('note', 'status')
    GROUP BY te.message ORDER BY count DESC LIMIT 10");
$breachCauses->execute([$startDate]);
$causeData = $breachCauses->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SLA Compliance Charts · Proars CRM</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <style>
        body { background: #f4f6fb; }
        .chart-card { border: 1px solid #e5eaf3; box-shadow: 0 1px 2px rgba(15,23,42,.04); }
        .chart-container { position: relative; height: 300px; width: 100%; }
    </style>
</head>
<body>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-graph-up me-2"></i>SLA Compliance Charts</h1>
            <div class="text-muted small">Periyot: <?= htmlspecialchars($period) ?></div>
        </div>
        <div class="btn-group">
            <a href="?period=7d" class="btn btn-sm <?= $period === '7d' ? 'btn-primary' : 'btn-outline-primary' ?>">7 Gün</a>
            <a href="?period=30d" class="btn btn-sm <?= $period === '30d' ? 'btn-primary' : 'btn-outline-primary' ?>">30 Gün</a>
            <a href="?period=90d" class="btn btn-sm <?= $period === '90d' ? 'btn-primary' : 'btn-outline-primary' ?>">90 Gün</a>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <!-- By Team -->
        <div class="col-lg-4">
            <div class="card chart-card">
                <div class="card-header"><i class="bi bi-people me-2"></i>Ekip Bazında SLA</div>
                <div class="card-body">
                    <div class="chart-container">
                        <canvas id="teamChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- By Category -->
        <div class="col-lg-4">
            <div class="card chart-card">
                <div class="card-header"><i class="bi bi-folder me-2"></i>Kategori Bazında SLA</div>
                <div class="card-body">
                    <div class="chart-container">
                        <canvas id="categoryChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- By Priority -->
        <div class="col-lg-4">
            <div class="card chart-card">
                <div class="card-header"><i class="bi bi-exclamation-triangle me-2"></i>Öncelik Bazında SLA</div>
                <div class="card-body">
                    <div class="chart-container">
                        <canvas id="priorityChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Trend chart -->
    <div class="row g-3 mb-4">
        <div class="col-lg-8">
            <div class="card chart-card">
                <div class="card-header"><i class="bi bi-graph-up me-2"></i>Günlük SLA Trend</div>
                <div class="card-body">
                    <div class="chart-container" style="height: 350px;">
                        <canvas id="trendChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Breach causes -->
        <div class="col-lg-4">
            <div class="card chart-card">
                <div class="card-header"><i class="bi bi-exclamation-circle me-2"></i>İhlal Nedenleri (En Sık 10)</div>
                <div class="card-body">
                    <div class="chart-container">
                        <canvas id="causesChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Data table -->
    <div class="card chart-card">
        <div class="card-header"><i class="bi bi-table me-2"></i>Detaylı Veri</div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Grup</th>
                            <th class="text-end">Toplam</th>
                            <th class="text-end">Uyumlu</th>
                            <th class="text-end">İhlal</th>
                            <th class="text-end">Uyum %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($teamData as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['team'] ?? '') ?></td>
                                <td class="text-end"><?= (int)($row['total'] ?? 0) ?></td>
                                <td class="text-end text-success"><?= (int)($row['compliant'] ?? 0) ?></td>
                                <td class="text-end text-danger"><?= (int)($row['breached'] ?? 0) ?></td>
                                <td class="text-end">
                                    <?php $compliance = ($row['total'] ?? 0) > 0 ? round(($row['compliant'] ?? 0) / ($row['total'] ?? 1) * 100, 1) : 0; ?>
                                    <span class="badge <?= $compliance >= 90 ? 'bg-success' : ($compliance >= 70 ? 'bg-warning' : 'bg-danger') ?>"><?= $compliance ?>%</span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
// Chart.js default colors
const colors = {
    compliant: 'rgba(34, 197, 94, 0.8)',
    breached: 'rgba(239, 68, 68, 0.8)',
    total: 'rgba(59, 130, 246, 0.8)',
};

// Team chart
const teamLabels = <?= json_encode(array_column($teamData, 'team')) ?>;
const teamCompliant = <?= json_encode(array_column($teamData, 'compliant')) ?>;
const teamBreached = <?= json_encode(array_column($teamData, 'breached')) ?>;

new Chart(document.getElementById('teamChart'), {
    type: 'bar',
    data: {
        labels: teamLabels,
        datasets: [
            { label: 'Uyumlu', data: teamCompliant, backgroundColor: colors.compliant },
            { label: 'İhlal', data: teamBreached, backgroundColor: colors.breached }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } },
        scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true } }
    }
});

// Category chart
const catLabels = <?= json_encode(array_column($categoryData, 'category')) ?>;
const catCompliant = <?= json_encode(array_column($categoryData, 'compliant')) ?>;
const catBreached = <?= json_encode(array_column($categoryData, 'breached')) ?>;

new Chart(document.getElementById('categoryChart'), {
    type: 'doughnut',
    data: {
        labels: catLabels,
        datasets: [{
            data: <?= json_encode(array_map(function($r) { return (int)($r['total'] ?? 0); }, $categoryData)) ?>,
            backgroundColor: ['#3b82f6', '#22c55e', '#ef4444', '#f59e0b', '#8b5cf6', '#06b6d4', '#ec4899']
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } }
    }
});

// Priority chart
const priorityLabels = <?= json_encode(array_column($priorityData, 'priority')) ?>;
const priorityTotal = <?= json_encode(array_column($priorityData, 'total')) ?>;
const priorityBreached = <?= json_encode(array_column($priorityData, 'breached')) ?>;

new Chart(document.getElementById('priorityChart'), {
    type: 'bar',
    data: {
        labels: priorityLabels,
        datasets: [
            { label: 'Toplam', data: priorityTotal, backgroundColor: colors.total },
            { label: 'İhlal', data: priorityBreached, backgroundColor: colors.breached }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } },
        scales: { beginAtZero: true }
    }
});

// Trend chart
const trendDates = <?= json_encode(array_column($trendData, 'date')) ?>;
const trendTotal = <?= json_encode(array_column($trendData, 'total')) ?>;
const trendBreached = <?= json_encode(array_column($trendData, 'breached')) ?>;

new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
        labels: trendDates,
        datasets: [
            { label: 'Toplam Ticket', data: trendTotal, borderColor: colors.total, backgroundColor: 'rgba(59,130,246,0.1)', fill: true },
            { label: 'SLA İhlal', data: trendBreached, borderColor: colors.breached, backgroundColor: 'rgba(239,68,68,0.1)', fill: true }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } },
        scales: { beginAtZero: true }
    }
});

// Causes chart
const causeLabels = <?= json_encode(array_column($causeData, 'cause')) ?>;
const causeCounts = <?= json_encode(array_column($causeData, 'count')) ?>;

new Chart(document.getElementById('causesChart'), {
    type: 'bar',
    data: {
        labels: causeLabels,
        datasets: [{
            label: 'İhlal Sayısı',
            data: causeCounts,
            backgroundColor: colors.breached
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: 'y',
        plugins: { legend: { display: false } },
        scales: { beginAtZero: true }
    }
});
</script>
</body>
</html>