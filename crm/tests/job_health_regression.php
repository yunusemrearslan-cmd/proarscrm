<?php
/**
 * Zamanlanmış iş sağlık paneli ve ardışık hata uyarısı regresyon testi.
 *
 * Geçici status dizini, geçici QA yönetici kullanıcısı ve sahte bir uyarı
 * göndericisi kullanır; gerçek e-posta göndermez, gerçek status dosyalarına
 * dokunmaz.
 *
 * Çalıştırma: php crm/tests/job_health_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function job_qa_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$suffix = bin2hex(random_bytes(4));
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_job_qa_' . $suffix;
$createdUserIds = [];
$createdUsernames = [];
$oldStatusDir = getenv('CRM_JOB_STATUS_DIR');
$oldThreshold = getenv('CRM_JOB_FAILURE_ALERT_THRESHOLD');

try {
    mkdir($tempDir, 0775, true);
    putenv('CRM_JOB_STATUS_DIR=' . $tempDir);
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');

    // Geçici QA yöneticileri (sadece alıcı listesini doğrulamak için; e-posta gitmez)
    $email = 'qa_job_mgr_' . $suffix . '@example.invalid';
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Job Manager', 'admin', 1)");
    $stmt->execute(['qa_job_mgr_' . $suffix, $email, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
    $createdUserIds[] = (int)$pdo->lastInsertId();
    $createdUsernames[] = 'qa_job_mgr_' . $suffix;

    $secondUsername = 'qa_job_mgr2_' . $suffix;
    $secondEmail = $secondUsername . '@example.invalid';
    $stmt2 = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Job Manager 2', 'admin', 1)");
    $stmt2->execute([$secondUsername, $secondEmail, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
    $createdUserIds[] = (int)$pdo->lastInsertId();
    $createdUsernames[] = $secondUsername;

    $definitions = jobStatusDefinitions();
    foreach (jobStatusCoreKeys() as $key) {
        job_qa_check("Temel iş tanımı var: {$key}", isset($definitions[$key]) && (int)($definitions[$key]['max_age_minutes'] ?? 0) > 0);
    }

    $alerts = [];
    $okNotifier = static function (array $record, array $recipients) use (&$alerts): array {
        $alerts[] = ['record' => $record, 'recipients' => $recipients];
        return ['ok' => true, 'error' => ''];
    };
    $errorRecord = static fn(string $msg, string $finishedAt = ''): array => [
        'status' => 'error',
        'started_at' => $finishedAt !== '' ? $finishedAt : date('Y-m-d H:i:s'),
        'finished_at' => $finishedAt !== '' ? $finishedAt : date('Y-m-d H:i:s'),
        'duration_s' => 1.25,
        'exit_code' => 1,
        'message' => 'Görev hata kodu ile bitti: 1',
        'error' => $msg,
    ];

    // 1. Ardışık hata sayacı ve eşikte tek uyarı
    jobStatusRecord('mail_fetch', $errorRecord('SMTP hatası 1'), $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('İlk hata sayacı 1 yapar ve uyarı göndermez', (int)$row['consecutive_failures'] === 1 && count($alerts) === 0);

    jobStatusRecord('mail_fetch', $errorRecord('SMTP hatası 2'), $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('İkinci hatada sayaç 2, uyarı yok', (int)$row['consecutive_failures'] === 2 && count($alerts) === 0);

    jobStatusRecord('mail_fetch', [
        'status' => 'running', 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => null,
        'duration_s' => null, 'exit_code' => null, 'message' => 'Çalışıyor...',
    ], $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Çalışıyor kaydı ardışık hata sayacını korur', $row['status'] === 'running' && (int)$row['consecutive_failures'] === 2 && count($alerts) === 0);

    jobStatusRecord('mail_fetch', $errorRecord('SMTP hatası 3'), $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Üçüncü hatada eşik aşılır ve uyarı gönderilir', (int)$row['consecutive_failures'] === 3 && count($alerts) === 1);
    job_qa_check('Uyarı kaydında iş adı, hata sayısı ve hata metni var',
        ($alerts[0]['record']['name'] ?? '') === 'IT SM E-posta Çekimi'
        && (int)($alerts[0]['record']['consecutive_failures'] ?? 0) === 3
        && str_contains((string)($alerts[0]['record']['error'] ?? ''), 'SMTP hatası 3'));
    $recipients = $alerts[0]['recipients'] ?? [];
    job_qa_check('Uyarı alıcıları aktif yöneticileri içerir (geçici QA yöneticileri)',
        in_array($email, $recipients, true) && in_array($secondEmail, $recipients, true),
        implode(', ', $recipients));
    job_qa_check('Uyarı gönderim zamanı kaydedilir', !empty($row['alert_sent_at']) && $row['alert_error'] === '');

    jobStatusRecord('mail_fetch', $errorRecord('SMTP hatası 4'), $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Aynı hata serisinde ikinci uyarı gönderilmez', (int)$row['consecutive_failures'] === 4 && count($alerts) === 1);

    jobStatusRecord('mail_fetch', [
        'status' => 'success', 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 0.5, 'exit_code' => 0, 'message' => 'Tamamlandı', 'error' => '',
    ], $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Başarılı çalışma sayacı sıfırlar ve uyarı durumunu temizler',
        (int)$row['consecutive_failures'] === 0 && $row['alert_sent_at'] === null && !empty($row['last_success_at']));

    jobStatusRecord('mail_fetch', $errorRecord('SMTP hatası 5'), $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Yeni hata serisi 1 ile başlar ve yeniden uyarı göndermez', (int)$row['consecutive_failures'] === 1 && count($alerts) === 1);

    jobStatusRecord('mail_fetch', [
        'status' => 'warning', 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 0.5, 'exit_code' => 0, 'message' => 'Uyarı', 'error' => '',
    ], $okNotifier);
    $row = jobStatusRead('mail_fetch');
    job_qa_check('Uyarı durumu da ardışık hata sayacını sıfırlar', (int)$row['consecutive_failures'] === 0);

    // 2. Uyarı gönderilemezse hata kaydedilir ve sonraki hatada tekrar denenir
    $fails = 0;
    $failNotifier = static function (array $record, array $recipients) use (&$fails): array {
        $fails++;
        return ['ok' => false, 'error' => 'SMTP bağlantı hatası'];
    };
    for ($i = 1; $i <= 3; $i++) {
        jobStatusRecord('sla_escalations', $errorRecord('SLA hatası ' . $i), $failNotifier);
    }
    $row = jobStatusRead('sla_escalations');
    job_qa_check('Uyarı gönderilemezse hata kaydedilir ve gönderildi işaretlenmez',
        (int)$row['consecutive_failures'] === 3 && $row['alert_sent_at'] === null && str_contains((string)$row['alert_error'], 'SMTP bağlantı hatası') && $fails === 1);

    jobStatusRecord('sla_escalations', $errorRecord('SLA hatası 4'), $okNotifier);
    $row = jobStatusRead('sla_escalations');
    job_qa_check('Sonraki hatada uyarı yeniden denenir ve başarılıysa işaretlenir',
        count($alerts) === 2 && !empty($row['alert_sent_at']) && $row['alert_error'] === '');

    // 3. Eşik ayarı: env ile 2, 0 kapalı
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=2');
    $alerts = [];
    jobStatusRecord('activity_reminders', $errorRecord('Hatırlatma hatası 1'), $okNotifier);
    job_qa_check('Eşik 2 iken ilk hatada uyarı yok', count($alerts) === 0);
    jobStatusRecord('activity_reminders', $errorRecord('Hatırlatma hatası 2'), $okNotifier);
    job_qa_check('Eşik 2 iken ikinci hatada uyarı gider', count($alerts) === 1);

    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=0');
    $alerts = [];
    for ($i = 1; $i <= 4; $i++) {
        jobStatusRecord('daily_backup', $errorRecord('Yedek hatası ' . $i), $okNotifier);
    }
    $row = jobStatusRead('daily_backup');
    job_qa_check('Eşik 0 iken uyarı gönderilmez', count($alerts) === 0 && (int)$row['consecutive_failures'] === 4);

    // 4. Sağlık durumları
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');
    $oldFinished = date('Y-m-d H:i:s', time() - 3600);
    jobStatusRecord('mail_fetch', [
        'status' => 'success', 'started_at' => $oldFinished, 'finished_at' => $oldFinished,
        'duration_s' => 0.4, 'exit_code' => 0, 'message' => 'OK', 'error' => '',
    ], $okNotifier);
    $all = jobStatusAll();
    $healthStale = jobStatusHealth($all['mail_fetch'], time());
    job_qa_check('Beklenen aralıktan eski başarı "Gecikmiş" sayılır', $healthStale['state'] === 'stale', $healthStale['label']);

    jobStatusRecord('mail_fetch', [
        'status' => 'success', 'started_at' => date('Y-m-d H:i:s'), 'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 0.4, 'exit_code' => 0, 'message' => 'OK', 'error' => '',
    ], $okNotifier);
    $all = jobStatusAll();
    job_qa_check('Güncel başarı "Sağlıklı" sayılır', jobStatusHealth($all['mail_fetch'], time())['state'] === 'healthy');

    job_qa_check('Hatalı iş "Hata" ve ardışık sayı ile görünür',
        jobStatusHealth($all['daily_backup'], time())['state'] === 'error'
        && (int)$all['daily_backup']['consecutive_failures'] === 4);
    job_qa_check('SLA işinde uyarı gönderimi kayıtlıdır', !empty($all['sla_escalations']['alert_sent_at']));

    $freshDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_job_qa_empty_' . $suffix;
    mkdir($freshDir, 0775, true);
    putenv('CRM_JOB_STATUS_DIR=' . $freshDir);
    $emptyAll = jobStatusAll();
    job_qa_check('Kaydı olmayan iş "Henüz çalışmadı" sayılır', jobStatusHealth($emptyAll['daily_backup'], time())['state'] === 'idle');
    jobStatusDir();
    putenv('CRM_JOB_STATUS_DIR=' . $tempDir);
    @rmdir($freshDir);
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($oldStatusDir === false) {
        putenv('CRM_JOB_STATUS_DIR');
    } else {
        putenv('CRM_JOB_STATUS_DIR=' . $oldStatusDir);
    }
    if ($oldThreshold === false) {
        putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD');
    } else {
        putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=' . $oldThreshold);
    }
    foreach ($createdUserIds as $idx => $uid) {
        try {
            $pdo->prepare('DELETE FROM audit_log WHERE user_id = ? OR (table_name = ? AND record_id = ?)')
                ->execute([$uid, 'users', $uid]);
            $uname = $createdUsernames[$idx] ?? null;
            if ($uname !== null) {
                $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$uname]);
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        } catch (Throwable $ignored) {
        }
    }
    foreach (glob($tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tempDir);
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
