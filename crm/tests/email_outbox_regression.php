<?php
/** E-posta gönderim kuyruğu (mail_outbox) regresyon testi.
 *
 * Doğrulamalar:
 * 1. jobStatusDefinitions() içinde mail_outbox tanımı vardır ve 2 dakikalık schedule vardır.
 * 2. bin/run_job.php mail_outbox çalıştırdığında status dosyası oluşturulur.
 * 3. Başarısız gönderim exit code 1 → status kaydı error state ve exit_code = 1.
 * 4. Test verileri temizlenir; geçici status dizini kullanılır.
 *
 * Çalıştırma: php crm/tests/email_outbox_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function or_qa_check(string $name, bool $condition, string $detail = ''): void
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

$suffix = bin2hex(random_bytes(4));
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_job_outbox_qa_' . $suffix;
$oldStatusDir = getenv('CRM_JOB_STATUS_DIR');
$oldThreshold = getenv('CRM_JOB_FAILURE_ALERT_THRESHOLD');

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$createdUsername = 'qa_job_outbox_' . $suffix;
$email = $createdUsername . '@example.invalid';
$stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Job Outbox', 'admin', 1)");
$stmt->execute([$createdUsername, $email, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
$createdUserId = (int)$pdo->lastInsertId();

try {
    mkdir($tempDir, 0775, true);
    putenv('CRM_JOB_STATUS_DIR=' . $tempDir);
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');

    // 1. Tanım kontrolü
    $definitions = jobStatusDefinitions();
    or_qa_check('mail_outbox tanımlı', isset($definitions['mail_outbox']));
    if (isset($definitions['mail_outbox'])) {
        or_qa_check('mail_outbox 2 dakikalık schedule', (string)($definitions['mail_outbox']['schedule'] ?? '') === 'Her 2 dakika');
        or_qa_check('mail_outbox timeout 120sn', (int)($definitions['mail_outbox']['timeout'] ?? 0) === 120);
        or_qa_check('mail_outbox script yolu', (string)($definitions['mail_outbox']['script'] ?? '') === 'crm/modules/email/outbox_worker.php');
        or_qa_check('mail_outbox task_name', (string)($definitions['mail_outbox']['task_name'] ?? '') === 'Proars CRM Mail Outbox');
    }

    // 2. bin/run_job.php mail_outbox → status dosyası yazılır (Windows-safe: proc_open with explicit env)
    $env = getenv();
    $env['CRM_JOB_STATUS_DIR'] = $tempDir;
    $env['CRM_JOB_FAILURE_ALERT_THRESHOLD'] = '3';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'r']];
    $command = [PHP_BINARY, __DIR__ . '/../../bin/run_job.php', 'mail_outbox'];
    $proc = proc_open($command, $descriptors, $pipes, null, $env);
    if (is_resource($proc)) {
        // Close stdin first so child process doesn't wait for input.
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        // Read stderr for debugging.
        $stderrOutput = '';
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            $stderrOutput = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
        }
        proc_close($proc);
        // Log stderr if present (debugging aid)
        if ($stderrOutput !== '') {
            error_log('email_outbox_regression: stderr: ' . $stderrOutput);
        }
    }
    $statusFile = $tempDir . DIRECTORY_SEPARATOR . 'mail_outbox.json';
    or_qa_check('bin/run_job.php mail_outbox çalıştırıldı', is_file($statusFile));
    if (is_file($statusFile)) {
        $status = json_decode(file_get_contents($statusFile), true);
        or_qa_check('status dosyasında job_key var', (string)($status['job_key'] ?? '') === 'mail_outbox');
        or_qa_check('status dosyasında name var', (string)($status['name'] ?? '') === 'E-posta Gönderim Kuyruğu');
        or_qa_check('status dosyasında finished_at var', !empty($status['finished_at']));
    }

    // 3. Başarısız gönderim → error state, exit_code = 1
    $errorRecord = [
        'status' => 'error',
        'started_at' => date('Y-m-d H:i:s'),
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 1.5,
        'exit_code' => 1,
        'message' => 'Görev hata kodu ile bitti: 1',
        'error' => 'SMTP bağlantı hatası',
    ];
    jobStatusRecord('mail_outbox', $errorRecord);
    $status = jobStatusRead('mail_outbox');
    or_qa_check('hatalı gönderim status error', (string)($status['status'] ?? '') === 'error');
    or_qa_check('hatalı gönderim exit_code 1', (int)($status['exit_code'] ?? 0) === 1);
    or_qa_check('hatalı gönderim error mesajı var', str_contains((string)($status['error'] ?? ''), 'SMTP'));
    or_qa_check('hatalı gönderim consecutive_failures 1', (int)($status['consecutive_failures'] ?? 0) === 1);

    // 4. Başarılı çalışma → success, exit_code = 0, sayaç sıfırlanır
    $successRecord = [
        'status' => 'success',
        'started_at' => date('Y-m-d H:i:s'),
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => 0.5,
        'exit_code' => 0,
        'message' => 'Mail kuyruğu: 0 gönderildi, 0 başarısız.',
        'error' => '',
    ];
    jobStatusRecord('mail_outbox', $successRecord);
    $status = jobStatusRead('mail_outbox');
    or_qa_check('başarılı gönderim status success', (string)($status['status'] ?? '') === 'success');
    or_qa_check('başarılı gönderim exit_code 0', (int)($status['exit_code'] ?? 1) === 0);
    or_qa_check('başarılı gönderim consecutive_failures 0', (int)($status['consecutive_failures'] ?? 1) === 0);
    or_qa_check('başarılı gönderim last_success_at var', !empty($status['last_success_at']));

    // 5. Health kontrolü
    $all = jobStatusAll();
    $health = jobStatusHealth($all['mail_outbox'], time());
    or_qa_check('mail_outbox sağlıklı durumda', $health['state'] === 'healthy');

    // 6. Temizlik: status dosyasını sil
    @unlink($statusFile);
    or_qa_check('status dosyası temizlendi', !is_file($statusFile));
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
    if ($createdUserId > 0) {
        try {
            $pdo->prepare('DELETE FROM audit_log WHERE user_id = ? OR (table_name = ? AND record_id = ?)')
                ->execute([$createdUserId, 'users', $createdUserId]);
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$createdUsername]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$createdUserId]);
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