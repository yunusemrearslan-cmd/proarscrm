<?php
/**
 * Proars CRM - Zamanlanmış İşler Sağlık Paneli
 * Hatırlatma, SLA yükseltme, mail çekme, yedekleme ve diğer arka plan
 * görevlerinin son çalışma zamanını, süresini, ardışık hata sayısını ve
 * yönetici uyarı durumunu gösterir.
 */
$pageTitle = 'Zamanlanmış İşler Sağlığı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!isManagerOrOwner()) {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

require_once INCLUDES_PATH . 'job_status.php';

$jobs = jobStatusAll();
$coreKeys = jobStatusCoreKeys();
$alertThreshold = jobStatusAlertThreshold();
$now = time();
$healthMeta = [
    'healthy' => ['success', 'Sağlıklı', 'bi-check-circle-fill'],
    'warning' => ['warning text-dark', 'Uyarı', 'bi-exclamation-triangle-fill'],
    'error'   => ['danger', 'Hata', 'bi-x-octagon-fill'],
    'stale'   => ['warning text-dark', 'Gecikmiş', 'bi-hourglass-split'],
    'running' => ['info text-dark', 'Çalışıyor', 'bi-arrow-repeat'],
    'idle'    => ['secondary', 'Henüz çalışmadı', 'bi-dash-circle'],
];

$healthCounts = ['healthy' => 0, 'warning' => 0, 'error' => 0, 'stale' => 0, 'running' => 0, 'idle' => 0];
$coreJobs = [];
foreach ($coreKeys as $key) {
    if (!isset($jobs[$key])) {
        continue;
    }
    $coreJobs[$key] = $jobs[$key];
    $coreJobs[$key]['health'] = jobStatusHealth($coreJobs[$key], $now);
    $state = $coreJobs[$key]['health']['state'];
    $healthCounts[$state] = ($healthCounts[$state] ?? 0) + 1;
}
$coreProblems = $healthCounts['error'] + $healthCounts['stale'] + $healthCounts['warning'] + $healthCounts['idle'];

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-heart-pulse me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Zamanlanmış işlerin son çalışma zamanı, süresi, hata durumu ve yönetici uyarıları</div>
    </div>
    <a href="<?= BASE_URL ?>modules/admin/health.php" class="btn btn-outline-secondary">
        <i class="bi bi-cpu me-1"></i> Sistem Sağlığı
    </a>
</div>

<?php if ($coreProblems === 0): ?>
<div class="alert alert-success d-flex align-items-center gap-2" role="status">
    <i class="bi bi-check-circle-fill"></i>
    <div>Temel zamanlanmış işlerin tümü sağlıklı görünüyor.</div>
</div>
<?php else: ?>
<div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div>
        <strong>Dikkat gerektiren işler var.</strong>
        Temel işlerden <?= (int)$coreProblems ?> tanesinde hata, gecikme, uyarı veya hiç çalışmama durumu var.
        <?php if ($alertThreshold > 0): ?>
        Bir iş üst üste <strong><?= (int)$alertThreshold ?></strong> kez hata verirse aktif yöneticilere e-posta uyarısı gider.
        <?php else: ?>
        Yönetici uyarı e-postası şu anda kapalı (<code>job_failure_alert_threshold = 0</code>).
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="row g-2 mb-3">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Temel işler</div>
            <div class="h4 mb-0"><?= count($coreJobs) ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Sağlıklı</div>
            <div class="h4 mb-0 text-success"><?= (int)$healthCounts['healthy'] ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Hata / gecikme</div>
            <div class="h4 mb-0 text-danger"><?= (int)($healthCounts['error'] + $healthCounts['stale']) ?></div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm"><div class="card-body py-3">
            <div class="text-muted small">Uyarı eşiği</div>
            <div class="h4 mb-0 <?= $alertThreshold > 0 ? 'text-primary' : 'text-muted' ?>">
                <?= $alertThreshold > 0 ? (int)$alertThreshold . ' hata' : 'Kapalı' ?>
            </div>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-4">
    <?php foreach ($coreJobs as $job): ?>
        <?php
        [$badgeClass, $statusLabel, $icon] = $healthMeta[$job['health']['state']] ?? $healthMeta['idle'];
        $finished = $job['finished_at'] ?? null;
        $started = $job['started_at'] ?? null;
        $duration = $job['duration_s'];
        $consecutive = (int)($job['consecutive_failures'] ?? 0);
        ?>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card h-100 shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold"><?= e($job['name']) ?></div>
                        <div class="small text-muted"><?= e($job['schedule'] ?? '') ?></div>
                    </div>
                    <span class="badge bg-<?= e($badgeClass) ?> text-nowrap"><i class="bi <?= e($icon) ?> me-1"></i><?= e($statusLabel) ?></span>
                </div>
                <div class="card-body small">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Son çalışma</span>
                        <span class="fw-semibold text-end">
                            <?php if ($finished): ?>
                                <?= e(date('d.m.Y H:i:s', strtotime((string)$finished))) ?>
                            <?php elseif ($started): ?>
                                Başladı: <?= e(date('d.m.Y H:i:s', strtotime((string)$started))) ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Süre</span>
                        <span class="fw-semibold"><?= $duration !== null && $duration !== '' ? e((string)round((float)$duration, 2)) . ' sn' : '—' ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Üst üste hata</span>
                        <span class="fw-semibold <?= $consecutive > 0 ? 'text-danger' : 'text-success' ?>"><?= $consecutive ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-muted">Son başarı</span>
                        <span class="fw-semibold text-end">
                            <?= !empty($job['last_success_at']) ? e(date('d.m.Y H:i', strtotime((string)$job['last_success_at']))) : '—' ?>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Yönetici uyarısı</span>
                        <span class="fw-semibold text-end">
                            <?php if (!empty($job['alert_sent_at'])): ?>
                                <span class="text-success">Gönderildi</span>
                                <div class="text-muted"><?= e(date('d.m.Y H:i', strtotime((string)$job['alert_sent_at']))) ?></div>
                            <?php elseif (!empty($job['alert_error'])): ?>
                                <span class="text-danger">Gönderilemedi</span>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="text-muted"><?= e($job['health']['detail']) ?></div>
                    <?php if (!empty($job['alert_error'])): ?>
                        <div class="text-danger text-break mt-1"><?= e(mb_substr((string)$job['alert_error'], 0, 200)) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($job['error'])): ?>
                        <pre class="text-danger small mb-0 mt-2 text-wrap" style="max-height: 100px; overflow:auto; white-space: pre-wrap;"><?= e(mb_substr((string)$job['error'], 0, 400)) ?></pre>
                    <?php endif; ?>
                    <?php if (!empty($job['output'])): ?>
                        <pre class="text-secondary small mb-0 mt-2 text-wrap" style="max-height: 120px; overflow:auto; white-space: pre-wrap;"><?= e(mb_substr((string)$job['output'], 0, 1200)) ?></pre>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php
// Per-account mail sync status for email_sync job
$mailAccounts = [];
try {
    $pdo = getDBConnection();
    $accStmt = $pdo->query('SELECT id, name, host, is_active, last_checked_at, last_status, error_count FROM mail_accounts ORDER BY is_active DESC, id ASC');
    $mailAccounts = $accStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $mailAccounts = [];
}
?>
<?php if (!empty($mailAccounts)): ?>
<div class="card shadow-sm mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-envelope-at me-2"></i>E-posta Hesapları Senkronizasyon Durumu</span>
        <span class="d-flex align-items-center gap-2">
            <span class="small text-muted">Hesap bazlı son senkronizasyon ve hata bilgisi</span>
            <a href="<?= BASE_URL ?>modules/admin/email_sync_health.php" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-envelope-pulse me-1"></i>Detaylı Sağlık Paneli
            </a>
        </span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 table-mobile-cards">
            <thead class="table-light">
                <tr>
                    <th>Hesap</th>
                    <th>Sunucu</th>
                    <th>Durum</th>
                    <th>Son Senkronizasyon</th>
                    <th>Son Durum / Hata</th>
                    <th>Hata Sayısı</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($mailAccounts as $acc): ?>
                    <?php
                    $isActive = (int)($acc['is_active'] ?? 0) === 1;
                    $lastChecked = $acc['last_checked_at'] ? date('d.m.Y H:i:s', strtotime((string)$acc['last_checked_at'])) : '—';
                    $lastStatus = trim((string)($acc['last_status'] ?? ''));
                    $hasError = str_starts_with($lastStatus, 'Hata:');
                    $isSuccess = str_starts_with($lastStatus, 'Senkronize');
                    ?>
                    <tr class="<?= $hasError ? 'table-danger' : '' ?>">
                        <td class="fw-semibold" data-label="Hesap">
                            <?= e($acc['name'] ?? '') ?>
                            <?php if (!$isActive): ?>
                                <span class="badge bg-secondary ms-1">pasif</span>
                            <?php endif; ?>
                        </td>
                        <td class="small" data-label="Sunucu"><?= e($acc['host'] ?? '') ?></td>
                        <td data-label="Durum">
                            <?php if ($isActive): ?>
                                <span class="badge bg-success">aktif</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">pasif</span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-nowrap" data-label="Son Senkronizasyon"><?= e($lastChecked) ?></td>
                        <td class="small" data-label="Son Durum / Hata" style="max-width: 400px;">
                            <?php if ($lastStatus === ''): ?>
                                <span class="text-muted">—</span>
                            <?php else: ?>
                                <div class="<?= $hasError ? 'text-danger' : ($isSuccess ? 'text-success' : 'text-muted') ?>">
                                    <?= e(mb_substr($lastStatus, 0, 200)) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="small text-center" data-label="Hata Sayısı">
                            <?php $errCount = (int)($acc['error_count'] ?? 0); ?>
                            <span class="<?= $errCount > 0 ? 'text-danger fw-semibold' : 'text-muted' ?>">
                                <?= $errCount ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-muted">
        Hesap bilgileri <code>mail_accounts</code> tablosundan alınır. Son senkronizasyon ve hata bilgisi her sync çalışmasında güncellenir.
    </div>
</div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-task me-2"></i>Tüm Zamanlanmış Görevler</span>
        <span class="small text-muted">Son güncelleme: <?= e(date('d.m.Y H:i:s')) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 table-mobile-cards">
            <thead class="table-light">
                <tr>
                    <th>Görev</th>
                    <th>Zamanlama</th>
                    <th>Son Çalışma</th>
                    <th>Süre</th>
                    <th>Durum</th>
                    <th>Üst üste hata</th>
                    <th>Mesaj / Hata</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($jobs as $job): ?>
                <?php
                $health = jobStatusHealth($job, $now);
                [$badgeClass, $statusLabel, $icon] = $healthMeta[$health['state']] ?? $healthMeta['idle'];
                $finished = $job['finished_at'] ?? null;
                $started = $job['started_at'] ?? null;
                $duration = $job['duration_s'];
                $consecutive = (int)($job['consecutive_failures'] ?? 0);
                ?>
                <tr>
                    <td data-label="Görev">
                        <div class="fw-semibold"><?= e($job['name']) ?></div>
                        <div class="small text-muted"><?= e($job['description'] ?? '') ?></div>
                        <div class="small text-muted d-md-none"><?= e($job['schedule'] ?? '') ?></div>
                    </td>
                    <td class="small d-none d-md-table-cell" data-label="Zamanlama"><?= e($job['schedule'] ?? '') ?></td>
                    <td class="small text-nowrap" data-label="Son Çalışma">
                        <?php if ($finished): ?>
                            <div><?= e(date('d.m.Y H:i:s', strtotime((string)$finished))) ?></div>
                        <?php elseif ($started): ?>
                            <div>Başladı: <?= e(date('d.m.Y H:i:s', strtotime((string)$started))) ?></div>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="small text-nowrap" data-label="Süre">
                        <?= $duration !== null && $duration !== '' ? e((string)round((float)$duration, 2)) . ' sn' : '—' ?>
                    </td>
                    <td data-label="Durum">
                        <span class="badge bg-<?= e($badgeClass) ?>"><i class="bi <?= e($icon) ?> me-1"></i><?= e($statusLabel) ?></span>
                        <div class="small text-muted mt-1"><?= e($health['detail']) ?></div>
                    </td>
                    <td class="small <?= $consecutive > 0 ? 'text-danger fw-semibold' : '' ?>" data-label="Üst üste hata"><?= $consecutive ?></td>
                    <td class="small" data-label="Mesaj / Hata" style="max-width: 380px;">
                        <?php if (!empty($job['message'])): ?>
                            <div><?= e($job['message']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($job['alert_sent_at'])): ?>
                            <div class="text-success">Yönetici uyarısı: <?= e(date('d.m.Y H:i', strtotime((string)$job['alert_sent_at']))) ?></div>
                        <?php elseif (!empty($job['alert_error'])): ?>
                            <div class="text-danger">Uyarı gönderilemedi: <?= e(mb_substr((string)$job['alert_error'], 0, 160)) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($job['error'])): ?>
                            <pre class="text-danger small mb-0 mt-1 text-wrap" style="max-height: 120px; overflow:auto; white-space: pre-wrap;"><?= e(mb_substr((string)$job['error'], 0, 800)) ?></pre>
                        <?php endif; ?>
                        <?php if (!empty($job['output'])): ?>
                            <pre class="text-secondary small mb-0 mt-1 text-wrap" style="max-height: 80px; overflow:auto; white-space: pre-wrap;"><?= e(mb_substr((string)$job['output'], 0, 600)) ?></pre>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-muted">
        Durum dosyaları: <code>crm/storage/job_status/</code>. Görevler <code>bin/run_job.php</code> ve <code>bin/daily_backup.php</code> üzerinden çalışır.
        Uyarı eşiği: <code>settings.job_failure_alert_threshold</code> (varsayılan 3; 0 kapatır).
        Uyarılar aktif <strong>admin</strong> ve <strong>manager</strong> kullanıcıların e-postalarına gönderilir.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
