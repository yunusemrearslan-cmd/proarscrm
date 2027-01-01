<?php
/**
 * Proars CRM - Background job status store.
 *
 * Each scheduled job writes its last run result to
 * crm/storage/job_status/<job_key>.json (directory can be overridden with
 * CRM_JOB_STATUS_DIR for tests). The admin job health panel reads these files.
 *
 * When a job fails several times in a row (default 3, settings key
 * job_failure_alert_threshold or env CRM_JOB_FAILURE_ALERT_THRESHOLD), the
 * active admin/manager users get one warning e-mail per failure streak.
 */

function jobStatusDefinitions(): array
{
    return [
        'activity_reminders' => [
            'name'        => 'Aktivite Hatırlatmaları',
            'description' => 'Zamanı gelen aktivite hatırlatma e-postalarını gönderir.',
            'task_name'   => 'Proars CRM Activity Reminders',
            'schedule'    => 'Her 15 dakika',
            'max_age_minutes' => 45,
            'script'      => 'crm/modules/activities/reminder.php',
            'args'        => [],
            'timeout'     => 60,
        ],
        'sla_escalations' => [
            'name'        => 'IT SM SLA Eskalasyonları',
            'description' => 'SLA eşiğini geçen çağrılar için eskalasyon kaydı ve bildirimi oluşturur.',
            'task_name'   => 'Proars CRM SLA Escalations',
            'schedule'    => 'Her 15 dakika',
            'max_age_minutes' => 45,
            'script'      => 'crm/tools/run_sla_escalations.php',
            'args'        => [],
            'timeout'     => 60,
        ],
        'mail_fetch' => [
            'name'        => 'IT SM E-posta Çekimi',
            'description' => 'Aktif IT SM e-posta hesaplarından yeni iletileri çekip çağrıya dönüştürür.',
            'task_name'   => 'Proars CRM Mail Fetch',
            'schedule'    => 'Her 10 dakika',
            'max_age_minutes' => 30,
            'script'      => 'itsm/mail_fetch.php',
            'args'        => [],
            'timeout'     => 100,
        ],
        'email_sync' => [
            'name'        => 'E-posta Otomatik Senkronizasyonu',
            'description' => 'Aralığı dolan aktif e-posta hesaplarını IMAP üzerinden senkronize eder.',
            'task_name'   => 'Proars CRM Email Sync',
            'schedule'    => 'Her 5 dakika',
            'max_age_minutes' => 15,
            'script'      => 'crm/tools/email_sync_cron.php',
            'args'        => [],
            'timeout'     => 180,
        ],
        'mail_outbox' => [
            'name'        => 'E-posta Gönderim Kuyruğu',
            'description' => 'Süresi dolan bekleyen mailleri (geri alınabilir gönderim) SMTP üzerinden yollar.',
            'task_name'   => 'Proars CRM Mail Outbox',
            'schedule'    => 'Her 2 dakika',
            'max_age_minutes' => 6,
            'script'      => 'crm/modules/email/outbox_worker.php',
            'args'        => [],
            'timeout'     => 120,
        ],
        'email_snooze' => [
            'name'        => 'E-posta Erteleme (Snooze)',
            'description' => 'Süresi dolan ertelenmiş mailleri gelen kutusuna geri taşır.',
            'task_name'   => 'Proars CRM Email Snooze',
            'schedule'    => 'Her 1 dakika',
            'max_age_minutes' => 5,
            'script'      => 'crm/modules/email/snooze_worker.php',
            'args'        => [],
            'timeout'     => 60,
        ],
        'three_way_match' => [
            'name'        => 'Üç Yönlü Mutabakat',
            'description' => 'Tedarikçi faturalarının miktar ve tutar eşleşmesini hesaplar.',
            'task_name'   => 'Proars CRM Three-Way Match',
            'schedule'    => 'Her 30 dakika',
            'max_age_minutes' => 90,
            'script'      => 'crm/tools/run_three_way_match.php',
            'args'        => [],
            'timeout'     => 120,
        ],
        'duplicate_invoice_check' => [
            'name'        => 'Mükerrer Fatura Kontrolü',
            'description' => 'Aynı tedarikçiden aynı tutar/tarihli fatura şüphesini tarar.',
            'task_name'   => 'Proars CRM Duplicate Invoice Check',
            'schedule'    => 'Her gün 03:00',
            'max_age_minutes' => 1560,
            'script'      => 'crm/tools/run_duplicate_invoice_check.php',
            'args'        => [],
            'timeout'     => 60,
        ],
        'daily_backup' => [
            'name'        => 'Günlük Veritabanı ve Dosya Yedeği',
            'description' => 'MariaDB yedeği, uygulama dosyaları arşivi (web dosyaları), geri yükleme testi ve OneDrive kopyaları oluşturur.',
            'task_name'   => 'Proars CRM Daily Backup',
            'schedule'    => 'Her gün 02:30',
            'max_age_minutes' => 1560,
            'script'      => 'bin/daily_backup.php',
            'args'        => [],
            'timeout'     => 300,
        ],
        'sla_breach_queue' => [
            'name'        => 'SLA İhlal Kuyruğu İşlemci',
            'description' => 'SLA ihlali tespiti ve e-postalarının kuyruga alınması ve gönderilmesi.',
            'task_name'   => 'Proars CRM SLA Breach Queue',
            'schedule'    => 'Her 5 dakika',
            'max_age_minutes' => 30,
            'script'      => 'crm/cron/email_sla_queue.php',
            'args'        => [],
            'timeout'     => 120,
        ],
    ];
}

/** Sağlık panelinde öne çıkan temel zamanlanmış işler. */
function jobStatusCoreKeys(): array
{
    return ['activity_reminders', 'sla_escalations', 'mail_fetch', 'email_sync', 'mail_outbox', 'daily_backup', 'sla_breach_queue'];
}

function jobStatusDir(): string
{
    $override = getenv('CRM_JOB_STATUS_DIR');
    $dir = (is_string($override) && trim($override) !== '')
        ? rtrim($override, "/\\")
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'job_status';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_dir($dir) && !is_file($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
    return $dir;
}

/** Panel/CLI için kendi PDO bağlantısı (getDBConnection'ın die() çağrısından kaçınır). */
function jobStatusDb(): ?PDO
{
    static $pdo = null;
    static $tried = false;
    if ($tried) {
        return $pdo;
    }
    $tried = true;
    try {
        if (!defined('DB_HOST')) {
            $local = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'local.php';
            if (is_file($local)) {
                require_once $local;
            }
        }
        $host = defined('DB_HOST') ? DB_HOST : getenv('CRM_DB_HOST');
        $port = defined('DB_PORT') ? (int)DB_PORT : (int)(getenv('CRM_DB_PORT') ?: 3306);
        $name = defined('DB_NAME') ? DB_NAME : getenv('CRM_DB_NAME');
        $user = defined('DB_USER') ? DB_USER : getenv('CRM_DB_USER');
        $pass = defined('DB_PASS') ? DB_PASS : getenv('CRM_DB_PASS');
        if ($host === false || $name === false || $user === false || $pass === false || $host === '' || $name === '') {
            return null;
        }
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Throwable $e) {
        error_log('[job_status] DB baglantisi kurulamadi: ' . $e->getMessage());
        $pdo = null;
    }
    return $pdo;
}

/** Ardışık hata uyarı eşiği. 0 = uyarıyı kapat. */
function jobStatusAlertThreshold(): int
{
    $env = getenv('CRM_JOB_FAILURE_ALERT_THRESHOLD');
    if (is_string($env) && trim($env) !== '' && is_numeric(trim($env))) {
        return max(0, min(100, (int)$env));
    }
    try {
        $pdo = jobStatusDb();
        if ($pdo) {
            $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'job_failure_alert_threshold' LIMIT 1");
            $stmt->execute();
            $val = trim((string)$stmt->fetchColumn());
            if ($val !== '' && is_numeric($val)) {
                return max(0, min(100, (int)$val));
            }
        }
    } catch (Throwable $e) {
        error_log('[job_status] uyari esigi okunamadi: ' . $e->getMessage());
    }
    return 3;
}

/**
 * Uyarının gideceği yöneticiler: aktif admin ve manager kullanıcıların e-postaları.
 * @return string[]
 */
function jobStatusAlertRecipients(): array
{
    $emails = [];
    try {
        $pdo = jobStatusDb();
        if ($pdo) {
            $rows = $pdo->query("SELECT email FROM users WHERE is_active = 1 AND role IN ('admin', 'manager') AND email IS NOT NULL AND email <> '' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $email) {
                $email = trim((string)$email);
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[strtolower($email)] = $email;
                }
            }
            $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'mail_admin_email' LIMIT 1");
            $stmt->execute();
            $fallback = trim((string)$stmt->fetchColumn());
            if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL) && !isset($emails[strtolower($fallback)])) {
                $emails[strtolower($fallback)] = $fallback;
            }
        }
    } catch (Throwable $e) {
        error_log('[job_status] uyari alicilari okunamadi: ' . $e->getMessage());
    }
    return array_values($emails);
}

/**
 * Varsayılan uyarı göndericisi: yöneticilere e-posta atar.
 * @param array<string,mixed> $record
 * @param string[] $recipients
 * @return array{ok:bool,error:string}
 */
function jobStatusSendAlertEmail(array $record, array $recipients): array
{
    if (!$recipients) {
        return ['ok' => false, 'error' => 'Yonetici alici e-posta adresi bulunamadi.'];
    }
    $pdo = jobStatusDb();
    if (!$pdo) {
        return ['ok' => false, 'error' => 'Uyari icin veritabani baglantisi kurulamadi.'];
    }
    if (!function_exists('sendMailWithSettings')) {
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'mailer.php';
    }
    $threshold = jobStatusAlertThreshold();
    $name = (string)($record['name'] ?? $record['job_key'] ?? 'Zamanlanmış iş');
    $count = (int)($record['consecutive_failures'] ?? 0);
    $errorText = trim((string)($record['error'] ?? ''));
    if ($errorText === '') {
        $errorText = trim((string)($record['message'] ?? ''));
    }
    $errorText = mb_substr($errorText, 0, 800);
    $finished = (string)($record['finished_at'] ?? '');
    $duration = $record['duration_s'] ?? null;
    $panelUrl = (defined('BASE_URL') ? BASE_URL : '/crm/') . 'modules/admin/jobs.php';

    $subject = '[Proars CRM] Zamanlanmış iş hatası: ' . $name . ' (' . $count . ' kez üst üste)';
    $html = '<p><strong>' . htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</strong> işi üst üste '
        . $count . ' kez hata verdi.</p>'
        . '<ul>'
        . '<li>Uyarı eşiği: ' . $threshold . '</li>'
        . '<li>Son çalışma: ' . htmlspecialchars($finished !== '' ? $finished : '-', ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</li>'
        . '<li>Süre: ' . htmlspecialchars($duration !== null && $duration !== '' ? round((float)$duration, 2) . ' sn' : '-', ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</li>'
        . '<li>Son hata: <code>' . htmlspecialchars($errorText, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</code></li>'
        . '</ul>'
        . '<p>Görev sağlık paneli: <a href="' . htmlspecialchars($panelUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">'
        . htmlspecialchars($panelUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</a></p>';
    $plain = $name . " işi üst üste {$count} kez hata verdi.\n"
        . "Uyarı eşiği: {$threshold}\n"
        . 'Son çalışma: ' . ($finished !== '' ? $finished : '-') . "\n"
        . 'Süre: ' . ($duration !== null && $duration !== '' ? round((float)$duration, 2) . ' sn' : '-') . "\n"
        . "Son hata: {$errorText}\n"
        . "Panel: {$panelUrl}\n";

    try {
        $sent = sendMailWithSettings($pdo, [
            'to'           => $recipients,
            'subject'      => $subject,
            'body'         => $html,
            'alt_body'     => $plain,
            'context'      => 'job_failure_alert',
            'related_type' => 'job',
            'related_id'   => 0,
            'account_id'   => mailResolveDefaultAccountId($pdo),
        ]);
        if ($sent) {
            return ['ok' => true, 'error' => ''];
        }
        $lastError = function_exists('mailLastError') ? (string)mailLastError() : '';
        return ['ok' => false, 'error' => mb_substr($lastError !== '' ? $lastError : 'Uyari e-postasi gonderilemedi.', 0, 500)];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 500)];
    }
}

function jobStatusWriteFile(string $jobKey, array $record): bool
{
    $dir = jobStatusDir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $record['output'] = mb_substr((string)($record['output'] ?? ''), 0, 4000);
    $record['error'] = mb_substr((string)($record['error'] ?? ''), 0, 2000);
    $record['message'] = mb_substr((string)($record['message'] ?? ''), 0, 500);
    $record['alert_error'] = mb_substr((string)($record['alert_error'] ?? ''), 0, 500);

    $path = $dir . DIRECTORY_SEPARATOR . $jobKey . '.json';
    $tmp = $path . '.tmp';
    $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    return @rename($tmp, $path);
}

/**
 * Görev sonucunu kaydeder; ardışık hata sayacını yönetir ve eşik aşılınca
 * yöneticilere bir kez uyarı gönderir.
 *
 * @param array<string,mixed> $data
 * @param callable|null $notifier Test/özel gönderim için: fn(array $record, array $recipients): array{ok:bool,error:string}
 */
function jobStatusRecord(string $jobKey, array $data, ?callable $notifier = null): bool
{
    $definitions = jobStatusDefinitions();
    if (!isset($definitions[$jobKey])) {
        return false;
    }
    $prev = jobStatusRead($jobKey) ?? [];
    $def = $definitions[$jobKey];

    $record = array_merge([
        'job_key'    => $jobKey,
        'name'       => $def['name'],
        'task_name'  => $def['task_name'],
        'schedule'   => $def['schedule'],
        'status'     => 'error',
        'started_at' => null,
        'finished_at' => null,
        'duration_s' => 0.0,
        'exit_code'  => null,
        'message'    => '',
        'error'      => '',
        'output'     => '',
        'consecutive_failures' => 0,
        'last_success_at' => null,
        'last_failure_at' => null,
        'alert_sent_at' => null,
        'alert_error' => '',
    ], $data, [
        'job_key'    => $jobKey,
        'name'       => $def['name'],
        'task_name'  => $def['task_name'],
        'schedule'   => $def['schedule'],
    ]);

    $status = (string)$record['status'];
    $prevCount = max(0, (int)($prev['consecutive_failures'] ?? 0));
    $prevLastSuccess = $prev['last_success_at'] ?? null;
    $prevLastFailure = $prev['last_failure_at'] ?? null;
    $prevAlertSent = $prev['alert_sent_at'] ?? null;
    $prevAlertError = (string)($prev['alert_error'] ?? '');
    if ($prevLastSuccess === null && ($prev['status'] ?? '') === 'success' && !empty($prev['finished_at'])) {
        $prevLastSuccess = $prev['finished_at'];
    }
    if ($prevLastFailure === null && ($prev['status'] ?? '') === 'error' && !empty($prev['finished_at'])) {
        $prevLastFailure = $prev['finished_at'];
    }

    $nowText = date('Y-m-d H:i:s');
    if ($status === 'running') {
        $record['consecutive_failures'] = $prevCount;
        $record['last_success_at'] = $prevLastSuccess;
        $record['last_failure_at'] = $prevLastFailure;
        $record['alert_sent_at'] = $prevAlertSent;
        $record['alert_error'] = $prevAlertError;
        return jobStatusWriteFile($jobKey, $record);
    }

    if ($status === 'error') {
        $record['consecutive_failures'] = $prevCount + 1;
        $record['last_success_at'] = $prevLastSuccess;
        $record['last_failure_at'] = !empty($record['finished_at']) ? (string)$record['finished_at'] : $nowText;
        $record['alert_sent_at'] = $prevAlertSent;
        $record['alert_error'] = $prevAlertError;
    } else {
        $record['consecutive_failures'] = 0;
        $record['last_success_at'] = $status === 'success'
            ? (!empty($record['finished_at']) ? (string)$record['finished_at'] : $nowText)
            : $prevLastSuccess;
        $record['last_failure_at'] = $prevLastFailure;
        $record['alert_sent_at'] = null;
        $record['alert_error'] = '';
    }

    $baseWritten = jobStatusWriteFile($jobKey, $record);

    if ($status === 'error') {
        $threshold = jobStatusAlertThreshold();
        if ($threshold > 0 && $record['consecutive_failures'] >= $threshold && empty($record['alert_sent_at'])) {
            $recipients = jobStatusAlertRecipients();
            try {
                $result = $notifier ? $notifier($record, $recipients) : jobStatusSendAlertEmail($record, $recipients);
                if (!is_array($result)) {
                    $result = ['ok' => false, 'error' => 'Uyari gondericisi gecersiz sonuc dondurdu.'];
                }
                if (!empty($result['ok'])) {
                    $record['alert_sent_at'] = date('Y-m-d H:i:s');
                    $record['alert_error'] = '';
                } else {
                    $record['alert_error'] = mb_substr((string)($result['error'] ?? 'Uyari gonderilemedi.'), 0, 500);
                }
            } catch (Throwable $e) {
                $record['alert_error'] = mb_substr($e->getMessage(), 0, 500);
            }
            $finalWritten = jobStatusWriteFile($jobKey, $record);
            return $baseWritten && $finalWritten;
        }
    }

    return $baseWritten;
}

function jobStatusRead(string $jobKey): ?array
{
    $path = jobStatusDir() . DIRECTORY_SEPARATOR . $jobKey . '.json';
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function jobStatusAll(): array
{
    $rows = [];
    foreach (jobStatusDefinitions() as $key => $def) {
        $row = jobStatusRead($key);
        $base = [
            'job_key'    => $key,
            'name'       => $def['name'],
            'description' => $def['description'],
            'task_name'  => $def['task_name'],
            'schedule'   => $def['schedule'],
            'max_age_minutes' => $def['max_age_minutes'] ?? null,
            'status'     => 'never',
            'started_at' => null,
            'finished_at' => null,
            'duration_s' => null,
            'exit_code'  => null,
            'message'    => 'Henüz çalışmadı.',
            'error'      => '',
            'output'     => '',
            'consecutive_failures' => 0,
            'last_success_at' => null,
            'last_failure_at' => null,
            'alert_sent_at' => null,
            'alert_error' => '',
        ];
        if ($row) {
            $base = array_merge($base, $row);
        }
        $rows[$key] = $base;
    }
    return $rows;
}

/**
 * Tek görevin sağlık özeti.
 * state: idle | running | error | warning | stale | healthy
 * @param array<string,mixed> $job
 * @return array{state:string,label:string,detail:string}
 */
function jobStatusHealth(array $job, ?int $now = null): array
{
    $now = $now ?? time();
    $status = (string)($job['status'] ?? 'never');
    $finished = $job['finished_at'] ?? null;
    $started = $job['started_at'] ?? null;
    $maxAge = isset($job['max_age_minutes']) && $job['max_age_minutes'] !== null ? (int)$job['max_age_minutes'] : 0;

    if ($status === 'never' || (!$finished && !$started)) {
        return ['state' => 'idle', 'label' => 'Henüz çalışmadı', 'detail' => 'Kayıt yok.'];
    }
    if ($status === 'running') {
        if ($started && $maxAge > 0 && ($now - (int)strtotime((string)$started)) > $maxAge * 60) {
            return ['state' => 'stale', 'label' => 'Takılmış olabilir', 'detail' => 'Başladığından beri beklenen süreden fazla geçti.'];
        }
        return ['state' => 'running', 'label' => 'Çalışıyor', 'detail' => 'Görev şu anda çalışıyor.'];
    }
    if ($status === 'error') {
        $count = (int)($job['consecutive_failures'] ?? 0);
        return [
            'state' => 'error',
            'label' => 'Hata',
            'detail' => $count > 1 ? "{$count} kez üst üste hata." : 'Son çalışma hata verdi.',
        ];
    }
    if ($status === 'warning') {
        return ['state' => 'warning', 'label' => 'Uyarı', 'detail' => 'Son çalışma uyarı ile tamamlandı.'];
    }
    if ($status === 'success') {
        $refTs = $finished ? (int)strtotime((string)$finished) : ($started ? (int)strtotime((string)$started) : 0);
        if ($maxAge > 0 && $refTs > 0 && ($now - $refTs) > $maxAge * 60) {
            $ageMin = (int)floor(($now - $refTs) / 60);
            return [
                'state' => 'stale',
                'label' => 'Gecikmiş',
                'detail' => "Son başarı {$ageMin} dk önce; beklenen en fazla {$maxAge} dk.",
            ];
        }
        return ['state' => 'healthy', 'label' => 'Sağlıklı', 'detail' => 'Son çalışma başarılı.'];
    }
    return ['state' => 'warning', 'label' => 'Bilinmiyor', 'detail' => 'Durum okunamadı.'];
}
