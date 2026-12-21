<?php
/**
 * Admin dashboard: Top search terms and result rates
 * Proars CRM
 */
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/includes/auth_check.php';

// Check admin permission
if (!canAccessModule('crm.admin', 'admin')) {
    die('Erişim yetkisi yok.');
}

$pdo = getDBConnection();

// Get top search terms with result rates
$topSearchesStmt = $pdo->prepare(
    'SELECT search_query, result_count, execution_time_ms, COUNT(*) as search_count,
     SUM(result_count) as total_results, AVG(execution_time_ms) as avg_time
     FROM search_log
     GROUP BY search_query
     ORDER BY search_count DESC
     LIMIT 20'
);
$topSearchesStmt->execute();
$topSearches = $topSearchesStmt->fetchAll(PDO::FETCH_ASSOC);

// Get total searches and success rate
$totalStmt = $pdo->prepare('SELECT COUNT(*) as total FROM search_log');
$totalStmt->execute();
$total = $totalStmt->fetch()['total'];

$resultsStmt = $pdo->prepare('SELECT SUM(result_count) as total_results FROM search_log');
$resultsStmt->execute();
$totalResults = $resultsStmt->fetch()['total_results'];

$successRate = $total > 0 ? round(($totalResults / $total) * 100) : 0;

// Get recent searches
$recentStmt = $pdo->prepare('SELECT search_query, created_at FROM search_log ORDER BY created_at DESC LIMIT 10');
$recentStmt->execute();
$recentSearches = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <h1><i class="bi bi-bar-chart me-2"></i>Arama Istatistikleri</h1>
</div>

<div class="row mb-4">
    <div class="col-md-6">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Top 20 Arama Terimi</h5>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Sıra</th>
                                <th>Arama Terimi</th>
                                <th>Arama Sayısı</th>
                                <th>Toplam Sonuç</th>
                                <th>Avg Süre (ms)</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($topSearches as $i => $row): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td><?= htmlspecialchars($row['search_query']) ?></td>
                                <td><?= $row['search_count'] ?></td>
                                <td><?= $row['total_results'] ?></td>
                                <td><?= number_format($row['avg_time'] ?? 0) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Genel İstatistikler</h5>
                <ul class="list-group list-group-flush">
                    <li class="list-group-item"><strong>Toplam Arama:</strong> <?= $total ?></li>
                    <li class="list-group-item"><strong>Toplam Sonuç:</strong> <?= $totalResults ?></li>
                    <li class="list-group-item"><strong>Başarı Oranı:</strong> <?= $successRate ?>%</li>
                    <li class="list-group-item"><strong>Ortalama Sorgu Süresi:</strong> <?= number_format($total > 0 ? $totalResults / $total * 100 : 0) ?>%</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body py-3">
                <h5 class="card-title">En Son 10 Arama</h5>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Tarih</th>
                                <th>Arama Terimi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_reverse($recentSearches) as $row): ?>
                            <tr>
                                <td><?= formatDate($row['created_at'], 'd.m.Y H:i') ?></td>
                                <td><?= htmlspecialchars($row['search_query']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>