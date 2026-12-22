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

 * E-posta HTTP testleri CRM_TEST_BASE_URL adresini kullanır

 * (varsayılan: http://localhost:8080/crm/). Her test kendi geçici QA

 * kullanıcı/verisini oluşturur ve sonunda temizler; çıkış kodu 0 ise tümü geçti.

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

    'email_page_load_guard' => ['label' => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi', 'script' => 'email_page_load_guard_regression.php'],

    'email_outbox' => ['label' => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı', 'script' => 'email_outbox_regression.php'],

    'email_retry' => ['label' => 'E-posta kuyruk retry / backoff / stuck recovery', 'script' => 'email_retry_regression.php'],

    'calls' => ['label' => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama', 'script' => 'calls_regression.php'],
    'soft_delete_permission' => ['label' => 'Soft-delete işleyicileri: yetki, CSRF ve geçerli başarı (calls, customers, quotes, orders, tickets)', 'script' => 'soft_delete_permission_http_regression.php'],
    'save_permission' => ['label' => 'Save isleyicileri: yetki, CSRF ve gecerli basari', 'script' => 'save_permission_http_regression.php'],

    'calls_widget_js' => ['label' => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme', 'script' => 'calls_widget_js_regression.php'],

    'telephony' => ['label' => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme', 'script' => 'telephony_adapter_regression.php'],

    'telephony_worker_lock' => ['label' => 'Santral işçisi tek örnek kilidi: kilit doluysa süreç iş yapmadan çıkar', 'script' => 'telephony_worker_lock_regression.php'],

    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi', 'script' => 'asterisk_ami_variables_regression.php'],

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

    'portal_rbac_revert' => ['label' => 'Portal RBAC geçmiş geri alma: yetki matrisi, kullanıcı rolü ve geçersiz kayıtlar', 'script' => 'portal_rbac_history_revert_regression.php'],

    'portal_seed' => ['label' => 'Portal rol yetkisi varsayılanları: migrate_116 tohumu ile karşılaştırma', 'script' => '../tools/check_portal_role_seed_defaults.php'],

    'portal_seed_defaults' => ['label' => 'Portal tohum varsayılanları: PHP ile migrate_116 karşılaştırması', 'script' => 'portal_seed_defaults_regression.php'],

    'portal_health' => ['label' => 'Admin sağlık sayfası portal rol tohum uyarısı', 'script' => 'portal_health_seed_warning_regression.php'],

    'portal_stale_permissions' => ['label' => 'Portal stale cache: yetki değişikliği anında etkili olur', 'script' => 'portal_stale_permissions_regression.php'],
    'migration_123' => ['label' => 'Migration 123 portal rol varsayılan düzeltmesi', 'script' => 'portal_migration_123_regression.php'],

    'migration_131' => ['label' => 'Migration 131 portal kullanılmayan yetki temizliği', 'script' => 'portal_migration_131_regression.php'],

    'portal_rbac_matrix' => ['label' => 'Portal RBAC HTTP matris: GET/POST/PUT/DELETE yetki ve CSRF', 'script' => 'portal_rbac_matrix_http_regression.php'],

    'portal_ticket_object_access' => ['label' => 'Portal ticket nesne erişimi: başka ticket açma ve not ekleme', 'script' => 'portal_ticket_object_access_http_regression.php'],

    'portal_rbac_compat' => ['label' => 'Portal RBAC geriye dönük uyumluluk: boş rol varsayılanı ve eski oturum', 'script' => 'portal_rbac_compat_regression.php'],

    'portal_profile_update_order' => ['label' => 'Portal profil güncellemede e-posta doğrulama sırası', 'script' => 'portal_profile_update_order_regression.php'],

];



$args = array_slice($argv, 1);



if (in_array('--list', $args, true) || in_array('-h', $args, true)) {

    foreach ($tests as $name => $test) {

        echo "{$name}: {$test['label']}\n";

    }

    exit(0);

}



$selected = [];

$packages = ['email' => ['email', 'email_task', 'email_attachment_cleanup']];



foreach ($args as $arg) {

    if ($arg === 'all') {

        $selected = array_fill_keys(array_keys($tests), true);

        break;

    }

    if (isset($packages[$arg])) {

        foreach ($packages[$arg] as $t) {

            if (isset($tests[$t])) {

                $selected[$t] = true;

            }

        }

        continue;

    }

    if (!isset($tests[$arg])) {

        fwrite(STDERR, "Bilinmeyen test: {$arg}\nGeçerli testler: " . implode(', ', array_keys($tests)) . "\n");

        exit(2);

    }

    $selected[$arg] = true;

}



if (!$selected) {

    $selected = array_fill_keys(array_keys($tests), true);

}



// Use dedicated QA database for tests (never touch live DB).
if (getenv('CRM_DB_NAME') === false) {
    putenv('CRM_DB_NAME=proars_crm_qa');
}
// The test server always uses the QA database. Without this, a single-test
// run fell back to the live DB while a full run used QA, so results differed.
$qaDb = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';

// For a full run, clone the live DB into the QA DB so tests start clean.
$isFullRun = (count($selected) === count($tests));
if ($isFullRun) {
    $liveDb = getenv('CRM_LIVE_DB_NAME') ?: 'proars_crm';
    $dbHost = getenv('CRM_DB_HOST') ?: '127.0.0.1';
    $dbPort = getenv('CRM_DB_PORT') ?: '3307';
    $dbUser = getenv('CRM_DB_USER') ?: 'proars_app';
    $mysqlBin = getenv('CRM_MYSQL_BIN') ?: ((PHP_OS_FAMILY === 'Windows')
        ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
        : 'mysql');
    $dumpBin = getenv('CRM_MYSQLDUMP_BIN') ?: ((PHP_OS_FAMILY === 'Windows')
        ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysqldump.exe'
        : 'mysqldump');
    // Resolve DB password from env, or fall back to local.php.
    $dbPass = getenv('CRM_DB_PASS');
    if ($dbPass === false) {
        $localFile = dirname(__DIR__, 2) . '/crm/config/local.php';
        if (is_file($localFile)) {
            require_once $localFile;
            if (defined('DB_PASS')) { $dbPass = DB_PASS; }
        }
    }
    if ($dbPass === false || $dbPass === '') {
        fwrite(STDERR, "CRM_DB_PASS not set and not found in local.php.
");
        exit(1);
    }
    $optFile = tempnam(sys_get_temp_dir(), 'qa_mysql_');
    file_put_contents($optFile, "[client]
password=" . $dbPass . "
");
    // One dump per process: concurrent runs must not overwrite each other's file.
    $dumpFile = tempnam(sys_get_temp_dir(), 'qa_dump_');
    register_shutdown_function(static function () use ($dumpFile) {
        @unlink($dumpFile);
    });
    // One full run per QA database: a second run would reset the DB under the first.
    $lockFile = sys_get_temp_dir() . '/proars_regression_' . preg_replace('/[^A-Za-z0-9_]/', '_', $qaDb) . '.lock';
    $lockFp = @fopen($lockFile, 'c');
    if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Another regression run is active for {$qaDb}. Wait for it to finish.\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($lockFp) {
        if (is_resource($lockFp)) { flock($lockFp, LOCK_UN); fclose($lockFp); }
    });
    // Baseline (live) table count: the clone must reproduce all of them.
    $liveTableCount = 0;
    try {
        $cntPdo = new PDO('mysql:host=' . $dbHost . ';port=' . $dbPort . ';charset=utf8mb4', $dbUser, $dbPass);
        $cntPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $liveTableCount = (int)$cntPdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $cntPdo->quote($liveDb))->fetchColumn();
    } catch (Throwable $e) { $liveTableCount = 0; }
    echo "Cloning {$liveDb} -> {$qaDb} ...
";
        // Drop + recreate QA DB.
    exec("\"" . $mysqlBin . "\" --defaults-extra-file=\"" . $optFile . "\" -h " . $dbHost . " -P " . $dbPort . " -u " . $dbUser . " -e \"SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci; DROP DATABASE IF EXISTS `" . $qaDb . "`; CREATE DATABASE `" . $qaDb . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\"", $o, $rc);
    if ($rc !== 0) { @unlink($optFile); fwrite(STDERR, "DB drop/create failed
"); exit(1); }
    // Dump live DB to file via proc_open (exec breaks on large output).
    $dumpProc = proc_open(
        '"' . $dumpBin . '" --defaults-extra-file="' . $optFile . '" --single-transaction --quick --skip-triggers --skip-routines --skip-events -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' ' . $liveDb,
        [0 => ['pipe', 'r'], 1 => ['file', $dumpFile, 'w'], 2 => ['pipe', 'w']],
        $dumpPipes
    );
    if (!is_resource($dumpProc)) { @unlink($optFile); fwrite(STDERR, "DB dump failed to start
"); exit(1); }
    fclose($dumpPipes[0]);
    $dumpErr = stream_get_contents($dumpPipes[2]);
    fclose($dumpPipes[2]);
    $rc2 = proc_close($dumpProc);
    // Strip DEFINER (proars_app lacks SUPER) and disable FK checks during import
    // (avoids having to strip CONSTRAINT lines, which corrupts the dump).
    $dumpSql = file_get_contents($dumpFile);
    $dumpSql = preg_replace('/DEFINER\s*=\s*[^*\s]+@[^*\s]+/i', '', $dumpSql);
    $dumpSql = str_replace('SET NAMES utf8mb4 */', 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci */', $dumpSql);
    $dumpSql = str_replace("SET NAMES utf8mb4;", "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;", $dumpSql);
    $dumpSql = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\nUSE `" . $qaDb . "`;\n" . $dumpSql;
    $dumpSql = "SET FOREIGN_KEY_CHECKS=0;
" . $dumpSql . "
SET FOREIGN_KEY_CHECKS=1;
";
    file_put_contents($dumpFile, $dumpSql);
    if ($rc2 !== 0) { @unlink($optFile); @unlink($dumpFile); fwrite(STDERR, "DB dump failed: " . trim($dumpErr) . "
"); exit(1); }
    // Import dump into QA DB via proc_open (avoids shell redirect, which hangs on Windows).
    $importProc = proc_open(
        '"' . $mysqlBin . '" --defaults-extra-file="' . $optFile . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' ' . $qaDb,
        [0 => ['file', $dumpFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $importPipes
    );
    if (!is_resource($importProc)) { @unlink($optFile); @unlink($dumpFile); fwrite(STDERR, "DB import failed to start
"); exit(1); }
    fclose($importPipes[1]);
    $importErr = stream_get_contents($importPipes[2]);
    fclose($importPipes[2]);
    $rc3 = proc_close($importProc);
    @unlink($optFile);
    if ($rc3 !== 0) { fwrite(STDERR, "DB import failed: " . trim($importErr) . "
"); exit(1); }
    $qaTableCount = static function () use ($mysqlBin, $dbHost, $dbPort, $dbUser, $qaDb, $dbPass): int {
        $opt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
        file_put_contents($opt, "[client]\npassword=" . $dbPass . "\n");
        $out = [];
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $opt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = \'' . $qaDb . '\'"', $out, $rc);
        @unlink($opt);
        return $rc === 0 ? (int)($out[0] ?? 0) : -1;
    };
    // Baseline table count: a partial import must never reach the tests.
    $expectedTables = $qaTableCount();
    echo "Clone complete: {$expectedTables} tables (live: {$liveTableCount}).\n\n";
    // Recreate receive-flow trigger (dump skips triggers).
    $trigFile = __DIR__ . '/receive_trigger.sql';
    if (is_file($trigFile)) {
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $optFile . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' ' . $qaDb . ' < "' . $trigFile . '"');
    }
    if ($liveTableCount > 0 && $expectedTables !== $liveTableCount) {
        fwrite(STDERR, "Clone incomplete: {$expectedTables}/{$liveTableCount} tables.\n");
        exit(1);
    }
    if ($expectedTables < 118) {
        fwrite(STDERR, "Clone incomplete: only {$expectedTables} tables (expected at least 118).\n");
        exit(1);
    }
}



$php = [PHP_BINARY];

$ini = php_ini_loaded_file();

if (is_string($ini) && $ini !== '' && is_file($ini)) {

    $php[] = '-c';

    $php[] = $ini;

}



// Tests must use our own server: an external server may point at another DB.
$serverPort = (int)(getenv('CRM_TEST_PORT') ?: 8099);
$serverHost = '127.0.0.1';
$baseUrl = 'http://' . $serverHost . ':' . $serverPort . '/crm/';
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
$probe = @fsockopen($serverHost, $serverPort, $e, $s, 0.2);
if ($probe) {
    fclose($probe);
    fwrite(STDERR, "Port {$serverPort} is already in use. Set CRM_TEST_PORT to a free port.\n");
    exit(1);
}
$serverDescriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']];
$serverProc = proc_open($serverCmd, $serverDescriptors, $serverPipes, $projectRoot, $serverEnv);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "Failed to start built-in PHP server.
");
    exit(1);
}
if (isset($serverPipes[0])) { fclose($serverPipes[0]); }
register_shutdown_function(function () use ($serverProc) {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
});
// Wait for server readiness.
$ready = false;
for ($i = 0; $i < 50; $i++) {
    $fp = @fsockopen($serverHost, $serverPort, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(100000);
}
if (!$ready) {
    fwrite(STDERR, "Built-in PHP server did not become ready.
");
    proc_terminate($serverProc);
    proc_close($serverProc);
    exit(1);
}

echo 'Çalışacak testler: ' . implode(', ', array_keys($selected)) . "\n\n";



$passed = 0;

$failed = 0;

$failedNames = [];

$cwd = dirname(__DIR__, 2);



foreach (array_keys($selected) as $name) {

    $test = $tests[$name];

    $script = $cwd . '/crm/tests/' . $test['script'];

    echo "--- [{$name}] {$test['label']} ---\n";



    if (!is_file($script)) {

        echo "[FAIL] Test dosyası bulunamadı: {$script}\n\n";

        $failed++;

        $failedNames[] = $name;

        continue;

    }



    $command = array_merge($php, [$script]);

    // Reset QA DB to the clean baseline before each test to avoid state leakage.
    if (isset($dumpFile) && is_file($dumpFile)) {
        $resetOpt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
        file_put_contents($resetOpt, "[client]\npassword=" . $dbPass . "\n");
        $resetOk = false;
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $resetOpt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' -e "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci; DROP DATABASE IF EXISTS `' . $qaDb . '`; CREATE DATABASE `' . $qaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"', $ro, $rrc);
        if ($rrc !== 0) { echo "[WARN] DB reset drop/create failed for {$name}: " . implode(' ', $ro) . "\n"; }
        else {
            $rproc = proc_open(
                '"' . $mysqlBin . '" --defaults-extra-file="' . $resetOpt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' ' . $qaDb,
                [0 => ['file', $dumpFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $rpipes
            );
            $rerr = '';
            if (is_resource($rproc)) {
                if (isset($rpipes[1])) fclose($rpipes[1]);
                if (isset($rpipes[2])) { $rerr = trim((string)stream_get_contents($rpipes[2])); fclose($rpipes[2]); }
                $rrcImport = proc_close($rproc);
                $tableCount = $qaTableCount();
                if ($rrcImport === 0 && $rerr === '' && $tableCount === $expectedTables) {
                    $resetOk = true;
                    // Recreate receive-flow trigger (dump skips triggers).
                    $trigFile = __DIR__ . '/receive_trigger.sql';
                    if (is_file($trigFile)) {
                        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $resetOpt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' ' . $qaDb . ' < "' . $trigFile . '"');
                    }
                }
                else { echo "[WARN] DB reset import failed for {$name}: rc={$rrcImport} tables={$tableCount}/{$expectedTables} {$rerr}\n"; }
            }
        }
        @unlink($resetOpt);
        if (!$resetOk) {
            // Stop here: running tests on a partial DB only produces misleading failures.
            fwrite(STDERR, "QA DB reset failed before {$name}; stopping the run.\n");
            exit(1);
        }
    }

    $outLog = sys_get_temp_dir() . '/qa_test_' . $name . '.log';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $outLog, 'w'], 2 => ['file', $outLog, 'a']];

    $proc = proc_open($command, $descriptors, $pipes, $cwd);

    if (!is_resource($proc)) {

        echo "[FAIL] Test başlatılamadı: {$name}\n\n";

        $failed++;

        $failedNames[] = $name;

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

    if ($exitCode === 0) {

        echo "[OK] {$name} testi geçti.\n\n";

        $passed++;

    } else {

        echo "[FAIL] {$name} testi başarısız (çıkış kodu: {$exitCode}).\n\n";

        $failed++;

        $failedNames[] = $name;

    }

}



echo "=== ÖZET ===\n";

echo "Geçen test dosyası: {$passed}\n";

echo "Başarısız test dosyası: {$failed}\n";

if ($failedNames) {

    echo 'Başarısız: ' . implode(', ', $failedNames) . "\n";

    exit(1);

}

exit(0);

