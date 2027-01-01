<?php
/**
 * Proars CRM - E-posta Senkron Sağlığı Paneli
 * Hesap bazlı başarı/başarısızlık oranları, son senkronizasyon zamanı ve
 * kaydedilemeyen UID'leri gösterir; bozuk IMAP hesaplarını öne çıkarır.
 */
$pageTitle = 'E-posta Senkron Sağlığı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!isManagerOrOwner()) {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();
$days = (int)($_GET['days'] ?? 7);
if (!in_array($days, [1, 7, 30], true)) {
    $days = 7;
}

$accounts = [];
try {
    $accounts = $pdo->query('SELECT id, name, host, username, is_active, last_checked_at, last_status, error_count, last_uid, uidvalidity, sync_interval_minutes FROM mail_accounts ORDER BY is_active DESC, name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    error_log('[email_sync_health] accounts read failed: ' . $e->getMessage());
}

$rates = [];
$ratesAvailable = true;
try {
    $rateStmt = $pdo->prepare(
        'SELECT account_id, COUNT(*) AS total, '
        . 'SUM(CASE WHEN ok = 1 THEN 1 ELSE 0 END) AS successes, '
        . 'SUM(CASE WHEN ok = 0 THEN 1 ELSE 0 END) AS failures, '
        . 'MAX(created_at) AS last_run '
        . 'FROM mail_sync_runs WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY) '
        . 'GROUP BY account_id'
    );
    $rateStmt->execute();
    foreach ($rateStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rates[(int)$row['account_id']] = $row;
    }
} catch (Throwable $e) {
    $ratesAvailable = false;
    error_log('[email_sync_health] rates read failed: ' . $e->getMessage());
}

$topFailuresByAccount = [];
$allTopFailures = [];

$failureRows = [];
// Read new table first; also read legacy table for rows not backfilled yet.
try {
    $rows = $pdo->query(
        "SELECT f.account_id, a.name AS account_name, f.folder, f.imap_uid, f.attempts, f.last_error, f.last_failed_at AS updated_at
         FROM mail_sync_uid_failures f
         LEFT JOIN mail_accounts a ON a.id = f.account_id
         ORDER BY f.last_failed_at DESC, f.attempts DESC
         LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $row) {
        $failureRows[] = $row;
    }
} catch (Throwable $e) {
    // New table may not exist yet.
}
try {
    $legacyRows = $pdo->query(
        "SELECT r.account_id, a.name AS account_name, r.folder, r.imap_uid, r.attempts, r.last_error, r.updated_at
         FROM mail_sync_retries r
         LEFT JOIN mail_accounts a ON a.id = r.account_id
         ORDER BY r.updated_at DESC, r.attempts DESC
         LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $seen = [];
    foreach ($failureRows as $row) {
        $seen[(int)$row['account_id'] . '|' . (string)$row['folder'] . '|' . (int)$row['imap_uid']] = true;
    }
    foreach ($legacyRows as $row) {
        $key = (int)$row['account_id'] . '|' . (string)$row['folder'] . '|' . (int)$row['imap_uid'];
        if (isset($seen[$key])) {
            continue; // already shown from new table
        }
        $failureRows[] = $row;
    }
} catch (Throwable $e) {
    // Legacy table may not exist.
}

usort($failureRows, static function (array $a, array $b): int {
    $ta = strtotime((string)($a['updated_at'] ?? '')) ?: 0;
    $tb = strtotime((string)($b['updated_at'] ?? '')) ?: 0;
    if ($ta !== $tb) {
        return $tb <=> $ta;
    }
    return ((int)($b['attempts'] ?? 0)) <=> ((int)($a['attempts'] ?? 0));
});
$failureRows = array_slice($failureRows, 0, 100);

foreach ($failureRows as $failRow) {
    $aid = (int)($failRow['account_id'] ?? 0);
    $topFailuresByAccount[$aid][] = $failRow;
    $allTopFailures[] = $failRow;
}

$accountRows = [];
$activeCount = 0;
$brokenCount = 0;
$totalRuns = 0;
$totalSuccess = 0;
foreach ($accounts as $acc) {
    $aid = (int)$acc['id'];
    $isActive = (int)($acc['is_active'] ?? 0) === 1;
    if ($isActive) {
        $activeCount++;
    }
    $rate = $rates[$aid] ?? null;
    $total = $rate ? (int)$rate['total'] : 0;
    $success = $rate ? (int)$rate['successes'] : 0;
    $failure = $rate ? (int)$rate['failures'] : 0;
    $successRate = $total > 0 ? round(($success / $total) * 100, 1) : null;
    $failureRate = $total > 0 ? round(($failure / $total) * 100, 1) : null;
    $totalRuns += $total;
    $totalSuccess += $success;

    $lastStatus = trim((string)($acc['last_status'] ?? ''));
    $hasError = str_starts_with($lastStatus, 'Hata:');
    $errCount = (int)($acc['error_count'] ?? 0);
    $isBroken = $isActive && (
        $hasError
        || $errCount >= 3
        || ($total >= 2 && $successRate !== null && $successRate < 50.0)
    );
    $isStale = false;
    $lastCheckedRaw = (string)($acc['last_checked_at'] ?? '');
    if ($isActive && $lastCheckedRaw !== '') {
        $interval = max(5, (int)($acc['sync_interval_minutes'] ?? 5));
        $lastTs = strtotime($lastCheckedRaw);
        if ($lastTs !== false && (time() - $lastTs) > max(1800, $interval * 60 * 6)) {
            $isStale = true;
        }
    }
    if ($isBroken) {
        $brokenCount++;
    }

    $accountRows[] = [
        'account' => $acc,
        'is_active' => $isActive,
        'total' => $total,
        'success' => $success,
        'failure' => $failure,
        'success_rate' => $successRate,
        'failure_rate' => $failureRate,
        'last_run' => $rate['last_run'] ?? null,
        'last_status' => $lastStatus,
        'has_error' => $hasError,
        'error_count' => $errCount,
        'is_broken' => $isBroken,
        'is_stale' => $isStale,
        'top_failures' => $topFailuresByAccount[$aid] ?? [],
    ];
}

$overallRate = $totalRuns > 0 ? round(($totalSuccess / $totalRuns) * 100, 1) : null;

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-envelope-pulse me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Hesap bazlı IMAP senkron başarı oranları, son senkron zamanı ve hata veren UID'ler</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <div class="btn-group btn-group-sm" role="group" aria-label="Dönem">
            <a class="btn btn-<?= $days === 1 ? 'primary' : 'outline-secondary' ?>" href="?days=1">Son 1 gün</a>
            <a class="btn btn-<?= $days === 7 ? 'primary' : 'outline-secondary' ?>" href="?days=7">Son 7 gün</a>
            <a class="btn btn-<?= $days === 30 ? 'primary' : 'outline-secondary' ?>" href="?days=30">Son 30 gün</a>
        </div>
        <a href="<?= BASE_URL ?>modules/admin/jobs.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-list-task me-1"></i> Zamanlanmış İşler
        </a>
    </div>
</div>

<?php if (!$ratesAvailable): ?>
<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle me-1"></i>
    Senkron geçmişi tablosu henüz yok. Oranlar için <code>migrate_182_mail_sync_runs.sql</code> migration'ını uygulayın.
</div>
<?php endif; ?>

<div class="row g-2 mb-3">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Aktif hesap</div>
            <div class="h4 mb-0"><?= (int)$activeCount ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Bozuk / dikkat</div>
            <div class="h4 mb-0 <?= $brokenCount > 0 ? 'text-danger' : 'text-success' ?>"><?= (int)$brokenCount ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Son <?= (int)$days ?> gün koşu</div>
            <div class="h4 mb-0"><?= (int)$totalRuns ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Genel başarı oranı</div>
            <div class="h4 mb-0 <?= $overallRate !== null && $overallRate < 80 ? 'text-warning' : 'text-success' ?>">
                <?= $overallRate !== null ? e((string)$overallRate) . '%' : '—' ?>
            </div>
        </div></div>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-envelope-at me-2"></i>Hesap Bazlı Senkron Sağlığı</span>
        <span class="small text-muted">Oranlar son <?= (int)$days ?> günün koşularından hesaplanır</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 table-mobile-cards">
            <thead class="table-light">
                <tr>
                    <th>Hesap</th>
                    <th>Durum</th>
                    <th>Başarı oranı</th>
                    <th>Başarısızlık oranı</th>
                    <th>Son senkronizasyon</th>
                    <th>Son durum / hata</th>
                    <th>En çok hata veren UID'ler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($accountRows)): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">Tanımlı e-posta hesabı yok.</td></tr>
                <?php endif; ?>
                <?php foreach ($accountRows as $row): ?>
                    <?php
                    $acc = $row['account'];
                    $aid = (int)$acc['id'];
                    $lastChecked = !empty($acc['last_checked_at']) ? date('d.m.Y H:i:s', strtotime((string)$acc['last_checked_at'])) : '—';
                    ?>
                    <tr class="<?= $row['is_broken'] ? 'table-danger' : ($row['is_stale'] ? 'table-warning' : '') ?>">
                        <td class="fw-semibold" data-label="Hesap">
                            <div><?= e($acc['name'] ?? '') ?></div>
                            <div class="small text-muted"><?= e($acc['host'] ?? '') ?><?= !empty($acc['username']) ? ' · ' . e($acc['username']) : '' ?></div>
                            <?php if (!$row['is_active']): ?>
                                <span class="badge bg-secondary mt-1">pasif</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Durum">
                            <?php if (!$row['is_active']): ?>
                                <span class="badge bg-secondary">Pasif</span>
                            <?php elseif ($row['is_broken']): ?>
                                <span class="badge bg-danger"><i class="bi bi-x-octagon me-1"></i>Bozuk</span>
                            <?php elseif ($row['is_stale']): ?>
                                <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Gecikmiş</span>
                            <?php elseif ($row['total'] > 0): ?>
                                <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Sağlıklı</span>
                            <?php else: ?>
                                <span class="badge bg-light text-dark border">Veri yok</span>
                            <?php endif; ?>
                            <?php if ((int)$row['error_count'] > 0): ?>
                                <div class="small text-danger mt-1">Üst üste <?= (int)$row['error_count'] ?> hata</div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Başarı oranı">
                            <?php if ($row['success_rate'] !== null): ?>
                                <div class="fw-semibold <?= $row['success_rate'] < 80 ? 'text-danger' : 'text-success' ?>"><?= e((string)$row['success_rate']) ?>%</div>
                                <div class="small text-muted"><?= (int)$row['success'] ?> / <?= (int)$row['total'] ?> koşu</div>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Başarısızlık oranı">
                            <?php if ($row['failure_rate'] !== null): ?>
                                <div class="fw-semibold <?= $row['failure_rate'] > 0 ? 'text-danger' : 'text-success' ?>"><?= e((string)$row['failure_rate']) ?>%</div>
                                <div class="small text-muted"><?= (int)$row['failure'] ?> başarısız</div>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-nowrap" data-label="Son senkronizasyon"><?= e($lastChecked) ?></td>
                        <td class="small" data-label="Son durum / hata" style="max-width: 340px;">
                            <?php if ($row['last_status'] === ''): ?>
                                <span class="text-muted">—</span>
                            <?php else: ?>
                                <div class="<?= $row['has_error'] ? 'text-danger' : 'text-success' ?>">
                                    <?= e(mb_substr($row['last_status'], 0, 200)) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="small" data-label="Hata veren UID'ler" style="max-width: 360px;">
                            <?php if (empty($row['top_failures'])): ?>
                                <span class="text-muted">—</span>
                            <?php else: ?>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($row['top_failures'] as $fail): ?>
                                        <li class="mb-1">
                                            <span class="badge bg-danger-subtle text-danger">UID <?= (int)$fail['imap_uid'] ?></span>
                                            <span class="text-muted"><?= e((string)$fail['folder']) ?> · <?= (int)$fail['attempts'] ?> deneme</span>
                                            <?php if ((int)($fail['attempts'] ?? 0) >= 3): ?><span class="badge bg-warning text-dark ms-1">atlandı</span><?php endif; ?>
                                            <?php if (!empty($fail['last_error'])): ?>
                                                <div class="text-danger text-truncate" title="<?= e((string)$fail['last_error']) ?>"><?= e(mb_substr((string)$fail['last_error'], 0, 100)) ?></div>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-muted">
        Başarı/başarısızlık oranları <code>mail_sync_runs</code> tablosundan alınır.
        Kırmızı satırlar bozuk veya sürekli hata veren hesapları gösterir.
    </div>
</div>

<?php if (!empty($allTopFailures)): ?>
<div class="card shadow-sm">
    <div class="card-header">
        <i class="bi bi-exclamation-triangle me-2"></i>En Çok Hata Veren UID'ler
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Hesap</th>
                    <th>Klasör</th>
                    <th>UID</th>
                    <th>Deneme</th>
                    <th>Son hata</th>
                    <th>Son deneme</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allTopFailures as $fail): ?>
                <tr>
                    <td><?= e($fail['account_name'] ?: ('#' . (int)$fail['account_id'])) ?></td>
                    <td><?= e((string)$fail['folder']) ?></td>
                    <td><span class="badge bg-danger-subtle text-danger">UID <?= (int)$fail['imap_uid'] ?></span></td>
                    <td><?= (int)$fail['attempts'] ?></td>
                    <td class="small text-danger" style="max-width: 420px;"><?= e(mb_substr((string)($fail['last_error'] ?? ''), 0, 180)) ?></td>
                    <td class="small text-nowrap"><?= !empty($fail['updated_at']) ? e(date('d.m.Y H:i', strtotime((string)$fail['updated_at']))) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
