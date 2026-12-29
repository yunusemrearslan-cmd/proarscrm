<?php
/**
 * Proars CRM - Sistem Sağlığı
 * Kontrol eder: veritabanı, mail, PDF, disk alanı, servis portları, migration sürümü.
 */
$pageTitle = 'Sistem Sağlığı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!isManagerOrOwner()) {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();
require_once INCLUDES_PATH . 'mail_health.php';
require_once INCLUDES_PATH . 'pdf.php';
require_once INCLUDES_PATH . 'telephony_health.php';

$statusCounts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
$mark = function (string $status) use (&$statusCounts): void {
    if (isset($statusCounts[$status])) {
        $statusCounts[$status]++;
    }
};

if (!function_exists('healthPortOpen')) {
    /**
     * TCP port erişilebilir mi?
     * @return array{ok:bool,message:string}
     */
    function healthPortOpen(string $host, int $port, float $timeout = 2.5): array
    {
        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'message' => 'Adres veya port tanımlı değil.'];
        }
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if ($fp) {
            fclose($fp);
            return ['ok' => true, 'message' => 'Port açık.'];
        }
        return ['ok' => false, 'message' => trim((string)$errstr) !== '' ? trim((string)$errstr) : 'Bağlantı kurulamadı.'];
    }
}

if (!function_exists('healthStatusBadge')) {
    function healthStatusBadge(string $status): string
    {
        $map = [
            'ok'   => ['success', 'OK'],
            'warn' => ['warning text-dark', 'Uyarı'],
            'fail' => ['danger', 'Hata'],
        ];
        [$class, $label] = $map[$status] ?? $map['fail'];
        return '<span class="badge bg-' . $class . '">' . e($label) . '</span>';
    }
}

// ---------------------------------------------------------------
// 1. Veritabanı
// ---------------------------------------------------------------
$dbOk = false;
$dbError = '';
$tableCount = 0;
$dbVersion = '';
try {
    $pdo->query('SELECT 1');
    $dbOk = true;
    $tableCount = (int)$pdo->query(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
    )->fetchColumn();
    $dbVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}
$dbStatus = ($dbOk && $tableCount > 0) ? 'ok' : 'fail';
$mark($dbStatus);

// ---------------------------------------------------------------
// 2. Mail
// ---------------------------------------------------------------
$mailSettings = getSmtpSettings($pdo);
$mailSummary = mailHealthSummary($pdo, 168);
$mailEnv = mailHealthEnvironment($pdo);
$phpmailerOk = class_exists('PHPMailer\\PHPMailer\\PHPMailer');
$mailConfigMissing = [];
// Essential checks only: host and port
if ($mailSettings['smtp_host'] === '') $mailConfigMissing[] = 'host';
if ((int)$mailSettings['smtp_port'] <= 0) $mailConfigMissing[] = 'port';
$mailConfigOk = empty($mailConfigMissing);
$mailStatus = ($phpmailerOk && $mailConfigOk) ? (($mailSummary['failures'] > 0 || !empty($mailEnv['issues'])) ? 'warn' : 'ok') : 'fail';
$mark($mailStatus);

// ---------------------------------------------------------------
// 3. PDF (Dompdf)
// ---------------------------------------------------------------
$dompdfOk = ensureDompdf();
$pdfRenderOk = false;
$pdfError = '';
if ($dompdfOk) {
    try {
        $pdfDoc = buildPdfDocument('<!DOCTYPE html><html><body><h1>Health check</h1></body></html>');
        if ($pdfDoc && str_starts_with((string)$pdfDoc->output(), '%PDF')) {
            $pdfRenderOk = true;
        }
    } catch (Throwable $e) {
        $pdfError = $e->getMessage();
    }
}
$pdfStatus = ($dompdfOk && $pdfRenderOk) ? 'ok' : 'fail';
$mark($pdfStatus);

// ---------------------------------------------------------------
// 4. Disk alanı
// ---------------------------------------------------------------
$diskFree = @disk_free_space(BASE_PATH);
$diskTotal = @disk_total_space(BASE_PATH);
$diskStatus = 'fail';
$diskFreePercent = 0.0;
if ($diskFree !== false && $diskTotal !== false && $diskTotal > 0) {
    $diskFreePercent = round(($diskFree / $diskTotal) * 100, 1);
    if ($diskFreePercent >= 10 && $diskFree >= 1024 * 1024 * 1024) {
        $diskStatus = 'ok';
    } elseif ($diskFreePercent >= 5 && $diskFree >= 512 * 1024 * 1024) {
        $diskStatus = 'warn';
    }
}
$mark($diskStatus);

// ---------------------------------------------------------------
// 5. Servis portları
// ---------------------------------------------------------------
$dbPortResult = healthPortOpen((string)DB_HOST, (int)DB_PORT);

// SMTP port check - only if SMTP host is configured
$smtpHost = (string)($mailSettings['smtp_host'] ?? '');
if ($smtpHost === '') {
    // No SMTP host configured - mark port check as skipped
    $smtpPortResult = ['ok' => true, 'message' => 'SMTP konfigüre edilmemiş'];
    $portsStatus = $dbPortResult['ok'] ? 'ok' : 'fail';
} else {
    $smtpPort = (int)($mailSettings['smtp_port'] ?? 0);
    $smtpPortResult = healthPortOpen($smtpHost, $smtpPort);
    $portsStatus = ($dbPortResult['ok'] && $smtpPortResult['ok']) ? 'ok' : 'fail';
}
$mark($portsStatus);

// ---------------------------------------------------------------
// 5b. Santral zinciri: worker kalp atışı ve zamanlanmış görevler
// ---------------------------------------------------------------
$telephonyHeartbeat = telephonyHealthWorkerHeartbeat();
$telephonyTasks = telephonyHealthScheduledTasks();
$telephonyStatus = telephonyHealthWorstStatus($telephonyHeartbeat['status'], $telephonyTasks['status']);
$mark($telephonyStatus);
$telephonyHealthTask = $telephonyTasks['tasks']['health'];
$telephonyWorkerTask = $telephonyTasks['tasks']['worker'];

// ---------------------------------------------------------------
// 6. Migration sürümü
// ---------------------------------------------------------------
$migrationError = '';
$appliedMigrations = [];
$latestApplied = '';
$latestAppliedAt = '';
try {
    $rows = $pdo->query('SELECT filename, applied_at FROM schema_migrations ORDER BY applied_at DESC, filename DESC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $appliedMigrations[(string)$row['filename']] = (string)$row['applied_at'];
    }
    if (!empty($rows)) {
        $latestApplied = (string)$rows[0]['filename'];
        $latestAppliedAt = (string)$rows[0]['applied_at'];
    }
} catch (Throwable $e) {
    $migrationError = $e->getMessage();
}

$migrationFiles = glob(BASE_PATH . 'sql/migrate_*.sql') ?: [];
$migrationFileNames = array_map('basename', $migrationFiles);
$pendingMigrations = [];
if ($migrationError === '') {
    $pendingMigrations = array_values(array_diff($migrationFileNames, array_keys($appliedMigrations)));
    sort($pendingMigrations, SORT_NATURAL | SORT_FLAG_CASE);
}

$numberedMigrations = [];
foreach ($migrationFileNames as $fileName) {
    if (preg_match('/^migrate_(\d+)_/', $fileName, $m)) {
        $numberedMigrations[$fileName] = (int)$m[1];
    }
}
arsort($numberedMigrations, SORT_NUMERIC);
$latestMigrationFile = $numberedMigrations
    ? (string)array_key_first($numberedMigrations)
    : ($migrationFileNames ? (string)end($migrationFileNames) : '');

$migrationStatus = $migrationError !== '' ? 'fail' : (count($pendingMigrations) > 0 ? 'warn' : 'ok');
$mark($migrationStatus);

// ---------------------------------------------------------------
// 6b. Portal rol yetkileri (migrate_116 tohumu)
// ---------------------------------------------------------------
$portalSeedMismatches = [];
try {
    require_once INCLUDES_PATH . 'portal_rbac.php';
    $portalSeedMismatches = portalRoleSeedMismatches($pdo);
} catch (Throwable $e) {
    $portalSeedMismatches = [];
}
$portalSeedStatus = empty($portalSeedMismatches) ? 'ok' : 'warn';
$mark($portalSeedStatus);

// ---------------------------------------------------------------
// 7. Yedekleme / geri yükleme testi (mevcut kontroller)
// ---------------------------------------------------------------
$backupDir = BASE_PATH . 'backup';
$backupFiles = glob($backupDir . '/*.sql') ?: [];
sort($backupFiles);
$lastBackupFile = $backupFiles ? basename((string)end($backupFiles)) : '';
$lastBackupSize = $backupFiles ? (int)@filesize((string)end($backupFiles)) : 0;
$backupOk = $backupFiles !== [] && $lastBackupSize > 100;
$backupStatus = $backupOk ? 'ok' : 'warn';
$mark($backupStatus);

$drillInfo = null;
try {
    $drillStmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'backup_restore_drill_last' LIMIT 1");
    $drillStmt->execute();
    $drillRaw = $drillStmt->fetchColumn();
    if ($drillRaw !== false && $drillRaw !== '') {
        $decoded = json_decode((string)$drillRaw, true);
        if (is_array($decoded)) {
            $drillInfo = $decoded;
        }
    }
} catch (Throwable $e) {
    $drillInfo = null;
}
$drillStatus = empty($drillInfo) ? 'warn' : (!empty($drillInfo['ok']) ? 'ok' : 'fail');
$mark($drillStatus);

// Drill trigger form and result
$backupDir = BASE_PATH . 'backup';
$drillFormHtml = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_drill'])) {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/admin/health.php');
    }
    require_once INCLUDES_PATH . 'backup_restore_drill.php';
    try {
        $pdo = getDBConnection();
        $result = backupRestoreDrill($pdo, [
            'backupDir' => $backupDir,
        ]);
        $drillInfo = $result;
        $drillStatus = $result['ok'] ? 'ok' : 'fail';
    } catch (Throwable $e) {
        $drillInfo = ['ok' => false, 'message' => 'Drill error: ' . $e->getMessage()];
        $drillStatus = 'fail';
    }
}
$drillFormHtml = '';
if (!empty($drillInfo)) {
    $drillResultHtml = '     <div class="small ' . (!empty($drillInfo['ok']) ? 'text-success' : 'text-danger') . ' text-break">' . e((string)($drillInfo['message'] ?? '')) . '</div>' . '     <div class="small text-muted mt-1">' . e((string)($drillInfo['file'] ?? '')) . ' · ' . e((string)($drillInfo['ran_at'] ?? '')) . '</div>';
} else {
    $drillResultHtml = '';
}
$drillTriggerHtml = '<div class="mb-3"><form method="post" class="d-flex gap-2"><button type="submit" name="run_drill" class="btn btn-sm btn-primary"><i class="bi bi-repeat me-1"></i> Drill Çalıştır</button></form></div>';

// ---------------------------------------------------------------
// 8. PHP uzantıları
// ---------------------------------------------------------------
$extensions = ['pdo', 'pdo_mysql', 'mbstring', 'json', 'xml', 'curl', 'gd', 'dom'];
$missingExtensions = [];
foreach ($extensions as $ext) {
    if (!extension_loaded($ext)) {
        $missingExtensions[] = $ext;
    }
}
$extStatus = empty($missingExtensions) ? 'ok' : 'warn';
$mark($extStatus);

$overallStatus = $statusCounts['fail'] > 0
    ? 'fail'
    : ($statusCounts['warn'] > 0 ? 'warn' : 'ok');

function healthFormatGb(float $bytes): string
{
    return number_format($bytes / 1073741824, 1, ',', '.') . ' GB';
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-heart-pulse me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Ortam ve bağımlılık kontrolleri</div>
    </div>
    <a href="<?= BASE_URL ?>dashboard.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Panele Dön</a>
</div>

<?php if ($overallStatus === 'ok'): ?>
<div class="alert alert-success d-flex align-items-center gap-2" role="status">
    <i class="bi bi-check-circle-fill"></i>
    <div>Tüm kontroller başarılı.</div>
</div>
<?php elseif ($overallStatus === 'warn'): ?>
<div class="alert alert-warning d-flex align-items-center gap-2" role="alert">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div><?= (int)$statusCounts['warn'] ?> kontrolde uyarı var. Detaylar aşağıda.</div>
</div>
<?php else: ?>
<div class="alert alert-danger d-flex align-items-center gap-2" role="alert">
    <i class="bi bi-x-octagon-fill"></i>
    <div><?= (int)$statusCounts['fail'] ?> kontrolde hata var. Detaylar aşağıda.</div>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Veritabanı -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-database me-2"></i>Veritabanı</span>
                <?= healthStatusBadge($dbStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Bağlantı</span>
                    <span class="fw-semibold <?= $dbOk ? 'text-success' : 'text-danger' ?>">
                        <?= $dbOk ? 'Bağlantı OK' : e($dbError) ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Veritabanı</span>
                    <span class="fw-semibold font-monospace"><?= e((string)DB_NAME) ?></span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Tablolar</span>
                    <span class="fw-semibold"><?= (int)$tableCount ?> tablo</span>
                </div>
                <div class="d-flex justify-content-between">
                    <span class="text-muted">Sunucu sürümü</span>
                    <span class="fw-semibold font-monospace"><?= e($dbVersion !== '' ? $dbVersion : '—') ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Mail -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-envelope me-2"></i>Mail</span>
                <?= healthStatusBadge($mailStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">PHPMailer</span>
                    <span class="fw-semibold <?= $phpmailerOk ? 'text-success' : 'text-danger' ?>">
                        <?= $phpmailerOk ? 'Yüklü' : 'Bulunamadı' ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">SMTP ayarları</span>
                    <span class="fw-semibold <?= $mailConfigOk ? 'text-success' : 'text-danger' ?>">
                        <?= $mailConfigOk ? 'Tamam' : 'Eksik: ' . e(implode(', ', $mailConfigMissing)) ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Sunucu</span>
                    <span class="fw-semibold font-monospace">
                        <?= e($mailSettings['smtp_host'] !== '' ? $mailSettings['smtp_host'] . ':' . $mailSettings['smtp_port'] : '—') ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">PHP OpenSSL</span>
                    <span class="fw-semibold <?= $mailEnv['openssl_ok'] ? 'text-success' : 'text-warning text-dark' ?>">
                        <?= $mailEnv['openssl_ok'] ? 'Yüklü' : 'Eksik' ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">SMTP bağlantısı</span>
                    <span class="fw-semibold <?= $mailEnv['smtp_ok'] ? 'text-success' : 'text-warning text-dark' ?>">
                        <?= $mailEnv['smtp_ok'] ? 'Bağlantı OK' : 'Bağlanamadı' ?>
                    </span>
                </div>
                <?php if (!$mailEnv['openssl_ok']): ?>
                <div class="small text-warning text-dark text-break">PHP OpenSSL eklentisi yüklü değil; SSL/TLS e-posta gönderimi çalışmaz.</div>
                <?php endif; ?>
                <?php if (!$mailEnv['smtp_ok']): ?>
                <div class="small text-warning text-dark text-break"><?= e($mailEnv['smtp_message']) ?></div>
                <?php endif; ?>
                <div class="d-flex justify-content-between">
                    <span class="text-muted">Son 7 günde başarısız gönderim</span>
                    <span class="fw-semibold <?= $mailSummary['failures'] > 0 ? 'text-danger' : 'text-success' ?>">
                        <?= (int)$mailSummary['failures'] ?>
                    </span>
                </div>
                <?php if ($mailSummary['last_error'] !== ''): ?>
                <div class="mt-2 small text-danger text-break">Son hata: <?= e($mailSummary['last_error']) ?></div>
                <?php endif; ?>
                <div class="mt-2">
                    <a href="<?= e(BASE_URL . 'modules/settings/mail_health.php') ?>" class="small">Mail sağlığı ve yeniden gönderim</a>
                </div>
            </div>
        </div>
    </div>

    <!-- PDF -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-file-earmark-pdf me-2"></i>PDF</span>
                <?= healthStatusBadge($pdfStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Dompdf kütüphanesi</span>
                    <span class="fw-semibold <?= $dompdfOk ? 'text-success' : 'text-danger' ?>">
                        <?= $dompdfOk ? 'Yüklü' : 'Bulunamadı' ?>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Test PDF üretimi</span>
                    <span class="fw-semibold <?= $pdfRenderOk ? 'text-success' : 'text-danger' ?>">
                        <?= $pdfRenderOk ? 'Başarılı' : 'Başarısız' ?>
                    </span>
                </div>
                <?php if ($pdfError !== ''): ?>
                <div class="mt-2 small text-danger text-break"><?= e($pdfError) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Disk alanı -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-hdd me-2"></i>Disk Alanı</span>
                <?= healthStatusBadge($diskStatus) ?>
            </div>
            <div class="card-body small">
                <?php if ($diskFree !== false && $diskTotal !== false && $diskTotal > 0): ?>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Boş alan</span>
                    <span class="fw-semibold"><?= e(healthFormatGb((float)$diskFree)) ?></span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Toplam alan</span>
                    <span class="fw-semibold"><?= e(healthFormatGb((float)$diskTotal)) ?></span>
                </div>
                <div class="d-flex justify-content-between">
                    <span class="text-muted">Boş oranı</span>
                    <span class="fw-semibold">%<?= number_format($diskFreePercent, 1, ',', '.') ?></span>
                </div>
                <?php else: ?>
                <div class="text-danger">Disk alanı okunamadı.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Servis portları -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-plug me-2"></i>Servis Portları</span>
                <?= healthStatusBadge($portsStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Veritabanı portu</span>
                    <span class="fw-semibold font-monospace">
                        <?= e((string)DB_HOST) ?>:<?= (int)DB_PORT ?>
                        <span class="<?= $dbPortResult['ok'] ? 'text-success' : 'text-danger' ?>">
                            <?= $dbPortResult['ok'] ? '✓' : '✗' ?>
                        </span>
                    </span>
                </div>
                <?php if (!$dbPortResult['ok']): ?>
                <div class="small text-danger mb-1"><?= e($dbPortResult['message']) ?></div>
                <?php endif; ?>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">SMTP portu</span>
                    <span class="fw-semibold font-monospace">
                        <?php if ($smtpHost === ''): ?>
                            — (atlandı)
                        <?php else: ?>
                            <?= e($smtpHost . ':' . $smtpPort) ?>
                            <span class="<?= $smtpPortResult['ok'] ? 'text-success' : 'text-danger' ?>">
                                <?= $smtpPortResult['ok'] ? '✓' : '✗' ?>
                            </span>
                        <?php endif; ?>
                    </span>
                </div>
                <?php if ($smtpHost !== '' && !$smtpPortResult['ok']): ?>
                <div class="small text-danger"><?= e($smtpPortResult['message']) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Santral zinciri -->
    <div class="col-12">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-telephone me-2"></i>Santral Zinciri</span>
                <?= healthStatusBadge($telephonyStatus) ?>
            </div>
            <div class="card-body small">
                <div class="row g-3">
                    <div class="col-12 col-lg-6">
                        <div class="fw-semibold mb-2">Telephony Worker Kalp Atışı</div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">Kalp atışı yaşı</span>
                            <span class="fw-semibold <?= $telephonyHeartbeat['status'] === 'fail' ? 'text-danger' : ($telephonyHeartbeat['status'] === 'warn' ? 'text-warning text-dark' : 'text-success') ?>">
                                <?= e(telephonyHealthFormatAge($telephonyHeartbeat['age_seconds'])) ?>
                            </span>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">Kalp atışı durumu</span>
                            <span class="fw-semibold"><?= healthStatusBadge($telephonyHeartbeat['status']) ?> <?= e($telephonyHeartbeat['message']) ?></span>
                        </div>
                        <?php if ($telephonyHeartbeat['record'] !== null): ?>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">Son güncelleme</span>
                            <span class="fw-semibold font-monospace"><?= e(telephonyHealthFormatTime($telephonyHeartbeat['updated_at'])) ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">PID / aralık</span>
                            <span class="fw-semibold font-monospace">
                                <?= e((string)($telephonyHeartbeat['record']['pid'] ?? '—')) ?> / <?= (int)($telephonyHeartbeat['record']['interval_seconds'] ?? 0) ?> sn
                            </span>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">Veritabanı</span>
                            <span class="fw-semibold <?= !empty($telephonyHeartbeat['record']['database']['ok']) ? 'text-success' : 'text-danger' ?>">
                                <?= !empty($telephonyHeartbeat['record']['database']['ok']) ? 'Bağlantı OK' : 'Hata' ?>
                            </span>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">AMI/ARI</span>
                            <span class="fw-semibold <?= !empty($telephonyHeartbeat['record']['telephony']['ok']) ? 'text-success' : 'text-danger' ?>">
                                <?= !empty($telephonyHeartbeat['record']['telephony']['ok']) ? 'Bağlantı OK' : 'Hata' ?>
                            </span>
                        </div>
                        <?php if (!empty($telephonyHeartbeat['issues'])): ?>
                        <div class="mt-2 text-danger text-break">
                            <?php foreach ($telephonyHeartbeat['issues'] as $issue): ?>
                            <div><?= e($issue) ?></div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="col-12 col-lg-6">
                        <div class="fw-semibold mb-2">Zamanlanmış Görevler</div>
                        <?php if (!$telephonyTasks['ok'] && $telephonyTasks['error'] !== ''): ?>
                        <div class="small text-warning text-dark text-break mb-2"><?= e($telephonyTasks['error']) ?></div>
                        <?php endif; ?>
                        <?php foreach (['health' => $telephonyHealthTask, 'worker' => $telephonyWorkerTask] as $taskKey => $task): ?>
                        <div class="border rounded p-2 mb-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-semibold font-monospace text-break">
                                    <?= e($taskKey === 'health' ? telephonyHealthTaskNames()['health'] : telephonyHealthTaskNames()['worker']) ?>
                                </span>
                                <span class="badge bg-<?= e($task['badge']) ?>"><?= e($task['label']) ?></span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Görev durumu</span>
                                <span class="fw-semibold font-monospace"><?= e($task['raw_state']) ?></span>
                            </div>
                            <?php if ($task['exists']): ?>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Son çalışma</span>
                                <span class="fw-semibold font-monospace"><?= e(telephonyHealthFormatTime($task['last_run_time'])) ?></span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Son sonuç</span>
                                <span class="fw-semibold font-monospace"><?= $task['last_task_result'] !== null ? (int)$task['last_task_result'] : '—' ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Migration sürümü -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-diagram-3 me-2"></i>Migration Sürümü</span>
                <?= healthStatusBadge($migrationStatus) ?>
            </div>
            <div class="card-body small">
                <?php if ($migrationError !== ''): ?>
                <div class="text-danger text-break">Migration tablosu okunamadı: <?= e($migrationError) ?></div>
                <?php else: ?>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Son migration dosyası</span>
                    <span class="fw-semibold font-monospace"><?= e($latestMigrationFile !== '' ? $latestMigrationFile : '—') ?></span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Son uygulanan</span>
                    <span class="fw-semibold font-monospace"><?= e($latestApplied !== '' ? $latestApplied : '—') ?></span>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Uygulanma zamanı</span>
                    <span class="fw-semibold"><?= e($latestAppliedAt !== '' ? $latestAppliedAt : '—') ?></span>
                </div>
                <div class="d-flex justify-content-between">
                    <span class="text-muted">Bekleyen migration</span>
                    <span class="fw-semibold <?= count($pendingMigrations) > 0 ? 'text-danger' : 'text-success' ?>">
                        <?= count($pendingMigrations) ?>
                    </span>
                </div>
                <?php if (!empty($pendingMigrations)): ?>
                <div class="mt-2 small font-monospace text-break" style="max-height:90px; overflow:auto;">
                    <?= e(implode(', ', array_slice($pendingMigrations, 0, 12))) ?><?= count($pendingMigrations) > 12 ? ' …' : '' ?>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Portal rol yetkileri -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-shield-lock me-2"></i>Portal Rol Yetkileri</span>
                <?= healthStatusBadge($portalSeedStatus) ?>
            </div>
            <div class="card-body small">
                <?php if (empty($portalSeedMismatches)): ?>
                <div class="text-success">Bilinen bayat portal rol yetkisi yok.</div>
                <?php else: ?>
                <div class="text-warning text-dark mb-2"><?= count($portalSeedMismatches) ?> bilinen bayat portal rol yetkisi var (migrate_116 tohumu beklenen değer).</div>
                <div class="font-monospace text-break" style="max-height:120px; overflow:auto;">
                    <?php foreach ($portalSeedMismatches as $mismatch): ?>
                    <div><?= e($mismatch['role_key'] . ' · ' . $mismatch['module_key'] . ' · ' . $mismatch['capability_key']) ?>: tohum=<?= (int)$mismatch['seed'] ?>, mevcut=<?= $mismatch['allowed'] === null ? 'yok' : (string)$mismatch['allowed'] ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Yedekleme -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-file-earmark-zip me-2"></i>Yedekleme</span>
                <?= healthStatusBadge($backupStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Son yedek</span>
                    <span class="fw-semibold font-monospace"><?= e($lastBackupFile !== '' ? $lastBackupFile : 'Yedek dosyası yok') ?></span>
                </div>
                <?php if ($lastBackupFile !== ''): ?>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Boyut</span>
                    <span class="fw-semibold"><?= number_format($lastBackupSize / 1024, 0, ',', '.') ?> KB</span>
                </div>
                <?php endif; ?>
                <div class="d-flex justify-content-between mb-1">
                    <span class="text-muted">Geri yükleme testi</span>
                    <span class="fw-semibold">
                        <?= empty($drillInfo) ? 'Henüz çalışmadı' : (!empty($drillInfo['ok']) ? 'Başarılı' : 'Başarısız') ?>
                    </span>
                </div>
                <?php if (!empty($drillInfo)): ?>
                <div class="small <?= !empty($drillInfo['ok']) ? 'text-success' : 'text-danger' ?> text-break">
                    <?= e((string)($drillInfo['message'] ?? '')) ?>
                </div>
                <div class="small text-muted mt-1">
                    <?= e((string)($drillInfo['file'] ?? '')) ?> · <?= e((string)($drillInfo['ran_at'] ?? '')) ?>
                </div>
                <?php endif; ?>
                <div class="mt-3">
                    <form method="post" class="d-flex gap-2">
                        <?= csrfField() ?>
                        <button type="submit" name="run_drill" class="btn btn-sm btn-primary">
                            <i class="bi bi-repeat me-1"></i> Drill Çalıştır
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- PHP uzantıları -->
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-code-slash me-2"></i>PHP Uzantıları</span>
                <?= healthStatusBadge($extStatus) ?>
            </div>
            <div class="card-body small">
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($extensions as $ext): ?>
                    <span class="badge bg-<?= extension_loaded($ext) ? 'success' : 'danger' ?>">
                        <?= e($ext) ?> <?= extension_loaded($ext) ? '✓' : '✗' ?>
                    </span>
                    <?php endforeach; ?>
                </div>
                <?php if (!empty($missingExtensions)): ?>
                <div class="mt-2 small text-danger">Eksik: <?= e(implode(', ', $missingExtensions)) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
