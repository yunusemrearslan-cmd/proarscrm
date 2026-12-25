<?php

/**
 * Proars CRM - Regresyon test koşucusu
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

function qaLeakCount(string $dbHost, string $dbPort, string $dbUser, string $dbPass, string $qaDb): int
{
    try {
        $dsn = "mysql:host=" . $dbHost . ";port=" . $dbPort . ";dbname=" . $qaDb . ";charset=utf8mb4";
        $pdo = new PDO($dsn, $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $sql = "SELECT (SELECT COUNT(*) FROM users WHERE username = 'qa_admin') + (SELECT COUNT(*) FROM customers WHERE email = 'qa1@example.invalid') + (SELECT COUNT(*) FROM quotes WHERE quote_no = 'QA-QUOTE-1')";
        return (int)$pdo->query($sql)->fetchColumn();
    } catch (Throwable $e) {
        fwrite(STDERR, "QA leak check DB error: " . $e->getMessage() . "
");
        return -1;
    }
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
    'telephony_worker_db_reconnect' => ['label' => 'Santral işçisi veritabanı kopma/yeniden bağlanma: tek log, tekrar yok, çalışmaya devam', 'script' => 'telephony_worker_db_reconnect_regression.php'],
    'telephony_worker_health_check' => ['label' => 'Santral işçisi --health-check: kilit yok, bayat/ileri tarihli kayıt, veritabanı yok ve sağlıklı durum (salt okunur QA)', 'script' => 'telephony_worker_health_check_regression.php'],
    'telephony_health_contract' => ['label' => 'Santral sağlık kontrolü çıktı sözleşmesi ve uyarı kanalı: ayrı uyarılar, tekrar azaltma, toparlanma', 'script' => 'telephony_health_contract_regression.php'],
    'telephony_preflight' => ['label' => 'Santral salt okunur ön kontrol: DNS, TCP, AMI, ARI ve WebSocket erişimi', 'script' => 'telephony_preflight_regression.php'],
    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi', 'script' => 'asterisk_ami_variables_regression.php'],
    'telephony_trunk' => ['label' => 'SIP Trunk originate: trunk kanalı, dış hat öneki ve dahili modu uyumluluğu', 'script' => 'telephony_trunk_regression.php'],
    'telephony_trunk_check' => ['label' => 'Trunk kontrol betiği: sahte AMI/ARI ile JSON ve metin raporu, şifre maskeleme', 'script' => 'telephony_trunk_check_regression.php'],
    'telephony_trunk_check_failure' => ['label' => 'Trunk kontrolü kısmi/yavaş hata senaryoları: kimlik, zaman aşımı, bozuk JSON, gizli bilgi maskesi', 'script' => 'telephony_trunk_check_failure_regression.php'],
    'supplier_invoice_null_handling' => ['label' => 'Tedarikçi faturası null değer işleme regresyon testi', 'script' => 'supplier_invoice_null_handling_regression.php'],
    'calendar_delete' => ['label' => 'Takvimden aktivite silme: manage/view yetkisi, CSRF ve takvimden kalkma', 'script' => 'calendar_activity_delete_regression.php'],
    'activities_bulk_cancel' => ['label' => 'Aktivite toplu iptal: etkilenen kayıtlar için audit_log satırları', 'script' => 'activities_bulk_cancel_regression.php'],
    'audit_cli_user_agent' => ['label' => 'CLI/Sistem auditLog kaydı user_agent işaretleyicileri', 'script' => 'audit_cli_user_agent_regression.php'],
    'activities_bulk_ids' => ['label' => 'Aktivite toplu işlem kimlikleri: geçerli, tekrar, boş ve geçersiz değerler', 'script' => 'activities_bulk_ids_regression.php'],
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
$analyze = false;
if (in_array("--analyze", $argv, true)) { $analyze = true; }

$analyze = false;
if (in_array("--analyze", $argv, true)) { $analyze = true; }
// Analyze mode: parse qa_test_history.json and show per-test failure rates
if ($analyze) {
    $historyFile = null;
    if (in_array("--analyze", $argv, true)) {
        foreach ($args as $idx => $arg) {
            if ($arg === "--analyze" && isset($args[$idx+1])) {
                $historyFile = $args[$idx+1];
                break;
            }
        }
    }
    $historyFile = $historyFile ?: (getenv("CRM_TEST_HISTORY_FILE") ?: sys_get_temp_dir() . "/qa_test_history.json");
    if (is_file($historyFile)) {
        $history = json_decode(file_get_contents($historyFile), true);
        if (is_array($history) && count($history) > 0) {
            $testCounts = [];
            foreach ($history as $run) {
                if (is_array($run) && isset($run["failed_tests"]) && is_array($run["failed_tests"])) {
                    foreach ($run["failed_tests"] as $test) {
                        if (!isset($testCounts[$test])) {
                            $testCounts[$test] = ["failures" => 0, "total" => 0];
                        }
                        $testCounts[$test]["failures"]++;
                        $testCounts[$test]["total"]++;
                    }
                }
            }
            $rates = [];
            foreach ($testCounts as $test => $counts) {
                $rate = $counts["total"] > 0 ? ($counts["failures"] / $counts["total"] * 100) : 0;
                $rates[$test] = [
                    "failures" => $counts["failures"],
                    "total" => $counts["total"],
                    "rate" => round($rate, 2)
                ];
            }
            arsort($rates);
            echo "=== Per-test failure rates (sorted by most intermittent) ===
";
            echo sprintf("%-30s %6s %7s %8s
", "Test", "Fail", "Total", "Rate %");
            foreach ($rates as $test => $data) {
                echo sprintf("%-30s %6s %7s %8.2f
", $test, $data["failures"], $data["total"], $data["rate"]);
            }
            echo "
Total runs analyzed: " . count($history) . "
";
            exit(0);
        } else {
            echo "No history data found in $historyFile
";
            exit(1);
        }
    }
}

// Handle --list / -h early.
if (in_array('--list', $args, true) || in_array('-h', $args, true)) {
    foreach ($tests as $name => $test) {
        echo "{$name}: {$test['label']}
";
    }
    exit(0);
}

// Filter out flags.
$failFast = in_array('--fail-fast', $argv, true);
$args = array_values(array_filter($args, function ($a) {
    return strpos($a, '--') !== 0;
}));

$selected = [];
foreach ($args as $arg) {
    if (!isset($tests[$arg])) {
        fwrite(STDERR, "Bilinmeyen test: {$arg}\nGeçerli testler: " . implode(', ', array_keys($tests)) . "\n");
        exit(2);
    }
    $selected[$arg] = true;
}

if (!$selected) {
    $selected = array_fill_keys(array_keys($tests), true);
}

// Apply shard filtering if CRM_SHARD_INDEX and CRM_SHARD_TOTAL are set (4-shard matrix)
$shardIndex = getenv('CRM_SHARD_INDEX') ?: 0;
$shardTotal = getenv('CRM_SHARD_TOTAL') ?: 1;
if ($shardTotal > 1) {
    $shard = ($shardIndex % $shardTotal) + 1; // 1-based shard number
    $shardTests = [];
    foreach ($selected as $name => $_) {
        // Distribute tests shard-by-shard using hash of test key
        $hash = abs(hash($name) % $shardTotal) + 1;
        if ($hash === $shard) {
            $shardTests[$name] = true;
        }
    }
    $selected = $shardTests ?: $selected;
}

// Verify selected test scripts exist before any setup or test runs.
$missingScripts = [];
foreach (array_keys($selected) as $name) {
    $scriptRel = 'crm/tests/' . $tests[$name]['script'];
    if (!is_file(dirname(__DIR__, 2) . '/' . $scriptRel)) {
        $missingScripts[] = "{$name}: {$scriptRel}";
    }
}
if ($missingScripts) {
    fwrite(STDERR, "Test betiği bulunamadı; suite başlatılmadı:\n  - " . implode("\n  - ", $missingScripts) . "\n");
    exit(2);
}
// Identify flaky tests from qa_test_history.json for retry logic.
$flakyTests = [];
$historyFile = getenv("CRM_TEST_HISTORY_FILE") ?: (sys_get_temp_dir() . "/qa_test_history.json");
if (is_file($historyFile)) {
    $history = json_decode(file_get_contents($historyFile), true);
    if (is_array($history)) {
        $lastRun = end($history);
        if (is_array($lastRun) && isset($lastRun["failed_tests"])) {
            $flakyTests = array_values(array_filter($lastRun["failed_tests"], function ($testName) {
                return is_string($testName) && $testName !== "";
            }));
        }
    }
}


// Use a dedicated per-run QA database so parallel runs cannot reset each other.
$baseDb = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';
$qaDb = $baseDb . '_' . getmypid();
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
$dbPass = getenv('CRM_DB_PASS') ?: null;
$adminUser = getenv('CRM_DB_ADMIN_USER') ?: 'root';
$adminPass = getenv('CRM_DB_ADMIN_PASS') ?: null;
if ($dbPass === null || $adminPass === null) {
    $localFile = dirname(__DIR__, 2) . '/crm/config/local.php';
    if (is_file($localFile)) {
        require_once $localFile;
        if ($dbPass === null && defined('DB_PASS')) { $dbPass = DB_PASS; }
        if ($adminPass === null && defined('MYSQL_ROOT_PASS')) { $adminPass = MYSQL_ROOT_PASS; }
    }
}
if ($dbPass === null || $dbPass === '') {
    fwrite(STDERR, "CRM_DB_PASS not set and not found in local.php.
");
    exit(1);
}
$adminPass = $adminPass ?? '';

require_once __DIR__ . '/qa_db_helper.php';

if ($adminPass === '') {
    fwrite(STDERR, "CRM_DB_ADMIN_PASS is not set (no MYSQL_ROOT_PASS in local.php).
");
    fwrite(STDERR, "Each run creates a new QA database. Set CRM_DB_ADMIN_PASS or define MYSQL_ROOT_PASS in local.php.
");
    exit(1);
}

// Register cleanup + history persistence on shutdown so they survive early exits.
register_shutdown_function(static function () use ($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, &$fakeImapProc, &$serverProc): void {
    $testsRan = isset($GLOBALS['runRegressionPassed']);
    $leakCount = $testsRan ? qaLeakCount($dbHost, $dbPort, $dbUser, (string)$dbPass, $qaDb) : null;
    qaCleanupDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb);
    foreach ([$serverProc, $fakeImapProc] as $proc) {
        if (is_resource($proc)) {
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }
    // Persist run summary to qa_test_history.json for flaky-test monitoring.
    if (!$testsRan) return;
    $historyFile = getenv("CRM_TEST_HISTORY_FILE") ?: (sys_get_temp_dir() . "/qa_test_history.json");
    $history = is_file($historyFile) ? (json_decode(file_get_contents($historyFile), true) ?: []) : [];
    if (!is_array($history)) { $history = []; }
    $totalDuration = 0;
    foreach ($GLOBALS['runRegressionJunitResults'] ?? [] as $jr) { $totalDuration += (int) ($jr['duration'] ?? 0); }
    $history[] = ['failed_tests' => $GLOBALS['runRegressionFailedNames'] ?? [], 'duration_ms' => $totalDuration, 'passed' => $GLOBALS['runRegressionPassed'] ?? 0, 'failed' => $GLOBALS['runRegressionFailed'] ?? 0, 'timestamp' => date('c'), 'leak_count' => $leakCount, 'shard' => getenv('CRM_SHARD_INDEX') ?? '0', 'shard_total' => getenv('CRM_SHARD_TOTAL') ?? '4'];
    @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
});
if (!qaProvisionDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $qaDb)) {
    fwrite(STDERR, "QA DB provision failed.
");
    exit(1);
}
echo "QA DB: {$qaDb}\n";
echo "Building QA DB from baseline schema ...\n";
if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, $php)) {
        fwrite(STDERR, "QA DB build failed.\n");
        exit(1);
    }
echo "QA DB ready.\n\n";

// Tests must use our own server: an external server may point at another DB.
$serverHost = '127.0.0.1';
$serverPort = (int)(getenv('CRM_TEST_PORT') ?: (8099 + (getmypid() % 500)));

// Start our own built-in PHP server on the QA database.
$projectRoot = dirname(__DIR__, 2);
$serverLog = sys_get_temp_dir() . '/proars_regression_server_' . getmypid() . '.log';
$serverEnv = getenv() ?: [];
$serverEnv['CRM_DB_NAME'] = $qaDb;
$serverProc = null;
$startServer = static function (int $port) use (&$serverProc, $serverHost, $projectRoot, $serverLog, $serverEnv, $php): bool {
    $serverCmd = $php;
    $serverCmd[] = '-S';
    $serverCmd[] = $serverHost . ':' . $port;
    $serverCmd[] = '-t';
    $serverCmd[] = $projectRoot;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']];
    $pipes = [];
    $serverProc = proc_open($serverCmd, $descriptors, $pipes, $projectRoot, $serverEnv);
    if (!is_resource($serverProc)) {
        $serverProc = null;
        return false;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) { fclose($pipes[0]); }
    $fp = @fsockopen($serverHost, $port, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); return true; }
    usleep(200000);
    $fp = @fsockopen($serverHost, $port, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); return true; }
    proc_terminate($serverProc);
    proc_close($serverProc);
    $serverProc = null;
    return false;
};
$started = false;
for ($attempt = 0; $attempt < 10; $attempt++) {
    $probe = @fsockopen($serverHost, $serverPort, $errno, $errstr, 0.1);
    if ($probe) { fclose($probe); $serverPort++; continue; }
    if ($startServer($serverPort)) { $started = true; break; }
    $serverPort++;
}
if (!$started) { fwrite(STDERR, "Could not start built-in PHP server (ports busy or startup failed)
"); exit(1); }
$baseUrl = 'http://' . $serverHost . ':' . $serverPort . '/crm/';
echo "=== Proars CRM Regresyon Testleri ===\n";
echo "PHP: " . PHP_BINARY . "\nHTTP tabanı: {$baseUrl}\n";

// Start the fake IMAP server for the sync-save-failure test on demand.
$fakeImapPort = 9000 + (getmypid() % 1000);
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
    } else {
        $pythonCandidates[] = ['python3'];
        $pythonCandidates[] = ['python'];
    }
    $imapScript = __DIR__ . '/fake_imap_server.py';
    $imapLog = sys_get_temp_dir() . '/fake_imap_' . getmypid() . '.log';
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

$passed = 0;
$failed = 0;
$failedNames = [];
$junitResults = [];
// Expose to shutdown function for history persistence across early exits.
$GLOBALS['runRegressionPassed'] = &$passed;
$GLOBALS['runRegressionFailed'] = &$failed;
$GLOBALS['runRegressionFailedNames'] = &$failedNames;
$GLOBALS['runRegressionJunitResults'] = &$junitResults;

$recordFailure = static function (string $name, string $message, float $duration = 0) use (&$failed, &$failedNames, &$junitResults): void {
    echo "[FAIL] {$message}\n";
    $failed++;
    $failedNames[] = $name;
    $junitResults[] = ['name' => $name, 'passed' => false, 'duration' => round($duration * 1000, 1)];
};
$cwd = dirname(__DIR__, 2);

foreach (array_keys($selected) as $name) {
    $test = $tests[$name];
    $script = $cwd . '/crm/tests/' . $test['script'];
    echo "--- [{$name}] {$test['label']} ---\n";
    if ($name === 'email_sync_save_failure' && !$ensureFakeImap()) {
        echo "[SKIP] Sahte IMAP sunucusu 127.0.0.1:{$fakeImapPort} başlatılamadı; test atlandı.\n\n";
        continue;
    }


    $command = array_merge($php, [$script]);
    if ($name === "email_sync_save_failure") {
        $command[] = (string)$fakeImapPort;
    }

    // Rebuild the clean baseline before each test so rows cannot leak forward.
    if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, $php)) {
        fwrite(STDERR, "QA DB rebuild failed before {$name}; stopping the run.
");
        exit(1);
    }

    $testStart = microtime(true);
    $outLog = sys_get_temp_dir() . '/qa_test_' . $name . '_' . getmypid() . '.log';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $outLog, 'w'], 2 => ['file', $outLog, 'a']];
    $testEnv = getenv() ?: [];
    $testEnv['CRM_DB_NAME'] = $qaDb;
    $testEnv['CRM_TEST_BASE_URL'] = $baseUrl;
    $proc = proc_open($command, $descriptors, $pipes, $cwd, $testEnv);
    if (!is_resource($proc)) {
        $recordFailure($name, "Test başlatılamadı: {$name}");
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
        echo "[SKIP] {$name} testi atlandi.

";
        continue;
    }

    // Retry-once for flaky tests that failed and appear in history.
    if ($exitCode !== 0 && in_array($name, $flakyTests, true)) {
        echo "[RETRY] {$name} testi ilk calisma basarisiz, bir kez deneme yapiliyor...

";
        $retryPipes = [];
        $retryProc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $outLog, 'w'], 2 => ['file', $outLog, 'a']], $retryPipes, $cwd, $testEnv);
        if (is_resource($retryProc)) {
            if (isset($retryPipes[0]) && is_resource($retryPipes[0])) {
                fclose($retryPipes[0]);
            }
            $retryTimeout = 180;
            $retryStart = time();
            $retryExitCode = null;
            while (true) {
                $retryStatus = proc_get_status($retryProc);
                if (!$retryStatus['running']) {
                    $retryExitCode = $retryStatus['exitcode'];
                    break;
                }
                if (time() - $retryStart >= $retryTimeout) {
                    proc_terminate($retryProc);
                    usleep(200000);
                    $retryStatus = proc_get_status($retryProc);
                    if ($retryStatus['running']) {
                        proc_terminate($retryProc, 9);
                    }
                    $retryExitCode = 124;
                    break;
                }
                usleep(200000);
            }
            if (is_resource($retryProc)) {
                proc_close($retryProc);
            }
            if (is_file($outLog)) {
                $retryOut = file_get_contents($outLog);
                if (is_string($retryOut) && trim($retryOut) !== '') {
                    echo $retryOut;
                    if (!str_ends_with($retryOut, "
")) { echo "
"; }
                }
                @unlink($outLog);
            }
            if ($retryExitCode === 0) {
                echo "[RETRY OK] {$name} testi denemede gecti.

";
                $passed++;
                $junitResults[] = ['name' => $name, 'passed' => true, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
            } else {
                $recordFailure($name, "{$name} testi deneme sonunda basarisiz (cikis kodu: {$retryExitCode})", microtime(true) - $testStart);
                echo "
";
            }
        } else {
            $recordFailure($name, "{$name} testi basarisiz (cikis kodu: {$exitCode})", microtime(true) - $testStart);
            echo "
";
        }
    } else {
        if ($exitCode === 0) {
            echo "[OK] {$name} testi gecti.

";
            $passed++;
            $junitResults[] = ['name' => $name, 'passed' => true, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
        } else {
            $recordFailure($name, "{$name} testi basarisiz (cikis kodu: {$exitCode})", microtime(true) - $testStart);
            echo "
";
        }
    }
    if ($failFast && isset($exitCode) && $exitCode !== 0) { break; }
}

// Emit JUnit XML for CI test reporters when CRM_JUNIT_FILE is set.
$junitFile = getenv('CRM_JUNIT_FILE');
if ($junitFile !== false && $junitFile !== '') {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="proars_regression" tests="' . count($junitResults) . '" failures="' . $failed . '">';
    foreach ($junitResults as $jr) {
        $xml .= '<testcase name="' . htmlspecialchars($jr['name'], ENT_XML1) . '">';
        if (!$jr['passed']) {
            $xml .= '<failure message="exit code non-zero"/>';
        }
        $xml .= '</testcase>';
    }
    $xml .= '</testsuite></testsuites>';
    @file_put_contents($junitFile, $xml);
}

echo "=== ÖZET ===\n";
echo "Geçen test dosyası: {$passed}
";
echo "Başarısız test dosyası: {$failed}
";
if ($failedNames) { echo "Başarısız: " . implode(", ", $failedNames) . "
"; }

// History persistence is handled by the shutdown function above.

// Update qa_test_history.json with flaky test tracking.
$historyFile = getenv("CRM_TEST_HISTORY_FILE") ?: (sys_get_temp_dir() . "/qa_test_history.json");
if (is_file($historyFile)) {
    $history = json_decode(file_get_contents($historyFile), true);
    // Add current run's flaky tests (tests that passed on retry).
    $runData = [
        "failed_tests" => $flakyTests,
        "duration_ms" => round((microtime(true) - $suiteStart) * 1000, 1),
        "passed" => $passed,
        "failed" => $failed,
        "timestamp" => date("Y-m-d\TH:i:sP"),
        "leak_count" => $leakCount
    ];
    $history[] = $runData;
    // Keep only last 30 runs to avoid unbounded growth.
    if (count($history) > 30) {
        $history = array_slice($history, -30);
    }
    @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT));
}

exit($failed > 0 ? 1 : 0);
