<?php

/**

 * Proars CRM - Regresyon test koşucusu

 *

 * Kullanım:

 *   php crm/tests/run_regression.php              # tüm testler

 *   php crm/tests/run_regression.php email        # e-posta güvenlik + görev yetkisi HTTP paketi

 *   php crm/tests/run_regression.php email_task   # yalnız e-posta görevi oluşturma yetkisi HTTP testi

 *   php crm/tests/run_regression.php secrets      # yalnız parola şifreleme/anahtar rotasyonu

 *   php crm/tests/run_regression.php jobs         # yalnız zamanlanmış iş sağlığı

 *   php crm/tests/run_regression.php portal       # yalnız müşteri portalı RBAC HTTP

 *   php crm/tests/run_regression.php portal_roles # yalnız portal rol seçimi ve rol geçmişi

 *   php crm/tests/run_regression.php calendar_delete # takvimden aktivite silme yetkisi/CSRF

 *   php crm/tests/run_regression.php --list

 *
 * Her test kendi geçici QA kullanıcı/verisini oluşturur ve sonunda
 * temizler; çıkış kodu 0 ise tümü geçti.

 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    header('Content-Type: text/plain; charset=UTF-8');

    echo "This script can only run from the command line.\n";

    exit(1);

}


$tests = [

    'secrets' => ['label' => 'Parola şifreleme ve anahtar sürümleme/rotasyon', 'script' => 'secret_rotation_regression.php'],

    'email' => ['label' => 'E-posta yetki, veri görünürlüğü, CSRF, menü ve İlgili Mailler kartı', 'script' => 'email_security_regression.php'],

    'email_scope' => ['label' => 'E-posta arama kapsamı: klasör/tüm posta sonuçları ve AJAX sayfa parametreleri', 'script' => 'email_scope_regression.php'],

    'email_attachment_cleanup' => ['label' => 'E-posta ek temizliği: kalıcı silmede ek dosyaları temizlenir', 'script' => 'email_attachment_cleanup_regression.php'],

    'email_task' => ['label' => 'E-posta görevi oluşturma yetkisi: manage oluşturur, view kart/form görmez ve POST 403', 'script' => 'email_task_permission_regression.php'],

    'email_sync' => ['label' => 'E-posta senkronizasyon regresyon testi (manuel, otomatik, tekrar kayıt, hata UI)', 'script' => 'email_sync_regression.php'],
    'email_sync_save_failure' => ['label' => 'E-posta senkron kaydetme hatası: CHECK kısıtı ile uid 4 her zaman kaydedilemez; imleç geride kalır (manuel, fake IMAP sunucusu gerekir)', 'script' => 'email_sync_save_failure_regression.php'],

    'email_mime_charset' => ['label' => 'E-posta gövde okuma: eksik/geçersiz charset, UTF-8 ve JSON güvenliği', 'script' => 'email_mime_charset_regression.php'],

    'email_page_load_guard' => ['label' => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi', 'script' => 'email_page_load_guard_regression.php'],

    'email_outbox' => ['label' => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı', 'script' => 'email_outbox_regression.php'],

    'email_retry' => ['label' => 'E-posta kuyruk retry / backoff / stuck recovery', 'script' => 'email_retry_regression.php'],

    'calls' => ['label' => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama', 'script' => 'calls_regression.php'],
    'softphone_smoke' => ['label' => 'WebRTC softphone duman testi: sayfa/varlık, SIP config parolası, CSRF, çağrı yaşam döngüsü', 'script' => 'softphone_smoke_regression.php'],
    'soft_delete_permission' => ['label' => 'Soft-delete işleyicileri: yetki, CSRF ve geçerli başarı (calls, customers, quotes, orders, tickets)', 'script' => 'soft_delete_permission_http_regression.php'],
    'save_permission' => ['label' => 'Save isleyicileri: yetki, CSRF ve gecerli basari', 'script' => 'save_permission_http_regression.php'],

    'calls_widget_js' => ['label' => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme', 'script' => 'calls_widget_js_regression.php'],

    'telephony' => ['label' => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme', 'script' => 'telephony_adapter_regression.php'],

    'telephony_worker_lock' => ['label' => 'Santral işçisi tek örnek kilidi: kilit doluysa süreç iş yapmadan çıkar', 'script' => 'telephony_worker_lock_regression.php'],

    'telephony_worker_connection_log' => ['label' => 'Santral işçisi bağlantı hatası logu: hata bir kez yazılır, tekrar basılmaz', 'script' => 'telephony_worker_connection_log_regression.php'],

    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi', 'script' => 'asterisk_ami_variables_regression.php'],
    'telephony_trunk' => ['label' => 'SIP Trunk originate: trunk kanalı, dış hat öneki ve dahili modu uyumluluğu', 'script' => 'telephony_trunk_regression.php'],
    'telephony_trunk_check' => ['label' => 'Trunk kontrol betiği: sahte AMI/ARI ile JSON ve metin raporu, şifre maskeleme', 'script' => 'telephony_trunk_check_regression.php'],

    'supplier_invoice_null_handling' => ['label' => 'Tedarikçi faturası null değer işleme regresyon testi', 'script' => 'supplier_invoice_null_handling_regression.php'],

    'calendar_delete' => ['label' => 'Takvimden aktivite silme: manage/view yetkisi, CSRF ve takvimden kalkma', 'script' => 'calendar_activity_delete_regression.php'],

    'activities_bulk_cancel' => ['label' => 'Aktivite toplu iptal: etkilenen kayıtlar için audit_log satırları', 'script' => 'activities_bulk_cancel_regression.php'],

    'calendar_permission' => ['label' => 'Takvim ve aktivite none/view/manage HTTP yetki: buton görünürlüğü, 403/405, CSRF', 'script' => 'calendar_activity_permission_http_regression.php'],

    'calendar_token_page' => ['label' => 'Takvim token sayfası: yalnız token sahibinin aktiviteleri, geçersiz token oturuma düşmez', 'script' => 'calendar_token_page_regression.php'],

    'customer_360_timeline' => ['label' => 'Müşteri 360 zaman çizelgesi - tüm entity tipleri', 'script' => 'customer_360_timeline_regression.php'],

    'global_search_entity' => ['label' => 'Global arama - calls, emails, orders entity sonuçları', 'script' => 'global_search_entity_regression.php'],

    'sla_breach_email' => ['label' => 'SLA ihlal e-posta bildirimleri - assignee ve yönetici', 'script' => 'sla_breach_email_regression.php'],

    'customer_360' => ['label' => 'Müşteri 360 görünüm sayfası yükleme ve deep link çözümlenmesi', 'script' => 'customer_360_regression.php'],

    'global_search' => ['label' => 'Global arama sayfası yükleme ve deep link çözümlenmesi', 'script' => 'global_search_regression.php'],

    'dashboard' => ['label' => 'Dashboard HTTP ve PHP hata kontrolü', 'script' => 'dashboard_regression.php'],

    'permission_matrix_rollback' => ['label' => 'İzin matrisi geçmiş kaydı başarısız olunca geri alma', 'script' => 'portal_permission_matrix_rollback_regression.php'],

    'jobs' => ['label' => 'Zamanlanmış iş sağlığı ve yönetici uyarısı', 'script' => 'job_health_regression.php'],

    'portal' => ['label' => 'Müşteri portalı RBAC: admin/editor/viewer GET ve CSRF jetonlu POST/PUT/DELETE erişimleri', 'script' => 'portal_rbac_http_regression.php'],

    'portal_roles' => ['label' => 'Müşteri portalı rol seçimi, user_role geçmişi ve geri alma', 'script' => 'portal_role_history_regression.php'],

    'portal_rbac_audit_trail' => ['label' => 'Portal rol/yetki denetim izi: kim, eski/yeni değer, zaman, IP ve yönetici görünümü', 'script' => 'portal_rbac_audit_trail_http_regression.php'],

    'portal_rbac_revert' => ['label' => 'Portal RBAC geçmiş geri alma: yetki matrisi, kullanıcı rolü ve geçersiz kayıtlar', 'script' => 'portal_rbac_history_revert_regression.php'],

    'portal_seed' => ['label' => 'Portal rol yetkisi varsayılanları: migrate_116 tohumu ile karşılaştırma', 'script' => '../tools/check_portal_role_seed_defaults.php'],

    'portal_seed_defaults' => ['label' => 'Portal tohum varsayılanları: PHP ile migrate_116 karşılaştırması', 'script' => 'portal_seed_defaults_regression.php'],

    'portal_rbac_catalog' => ['label' => 'Portal RBAC katalog tutarlılığı: modül, yetki, menü, düğme, tohum ve test kaynakları', 'script' => 'portal_rbac_catalog_regression.php'],

    'portal_health' => ['label' => 'Admin sağlık sayfası portal rol tohum uyarısı', 'script' => 'portal_health_seed_warning_regression.php'],

    'portal_stale_permissions' => ['label' => 'Portal stale cache: yetki değişikliği anında etkili olur', 'script' => 'portal_stale_permissions_regression.php'],

    'portal_active_session_changes' => ['label' => 'Portal aktif oturum: rol düzenleme, yetki matrisi ve hesap devre dışı anında etkili olur', 'script' => 'portal_active_session_changes_http_regression.php'],
    'migration_123' => ['label' => 'Migration 123 portal rol varsayılan düzeltmesi', 'script' => 'portal_migration_123_regression.php'],

    'migration_131' => ['label' => 'Migration 131 portal kullanılmayan yetki temizliği', 'script' => 'portal_migration_131_regression.php'],

    'portal_rbac_matrix' => ['label' => 'Portal RBAC HTTP matris: GET/POST/PUT/DELETE yetki ve CSRF', 'script' => 'portal_rbac_matrix_http_regression.php'],
    'portal_permission_matrix_concurrency' => ['label' => 'Portal yetki matrisi eşzamanlı kaydetme: eski sürüm reddedilir', 'script' => 'portal_permission_matrix_concurrency_http_regression.php'],

    'portal_ticket_object_access' => ['label' => 'Portal ticket nesne erişimi: başka ticket açma ve not ekleme', 'script' => 'portal_ticket_object_access_http_regression.php'],

    'portal_cross_customer_id' => ['label' => 'Portal müşteriler arası ID erişimi: ticket, sipariş, teklif, sözleşme ve ekler', 'script' => 'portal_cross_customer_id_access_http_regression.php'],

    'portal_rbac_compat' => ['label' => 'Portal RBAC geriye dönük uyumluluk: boş rol varsayılanı ve eski oturum', 'script' => 'portal_rbac_compat_regression.php'],

    'portal_profile_update_order' => ['label' => 'Portal profil güncellemede e-posta doğrulama sırası', 'script' => 'portal_profile_update_order_regression.php'],

];

$args = array_slice($argv, 1);

// Parse parallel execution options.
$parallel = (int)(getenv('CRM_PARALLEL') ?: 1);
if ($parallel < 1) { $parallel = 1; }
$workerId = null;
$workerTests = null;
$filteredArgs = [];
foreach ($args as $arg) {
    if (preg_match('/^--parallel=(\d+)$/', $arg, $m)) {
        $parallel = max(1, (int)$m[1]);
        continue;
    }
    if (preg_match('/^--worker=(\d+)$/', $arg, $m)) {
        $workerId = (int)$m[1];
        continue;
    }
    if (preg_match('/^--tests=(.+)$/', $arg, $m)) {
        $workerTests = explode(',', $m[1]);
        continue;
    }
    $filteredArgs[] = $arg;
}
$args = $filteredArgs;

// Parse arguments.
// Handle --list / -h before filtering.
$changedMode = in_array('--changed', $args, true);
$showList = in_array('--list', $args, true) || in_array('-h', $args, true);
$args = array_values(array_filter($args, function ($a) {
    return $a !== '--list' && $a !== '-h' && $a !== '--changed' && strpos($a, '--') !== 0;
}));

if ($showList) {

    foreach ($tests as $name => $test) {

        echo "{$name}: {$test['label']}\n";

    }

    exit(0);

}

$selected = [];
foreach ($args as $arg) {

    if ($arg === 'all') {

        $selected = array_fill_keys(array_keys($tests), true);

        break;

    }

    if (!isset($tests[$arg])) {

        fwrite(STDERR, "Bilinmeyen test: {$arg}\nGeçerli testler: " . implode(', ', array_keys($tests)) . "\n");

        exit(2);

    }

    $selected[$arg] = true;

}

if (!$selected && !$changedMode) {

    $selected = array_fill_keys(array_keys($tests), true);

}

// --changed mode: run only tests affected by git-changed files.
if ($changedMode) {
    $mapFile = __DIR__ . '/test_file_map.json';
    $fileMap = is_file($mapFile) ? json_decode((string)file_get_contents($mapFile), true) : [];
    if (!is_array($fileMap)) { $fileMap = []; }

    $reverseMap = [];
    foreach ($fileMap as $testName => $files) {
        foreach ($files as $f) {
            $reverseMap[$f][] = $testName;
        }
    }

    $changedFiles = [];
    exec('git diff --name-only HEAD 2>NUL', $changedFiles);
    if (empty($changedFiles)) {
        exec('git diff --name-only --cached 2>NUL', $changedFiles);
    }
    if (empty($changedFiles)) {
        exec('git diff --name-only HEAD~1 2>NUL', $changedFiles);
    }

    // Filter out warning lines (Windows git emits LF/CRLF warnings).
    $changedFiles = array_values(array_filter($changedFiles, function ($line) {
        $line = trim($line);
        return $line !== '' && strpos($line, 'warning:') !== 0;
    }));

    $affected = [];
    foreach ($changedFiles as $cf) {
        $cf = trim($cf);
        if ($cf === '') { continue; }
        if (isset($reverseMap[$cf])) {
            foreach ($reverseMap[$cf] as $t) {
                $affected[$t] = true;
            }
        }
    }
    // Fallback: if no mapping found, run all tests.
    if (empty($affected) && !empty($changedFiles)) {
        $affected = array_fill_keys(array_keys($tests), true);
    }
    if (empty($affected)) {
        echo "No affected tests found for changed files.
";
        exit(0);
    }
    $selected = $affected;
    echo "Changed files: " . implode(', ', $changedFiles) . "
";
    echo "Affected tests: " . implode(', ', array_keys($selected)) . "

";
}

// Deterministic sharding: hash the test name so adding/removing tests
// does not reshuffle which shard runs which test.
$shardIndex = getenv('CRM_SHARD_INDEX');
$shardTotal = getenv('CRM_SHARD_TOTAL');
if ($shardIndex !== false && $shardTotal !== false) {
    $shardIndex = (int)$shardIndex;
    $shardTotal = (int)$shardTotal;
    if ($shardTotal > 1) {
        foreach (array_keys($selected) as $name) {
            if (crc32($name) % $shardTotal !== $shardIndex) {
                unset($selected[$name]);
            }
        }
    }
}

// Worker mode: override selected tests.
if ($workerId !== null) {
    if ($workerTests !== null) {
        $selected = [];
        foreach ($workerTests as $t) {
            if (isset($tests[$t])) {
                $selected[$t] = true;
            }
        }
    }
    if (!$selected) {
        $selected = array_fill_keys(array_keys($tests), true);
    }
}

// Coordinator mode: spawn parallel workers and collect results.
if ($workerId === null && $parallel > 1) {
    $testNames = array_keys($selected);
    $chunks = array_chunk($testNames, (int)ceil(count($testNames) / $parallel));
    $workers = [];
    $resultFiles = [];
    $failedWorkers = [];
    $phpIni = php_ini_loaded_file();
    foreach ($chunks as $i => $chunk) {
        if (empty($chunk)) {
            continue;
        }
        $resultFile = sys_get_temp_dir() . '/qa_worker_' . $i . '_' . getmypid() . '.json';
        $resultFiles[$i] = $resultFile;
        @unlink($resultFile);
        $cmd = [PHP_BINARY];
        if (is_string($phpIni) && $phpIni !== '' && is_file($phpIni)) {
            $cmd[] = '-c';
            $cmd[] = $phpIni;
        }
        $cmd[] = __FILE__;
        $cmd[] = '--worker=' . $i;
        $cmd[] = '--tests=' . implode(',', $chunk);
        $cmd[] = '--parallel=' . $parallel;
        foreach ($filteredArgs as $a) {
            $cmd[] = $a;
        }
        $env = getenv() ?: [];
        $env['CRM_WORKER_RESULT_FILE'] = $resultFile;
        $env['CRM_DB_NAME'] = (getenv('CRM_DB_NAME') ?: 'proars_crm_qa') . '_w' . $i;
        $port = 8099 + $i;
        $env['CRM_TEST_PORT'] = (string)$port;
        $logFile = sys_get_temp_dir() . '/qa_worker_' . $i . '.log';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__, 2), $env);
        if (!is_resource($proc)) {
            echo "[FAIL] Worker {$i} failed to start. Check {$logFile}
";
            $failedWorkers[] = $i;
            foreach ($chunk as $t) { $allFailedNames[] = $t; }
            $totalFailed += count($chunk);
            continue;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) { fclose($pipes[0]); }
        $workers[$i] = $proc;
    }

    foreach ($workers as $i => $proc) {
        proc_close($proc);
    }

    $totalPassed = 0;
    $totalFailed = 0;
    $allFailedNames = [];
    $allJunit = [];
    foreach ($resultFiles as $i => $rf) {
        if (!is_file($rf)) {
            echo "[FAIL] Worker {$i} produced no result file (crashed?). Check " . sys_get_temp_dir() . "/qa_worker_{$i}.log
";
            $failedWorkers[] = $i;
            foreach ($chunks[$i] ?? [] as $t) { $allFailedNames[] = $t; }
            $totalFailed += count($chunks[$i] ?? []);
            continue;
        }
        $raw = (string)file_get_contents($rf);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            echo "[FAIL] Worker {$i} produced invalid JSON. Check " . sys_get_temp_dir() . "/qa_worker_{$i}.log
";
            $failedWorkers[] = $i;
            foreach ($chunks[$i] ?? [] as $t) { $allFailedNames[] = $t; }
            $totalFailed += count($chunks[$i] ?? []);
            @unlink($rf);
            continue;
        }
        $totalPassed += $data['passed'] ?? 0;
        $totalFailed += $data['failed'] ?? 0;
        $allFailedNames = array_merge($allFailedNames, $data['failedNames'] ?? []);
        foreach ($data['junit'] ?? [] as $jr) {
            $allJunit[] = $jr;
        }
        @unlink($rf);
    }

    if (!empty($failedWorkers)) {
        echo "Failed workers: " . implode(', ', $failedWorkers) . "
";
    }

    $junitFile = getenv('CRM_JUNIT_FILE');
    if ($junitFile !== false && $junitFile !== '') {
        $doc = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><testsuites/>');
        $suite = $doc->addChild('testsuite');
        $suite->addAttribute('name', 'proars_regression');
        $suite->addAttribute('tests', (string)count($allJunit));
        $suite->addAttribute('failures', (string)$totalFailed);
        foreach ($allJunit as $jr) {
            $case = $suite->addChild('testcase');
            $case->addAttribute('name', $jr['name']);
            if (!($jr['passed'] ?? false)) {
                $case->addChild('failure')->addAttribute('message', 'exit code non-zero');
            }
        }
        @file_put_contents($junitFile, $doc->asXML());
    }

    echo "=== SURE TABLOSU ===
";
    $sorted = $allJunit;
    usort($sorted, static function ($a, $b) { return ($b['duration'] ?? 0) <=> ($a['duration'] ?? 0); });
    foreach ($sorted as $jr) {
        printf("%-40s %8.1f ms %s
", $jr['name'], $jr['duration'] ?? 0, ($jr['passed'] ?? false) ? 'OK' : 'FAIL');
    }
    echo "
";

    echo "=== OZET ===
";
    echo "Gecen test dosyasi: {$totalPassed}
";
    echo "Basarisiz test dosyasi: {$totalFailed}
";
    if ($allFailedNames) { echo "Basarisiz: " . implode(", ", $allFailedNames) . "
"; }
    exit($totalFailed > 0 ? 1 : 0);
}

// Use a dedicated per-run QA database so parallel runs cannot reset each other.
$baseDb = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';
$baseDb = preg_replace('/[^A-Za-z0-9_]/', '_', $baseDb);
if ($baseDb === '') {
    $baseDb = 'proars_crm_qa';
}
$runSuffix = '_' . getmypid() . '_' . bin2hex(random_bytes(3));
$qaDb = substr($baseDb, 0, 64 - strlen($runSuffix)) . $runSuffix;
putenv('CRM_DB_NAME=' . $qaDb);

// Resolve PHP binary + ini for server and test execution.
$php = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '' && is_file($ini)) {
    $php[] = '-c';
    $php[] = $ini;
}
// Each run starts from a clean per-run QA database built from schema_fresh.sql + migrations.
$dbHost = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('CRM_DB_PORT') ?: '3307';
$dbUser = getenv('CRM_DB_USER') ?: 'proars_app';
$mysqlBin = getenv('CRM_MYSQL_BIN') ?: ((PHP_OS_FAMILY === 'Windows')
    ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
    : 'mysql');
// Resolve DB passwords from env, or fall back to local.php.
$dbPass = getenv('CRM_DB_PASS');
$adminUser = getenv('CRM_DB_ADMIN_USER') ?: 'root';
$adminPass = getenv('CRM_DB_ADMIN_PASS');
if ($dbPass === false || $adminPass === false) {
    $localFile = dirname(__DIR__, 2) . '/crm/config/local.php';
    if (is_file($localFile)) {
        require_once $localFile;
        if ($dbPass === false && defined('DB_PASS')) { $dbPass = DB_PASS; }
        if ($adminPass === false && defined('MYSQL_ROOT_PASS')) { $adminPass = MYSQL_ROOT_PASS; }
    }
}
if ($dbPass === false || $dbPass === '') {
    fwrite(STDERR, "CRM_DB_PASS not set and not found in local.php.
");
    exit(1);
}
if ($adminPass === false) {
    $adminPass = '';
}

require_once __DIR__ . '/qa_db_helper.php';

// Register cleanup on shutdown so the per-run database is dropped even on fatal errors.
register_shutdown_function(static function () use ($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb): void {
    qaCleanupDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb);
});

if ($adminPass === '') {
    fwrite(STDERR, "CRM_DB_ADMIN_PASS is not set (no MYSQL_ROOT_PASS in local.php).
");
    fwrite(STDERR, "Each run creates a new QA database. Set CRM_DB_ADMIN_PASS or define MYSQL_ROOT_PASS in local.php.
");
    exit(1);
}
if (!qaProvisionDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $qaDb)) {
    fwrite(STDERR, "QA DB provision failed.
");
    exit(1);
}
echo "QA DB: {$qaDb}\n";
echo "Building QA DB from baseline schema ...\n";
if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb, $php)) {
        fwrite(STDERR, "QA DB build failed.\n");
        exit(1);
    }
echo "QA DB ready.\n\n";

// Tests must use our own server: an external server may point at another DB.
$serverHost = '127.0.0.1';
$defaultPort = 8099;
$serverPort = (int)(getenv('CRM_TEST_PORT') ?: $defaultPort);

$baseUrl = 'http://' . $serverHost . ':' . $serverPort . '/crm/';
putenv('CRM_TEST_PORT=' . $serverPort);
putenv('CRM_TEST_BASE_URL=' . $baseUrl);
echo "=== Proars CRM Regresyon Testleri ===\n";

echo "PHP: " . PHP_BINARY . "\n";

echo "HTTP tabanı: {$baseUrl}\n";

// Start our own built-in PHP server on the QA database.
$projectRoot = dirname(__DIR__, 2);
$serverLog = sys_get_temp_dir() . '/proars_regression_server.log';
$serverCmd = $php;
$serverCmd[] = '-S';
$serverCmd[] = $serverHost . ':' . $serverPort;
$serverCmd[] = '-t';
$serverCmd[] = $projectRoot;
$serverEnv = getenv() ?: [];
$serverEnv['CRM_DB_NAME'] = $qaDb;
$serverProc = null;
$stopServer = static function () use (&$serverProc): void {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    $serverProc = null;
};
$startServer = static function () use (&$serverProc, $serverCmd, $serverHost, $serverPort, $projectRoot, $serverLog, $serverEnv): bool {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']];
    $pipes = [];
    $serverProc = proc_open($serverCmd, $descriptors, $pipes, $projectRoot, $serverEnv);
    if (!is_resource($serverProc)) {
        $serverProc = null;
        return false;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) { fclose($pipes[0]); }
    for ($i = 0; $i < 10; $i++) {
        $fp = @fsockopen($serverHost, $serverPort, $errno, $errstr, 0.2);
        if ($fp) { fclose($fp); return true; }
        usleep(100000);
    }
    proc_terminate($serverProc);
    proc_close($serverProc);
    $serverProc = null;
    return false;
};
register_shutdown_function($stopServer);

if (!$startServer()) {
    fwrite(STDERR, "Could not start built-in PHP server on {$serverHost}:{$serverPort} (port busy or startup failed)\n");
    exit(1);
}

// Start the fake IMAP server for the sync-save-failure test on demand.
$fakeImapPort = 9145;
$fakeImapProc = null;
$fakeImapReady = false;
$ensureFakeImap = static function () use (&$fakeImapProc, &$fakeImapReady, $fakeImapPort): bool {
    $probe = @fsockopen('127.0.0.1', $fakeImapPort, $errno, $errstr, 0.3);
    if ($probe) {
        fclose($probe);
        $fakeImapReady = true;
        return true;
    }
    if ($fakeImapReady) {
        // Previous fixture process is gone; clean it up and start again.
        $fakeImapReady = false;
        if (is_resource($fakeImapProc)) {
            @proc_terminate($fakeImapProc);
            @proc_close($fakeImapProc);
        }
        $fakeImapProc = null;
    }
    $pythonCandidates = [];
    $envPython = getenv('CRM_PYTHON_BIN');
    if ($envPython !== false && $envPython !== '') { $pythonCandidates[] = [$envPython]; }
    if (PHP_OS_FAMILY === 'Windows') {
        $pythonCandidates[] = ['python'];
        $pythonCandidates[] = ['python3'];
        $pythonCandidates[] = ['py', '-3'];
    } else {
        $pythonCandidates[] = ['python3'];
        $pythonCandidates[] = ['python'];
    }
    $imapScript = __DIR__ . '/fake_imap_server.py';
    $imapLog = sys_get_temp_dir() . '/fake_imap.log';
    foreach ($pythonCandidates as $pyCmd) {
        $fakeImapCmd = array_merge($pyCmd, [$imapScript, (string)$fakeImapPort]);
        $proc = @proc_open($fakeImapCmd, [0 => ['pipe', 'r'], 1 => ['file', $imapLog, 'w'], 2 => ['file', $imapLog, 'a']], $imapPipes);
        if (!is_resource($proc)) { continue; }
        if (isset($imapPipes[0]) && is_resource($imapPipes[0])) { fclose($imapPipes[0]); }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $fakeImapPort, $errno, $errstr, 0.2);
            if ($probe) {
                fclose($probe);
                $fakeImapReady = true;
                break;
            }
            usleep(100000);
        }
        if ($fakeImapReady) {
            $fakeImapProc = $proc;
            return true;
        }
        @proc_terminate($proc);
        @proc_close($proc);
    }
    return false;
};
if (isset($selected['email_sync_save_failure'])) {
    $ensureFakeImap();
}

echo 'Çalışacak testler: ' . implode(', ', array_keys($selected)) . "\n\n";

$passed = 0;

$failed = 0;

$failedNames = [];

$junitResults = [];

$cwd = dirname(__DIR__, 2);
$isFirstTest = true;

foreach (array_keys($selected) as $name) {

    $test = $tests[$name];

    $script = $cwd . '/crm/tests/' . $test['script'];

    echo "--- [{$name}] {$test['label']} ---\n";

    if ($name === 'email_sync_save_failure' && !$ensureFakeImap()) {
        echo "[SKIP] Sahte IMAP sunucusu 127.0.0.1:{$fakeImapPort} başlatılamadı; test atlandı.\n\n";
        continue;
    }

    $testStart = microtime(true);
    if (!is_file($script)) {

        echo "[FAIL] Test dosyası bulunamadı: {$script}\n\n";

        $failed++;

        $failedNames[] = $name;
        $junitResults[] = ['name' => $name, 'passed' => false, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];

        continue;

    }

    $command = array_merge($php, [$script]);

    // Rebuild the clean baseline before later tests so their rows cannot leak forward.
    if (!$isFirstTest) {
    if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb, $php)) {
            fwrite(STDERR, "QA DB rebuild failed before {$name}; stopping the run.\n");
        exit(1);
        }
    }
    $isFirstTest = false;

    $outLog = sys_get_temp_dir() . '/qa_test_' . $name . '.log';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $outLog, 'w'], 2 => ['file', $outLog, 'a']];

    $testEnv = getenv() ?: [];
    $testEnv['CRM_DB_NAME'] = $qaDb;
    $testEnv['CRM_TEST_BASE_URL'] = $baseUrl;
    $proc = proc_open($command, $descriptors, $pipes, $cwd, $testEnv);

    if (!is_resource($proc)) {

        echo "[FAIL] Test başlatılamadı: {$name}\n\n";

        $failed++;

        $failedNames[] = $name;
        $junitResults[] = ['name' => $name, 'passed' => false, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];

        continue;

    }

    if (isset($pipes[0]) && is_resource($pipes[0])) {

        fclose($pipes[0]);

    }

    // Wait for the child with a per-test timeout so one hang/crash cannot stall the suite.
    $timeout = 180;
    $start = time();
    $exitCode = null;
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }
        if (time() - $start >= $timeout) {
            proc_terminate($proc);
            usleep(200000);
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, 9);
            }
            $exitCode = 124;
            break;
        }
        usleep(200000);
    }
    if (is_resource($proc)) {
        proc_close($proc);
    }

    // Echo captured child output so failures are visible.
    if (is_file($outLog)) {
        $childOut = file_get_contents($outLog);
        if (is_string($childOut) && trim($childOut) !== '') {
            echo $childOut;
            if (!str_ends_with($childOut, "
")) { echo "
"; }
        }
        @unlink($outLog);
    }

    if ($exitCode === 0 && str_starts_with(trim((string)($childOut ?? '')), '[SKIP]')) {
        echo "[SKIP] {$name} testi atlandı.\n\n";
        continue;
    }

    if ($exitCode === 0) {

        echo "[OK] {$name} testi geçti.\n\n";

        $passed++;
        $junitResults[] = ['name' => $name, 'passed' => true, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
    } else {

        echo "[FAIL] {$name} testi başarısız (çıkış kodu: {$exitCode}).\n\n";

        $failed++;

        $failedNames[] = $name;
        $junitResults[] = ['name' => $name, 'passed' => false, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
    }

}

// Emit JUnit XML for CI test reporters when CRM_JUNIT_FILE is set.
$junitFile = getenv('CRM_JUNIT_FILE');
if ($junitFile !== false && $junitFile !== '') {
    $doc = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><testsuites/>');
    $suite = $doc->addChild('testsuite');
    $suite->addAttribute('name', 'proars_regression');
    $suite->addAttribute('tests', (string) count($junitResults));
    $suite->addAttribute('failures', (string) $failed);
    foreach ($junitResults as $jr) {
        $case = $suite->addChild('testcase');
        $case->addAttribute('name', $jr['name']);
        if (!$jr['passed']) {
            $case->addChild('failure')->addAttribute('message', 'exit code non-zero');
        }
    }
    @file_put_contents($junitFile, $doc->asXML());
}

if (is_resource($fakeImapProc ?? null)) {
    proc_terminate($fakeImapProc);
    proc_close($fakeImapProc);
}

echo "=== SURE TABLOSU ===\n";
$sorted = $junitResults;
usort($sorted, static function ($a, $b) { return ($b['duration'] ?? 0) <=> ($a['duration'] ?? 0); });
foreach ($sorted as $jr) {
    printf("%-40s %8.1f ms %s
", $jr['name'], $jr['duration'] ?? 0, $jr['passed'] ? 'OK' : 'FAIL');
}
echo "
";

echo "=== ÖZET ===\n";

echo "Geçen test dosyası: {$passed}
";
echo "Başarısız test dosyası: {$failed}
";
if ($failedNames) { echo "Başarısız: " . implode(", ", $failedNames) . "
"; }

// Worker mode: write results to file for coordinator collection.
if ($workerId !== null) {
    $resultFile = getenv('CRM_WORKER_RESULT_FILE');
    if ($resultFile !== false && $resultFile !== '') {
        $workerData = [
            'passed' => $passed,
            'failed' => $failed,
            'failedNames' => $failedNames,
            'junit' => $junitResults,
        ];
        @file_put_contents($resultFile, json_encode($workerData));
    }
}

exit($failed > 0 ? 1 : 0);
