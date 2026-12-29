<?php
/**
 * Proars CRM - zamanlanmış iş gecikme ve yedek dosyası uyarı izleyicisi (CLI).
 *
 * Gecikmiş veya hiç çalışmamış izlenen işler ile eski/eksik yedek dosyaları
 * için yöneticilere bir kez uyarı e-postası gönderir. Görev bekçisi bu betiği
 * günlük çalıştırır.
 *
 * Kullanım:
 *   php crm/bin/job_health_alert.php
 *   php crm/bin/job_health_alert.php --json
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$json = in_array('--json', array_slice($argv, 1), true);

try {
    $options = [];
    $backupDir = trim((string)getenv('PROARS_BACKUP_DIR'));
    if ($backupDir !== '') {
        $options['backup_dir'] = $backupDir;
    }
    $summary = jobStatusRunStalenessAlerts(null, null, $options);
    if ($json) {
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo "Kontrol edilen iş: {$summary['checked']}\n";
        echo "Gecikmiş/eksik sorun: {$summary['problems']}\n";
        echo "Gönderilen uyarı: {$summary['alerts']}\n";
        foreach ($summary['errors'] as $error) {
            fwrite(STDERR, 'Uyarı gönderilemedi: ' . $error . "\n");
        }
    }
    exit($summary['errors'] ? 1 : 0);
} catch (Throwable $e) {
    if ($json) {
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        fwrite(STDERR, 'İş sağlığı izleyicisi hata verdi: ' . $e->getMessage() . "\n");
    }
    exit(1);
}
