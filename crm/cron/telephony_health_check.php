<?php
/**
 * Proars CRM · Cron: santral sağlık kontrolü ve kurtarma algılama
 *
 * Santral sağlık kontrolünü çalıştırır; sorun varsa failure bildirimi,
 * sorun düzeldiyse recovery bildirimi gönderir. Durum dosyası ile
 * geçiş algılama yapar.
 *
 * Çalıştırma: php crm/cron/telephony_health_check.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

$stateFile = __DIR__ . '/telephony_health_state.json';
$state = ['failing' => false, 'signature' => '', 'last_check' => ''];
if (is_file($stateFile)) {
    $decoded = json_decode((string)@file_get_contents($stateFile), true);
    if (is_array($decoded)) {
        $state = array_merge($state, $decoded);
    }
}

// Run health check via telephony worker
$workerPath = __DIR__ . '/../bin/telephony_worker.php';
$healthCheckCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($workerPath) . ' --health-check 2>&1';
$healthOutput = shell_exec($healthCheckCmd);
$exitCode = trim($healthOutput) !== '' ? (str_contains($healthOutput, 'Sonuç: sağlıklı') ? 0 : 1) : 1;

$healthy = ($exitCode === 0);
$cleanDetail = trim($healthOutput ?: 'Sağlık kontrolü çıktısı yok');
$cleanDetail = preg_replace('/\s+/', ' ', $cleanDetail);

// Get admin recipients
$admins = [];
$adminEmails = [];
try {
    $rows = $pdo->query("SELECT id, email FROM users WHERE is_active = 1 AND role IN ('admin','manager') AND email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $admins[] = (int)$r['id'];
        $adminEmails[] = $r['email'];
    }
} catch (Throwable $e) {
}

$recipients = array_map(static fn($e) => ['email' => $e, 'name' => ''], $adminEmails);

if ($healthy) {
    // Health check passed
    if ($state['failing']) {
        // Recovery: was failing, now healthy
        if (!empty($recipients)) {
            notify('telephony.health_recovery', ['detail' => 'Santral sağlık kontrolü toparlandı: ' . $cleanDetail, 'recipient_ids' => $admins], $recipients);
        }
        error_log('Telephony health: kurtarma algılandı, bildirim gönderildi.');
    }
    $state['failing'] = false;
    $state['signature'] = '';
    $state['last_check'] = date('c');
    @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
    error_log('Telephony health: sağlıklı.');
    exit(0);
}

// Health check failed
$wasFailing = $state['failing'];
$state['failing'] = true;
$state['signature'] = md5($cleanDetail);
$state['last_check'] = date('c');
@file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

if (!$wasFailing) {
    // New failure
    if (!empty($recipients)) {
        notify('telephony.health_failed', ['detail' => 'Santral sağlık kontrolü başarısız: ' . $cleanDetail, 'recipient_ids' => $admins], $recipients);
    }
    error_log('Telephony health: yeni hata, bildirim gönderildi.');
} else {
    error_log('Telephony health: aynı hata devam ediyor.');
}

exit(1);