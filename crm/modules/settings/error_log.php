<?php
/**
 * Proars CRM - Uygulama Hata Logları
 * Admin-only: recent application errors from non-served storage/logs/.
 */
$pageTitle = 'Hata Logları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$LOG_DIR = __DIR__ . '/../../storage/logs';
$MAX_LINES = 100;

// Collect readable log files, sorted by name
$files = [];
if (is_dir($LOG_DIR)) {
    foreach (scandir($LOG_DIR) as $name) {
        $path = $LOG_DIR . '/' . $name;
        if ($name === '.' || $name === '..' || $name === '.htaccess' || !is_file($path) || !is_readable($path)) {
            continue;
        }
        $lines = [];
        $h = fopen($path, 'rb');
        if ($h) {
            $size = filesize($path);
            $start = max(0, $size - 8192 * 1024);
            if ($start > 0) {
                fseek($h, $start - 1);
                if (fgetc($h) !== "\n") {
                    $start++;
                }
            }
            fseek($h, $start);
            $carry = '';
            while (!feof($h)) {
                $buf = fread($h, 4096);
                if ($buf === false) break;
                $parts = explode("\n", $carry . $buf);
                $carry = array_pop($parts);
                foreach ($parts as $line) {
                    $line = rtrim($line);
                    if ($line !== '') $lines[] = $line;
                }
                if (count($lines) > $MAX_LINES) {
                    $lines = array_slice($lines, -$MAX_LINES);
                }
            }
            if ($carry !== '') {
                $carry = rtrim($carry);
                if ($carry !== '') $lines[] = $carry;
            }
            fclose($h);
            $lines = array_slice($lines, -$MAX_LINES);
        }
        if ($lines !== []) {
            $files[$name] = [
                'label'   => $name,
                'lines'   => $lines,
                'entries' => count($lines),
                'size'    => filesize($path),
            ];
        }
    }
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-exclamation-triangle me-2"></i>Hata Logları</h1>
        <div class="page-subtitle">Son uygulama ve sistem hataları (sadece yöneticiler)</div>
    </div>
    <a href="<?= BASE_URL ?>modules/settings/index.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> Ayarlar
    </a>
</div>

<?php if (!$files): ?>
    <div class="alert alert-info">Henüz hata kaydı yok.</div>
<?php else: ?>
    <?php foreach ($files as $name => $info): ?>
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-file-text me-2"></i><?= e($info['label']) ?></span>
                <span class="badge bg-secondary"><?= (int)$info['entries'] ?> satır · <?= number_format($info['size'] / 1024, 1, ',', '.') ?> KB</span>
            </div>
            <div class="card-body p-0">
                <pre class="m-0 p-3" style="max-height:400px; overflow:auto; font-size:12px; white-space:pre-wrap; background:#f8f9fa;"><?= e(implode("\n", $info['lines'])) ?></pre>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>