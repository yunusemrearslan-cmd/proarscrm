<?php
/**
 * Proars CRM - Kalıcı regresyon test koşucusu
 *
 * Kullanım:
 *   php crm/tests/run_regression.php              # tüm testler
 *   php crm/tests/run_regression.php email        # e-posta güvenlik + görev yetkisi HTTP paketi
 *   php crm/tests/run_regression.php email_task   # yalnız e-posta görevi oluşturma yetkisi HTTP testi
 *   php crm/tests/run_regression.php secrets      # yalnız parola şifreleme/anahtar rotasyonu
 *   php crm/tests/run_regression.php jobs         # yalnız zamanlanmış iş sağlığı
 *   php crm/tests/run_regression.php portal       # yalnız müşteri portalı RBAC HTTP
 *   php crm/tests/run_regression.php portal_roles # yalnız portal rol seçimi ve rol geçmişi
 *   php crm/tests/run_regression.php portal_rbac_revert # portal RBAC geçmiş geri alma birim testi
 *   php crm/tests/run_regression.php portal_seed # portal rol yetkisi varsayılanları
 *   php crm/tests/run_regression.php email secrets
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
    'secrets' => [
        'label'  => 'Parola şifreleme ve anahtar sürümleme/rotasyon',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'secret_rotation_regression.php',
        'http'   => false,
    ],
    'email' => [
        'label'  => 'E-posta yetki, veri görünürlüğü, CSRF, menü ve İlgili Mailler kartı',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_security_regression.php',
        'http'   => true,
    ],
    'email_scope' => [
        'label'  => 'E-posta arama kapsamı: klasör/tüm posta sonuçları ve AJAX sayfa parametreleri',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_scope_regression.php',
        'http'   => true,
    ],
    'email_attachment_cleanup' => [
        'label'  => 'E-posta ek temizliği: kalıcı silmede ek dosyaları temizlenir',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_attachment_cleanup_regression.php',
        'http'   => false,
    ],
    'email_task' => [
        'label'  => 'E-posta görevi oluşturma yetkisi: manage oluşturur, view kart/form görmez ve POST 403',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_task_permission_regression.php',
        'http'   => true,
    ],
    'email_sync' => [
        'label'  => 'E-posta senkronizasyon regresyon testi (manuel, otomatik, tekrar kayıt, hata UI)',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_sync_regression.php',
        'http'   => false,
    ],
    'email_page_load_guard' => [
        'label'  => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_page_load_guard_regression.php',
        'http'   => false,
    ],
    'email_outbox' => [
        'label'  => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_outbox_regression.php',
        'http'   => false,
    ],
    'email_retry' => [
        'label'  => 'E-posta kuyruk retry / backoff / stuck recovery',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'email_retry_regression.php',
        'http'   => false,
    ],
    'calls' => [
        'label'  => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'calls_regression.php',
        'http'   => true,
    ],
    'calls_widget_js' => [
        'label'  => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'calls_widget_js_regression.php',
        'http'   => false,
    ],
    'telephony' => [
        'label'  => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'telephony_adapter_regression.php',
        'http'   => false,
    ],
    'telephony_worker_lock' => [
        'label'  => 'Santral işçisi tek örnek kilidi: iki gerçek süreç, ikinci süreç iş yapmadan çıkar',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'telephony_worker_lock_regression.php',
        'http'   => false,
    ],
    'asterisk_ami_variables' => [
        'label'  => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'asterisk_ami_variables_regression.php',
        'http'   => false,
    ],
    'supplier_invoice_null_handling' => [
        'label'  => 'Tedarikçi faturası null değer işleme regresyon testi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'supplier_invoice_null_handling_regression.php',
        'http'   => false,
    ],
    'calendar_delete' => [
        'label'  => 'Takvimden aktivite silme: manage/view yetkisi, CSRF ve takvimden kalkma',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'calendar_activity_delete_regression.php',
        'http'   => true,
    ],
    'activities_bulk_cancel' => [
        'label'  => 'Aktivite toplu iptal: etkilenen kayıtlar için audit_log satırları',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'activities_bulk_cancel_regression.php',
        'http'   => true,
    ],
    'calendar_permission' => [
        'label'  => 'Takvim ve aktivite none/view/manage HTTP yetki: buton görünürlüğü, 403/405, CSRF',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'calendar_activity_permission_http_regression.php',
        'http'   => true,
    ],
    'calendar_token_page' => [
        'label'  => 'Takvim token sayfası: yalnız token sahibinin aktiviteleri, geçersiz token oturuma düşmez',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'calendar_token_page_regression.php',
        'http'   => true,
    ],
    'customer_360_timeline' => [
        'label'  => 'Müşteri 360 zaman çizelgesi - tüm entity tipleri',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'customer_360_timeline_regression.php',
        'http'   => true,
    ],
    'global_search_entity' => [
        'label'  => 'Global arama - calls, emails, orders entity sonuçları',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'global_search_entity_regression.php',
        'http'   => true,
    ],
    'sla_breach_email' => [
        'label'  => 'SLA ihlal e-posta bildirimleri - assignee ve yönetici',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'sla_breach_email_regression.php',
        'http'   => false,
    ],
    'customer_360' => [
        'label'  => 'Müşteri 360 görünüm sayfası yükleme ve deep link çözümlenmesi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'customer_360_regression.php',
        'http'   => true,
    ],
    'global_search' => [
        'label'  => 'Global arama sayfası yükleme ve deep link çözümlenmesi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'global_search_regression.php',
        'http'   => true,
    ],
    'dashboard' => [
        'label'  => 'Dashboard HTTP ve PHP hata kontrolü',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'dashboard_regression.php',
        'http'   => true,
    ],
    'permission_matrix_rollback' => [
        'label'  => 'İzin matrisi geçmiş kaydı başarısız olunca geri alma',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_permission_matrix_rollback_regression.php',
        'http'   => true,
    ],
    'jobs' => [
        'label'  => 'Zamanlanmış iş sağlığı ve yönetici uyarısı',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'job_health_regression.php',
        'http'   => false,
    ],
    'portal' => [
        'label'  => 'Müşteri portalı RBAC: admin/editor/viewer GET ve CSRF jetonlu POST/PUT/DELETE erişimleri',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_rbac_http_regression.php',
        'http'   => true,
    ],
    'portal_roles' => [
        'label'  => 'Müşteri portalı rol seçimi, user_role geçmişi ve geri alma',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_role_history_regression.php',
        'http'   => true,
    ],
    'portal_rbac_revert' => [
        'label'  => 'Portal RBAC geçmiş geri alma: yetki matrisi, kullanıcı rolü ve geçersiz kayıtlar',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_rbac_history_revert_regression.php',
        'http'   => false,
    ],
    'portal_seed' => [
        'label'  => 'Portal rol yetkisi varsayılanları: migrate_116 tohumu ile karşılaştırma',
        'script' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'check_portal_role_seed_defaults.php',
        'http'   => false,
    ],
    'portal_seed_defaults' => [
        'label'  => 'Portal tohum varsayılanları: PHP ile migrate_116 karşılaştırması',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_seed_defaults_regression.php',
        'http'   => false,
    ],
    'portal_health' => [
        'label'  => 'Admin sağlık sayfası portal rol tohum uyarısı',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_health_seed_warning_regression.php',
        'http'   => true,
    ],
    'migration_123' => [
        'label'  => 'Migration 123 portal rol varsayılan düzeltmesi',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_migration_123_regression.php',
        'http'   => false,
    ],
    'migration_131' => [
        'label'  => 'Migration 131 portal kullanılmayan yetki temizliği',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_migration_131_regression.php',
        'http'   => false,
    ],
    'portal_rbac_matrix' => [
        'label'  => 'Portal RBAC HTTP matris: GET/POST/PUT/DELETE yetki ve CSRF',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_rbac_matrix_http_regression.php',
        'http'   => true,
    ],
    'portal_ticket_object_access' => [
        'label'  => 'Portal ticket nesne erişimi: başka ticket açma ve not ekleme',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_ticket_object_access_http_regression.php',
        'http'   => true,
    ],
    'portal_rbac_compat' => [
        'label'  => 'Portal RBAC geriye dönük uyumluluk: boş rol varsayılanı ve eski oturum',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_rbac_compat_regression.php',
        'http'   => true,
    ],
    'portal_profile_update_order' => [
        'label'  => 'Portal profil güncellemede e-posta doğrulama sırası',
        'script' => __DIR__ . DIRECTORY_SEPARATOR . 'portal_profile_update_order_regression.php',
        'http'   => true,
    ],
];

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Kullanım: php crm/tests/run_regression.php [all|email|secrets|jobs|portal|portal_roles|portal_rbac_revert ...]\n";
    echo "  --list  Test adlarını gösterir\n";
    exit(0);
}
if (in_array('--list', $args, true)) {
    foreach ($tests as $name => $test) {
        echo "{$name}: {$test['label']}\n";
    }
    exit(0);
}
$allFlag = false;
$selected = [];
// E-posta regresyon paketi: güvenlik testi + görev oluşturma yetkisi testi.
$packages = [
    'email' => ['email', 'email_task', 'email_attachment_cleanup'],
];
foreach ($args as $arg) {
    if ($arg === 'all') {
        $allFlag = true;
        continue;
    }
    if (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Bilinmeyen seçenek: {$arg}\n");
        exit(2);
    }
    if (isset($packages[$arg])) {
        foreach ($packages[$arg] as $packageTest) {
            if (isset($tests[$packageTest])) {
                $selected[$packageTest] = true;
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
if ($allFlag || !$selected) {
    $selected = [];
    foreach ($tests as $name => $test) {
        if (is_file($test['script'])) {
            $selected[$name] = true;
        } else {
            echo "[SKIP] {$name} test dosyası yok: {$test['script']}\n";
        }
    }
}

$baseUrl = getenv('CRM_TEST_BASE_URL');
if (!is_string($baseUrl) || trim($baseUrl) === '') {
    $baseUrl = 'http://localhost:8080/crm/';
    putenv('CRM_TEST_BASE_URL=' . $baseUrl);
}

$php = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '' && is_file($ini)) {
    $php[] = '-c';
    $php[] = $ini;
}

echo "=== Proars CRM Regresyon Testleri ===\n";
echo "PHP: " . PHP_BINARY . "\n";
echo "HTTP tabanı: {$baseUrl}\n";
echo 'Çalışacak testler: ' . implode(', ', array_keys($selected)) . "\n\n";

$passed = 0;
$failed = 0;
$failedNames = [];
$cwd = dirname(__DIR__, 2);

foreach (array_keys($tests) as $name) {
    if (!isset($selected[$name])) {
        continue;
    }
    $test = $tests[$name];
    echo "--- [{$name}] {$test['label']} ---\n";
    if (!is_file($test['script'])) {
        echo "[FAIL] Test dosyası bulunamadı: {$test['script']}\n\n";
        $failed++;
        $failedNames[] = $name;
        continue;
    }
    $command = array_merge($php, [$test['script']]);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => STDOUT,
        2 => STDERR,
    ];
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
    $exitCode = proc_close($proc);
    // Retry once on failure for HTTP tests (shared-state flakiness).
    if ($exitCode !== 0 && !empty($test['http'])) {
        echo "[RETRY] {$name}\n";
        $proc2 = proc_open($command, $descriptors, $pipes, $cwd);
        if (is_resource($proc2)) {
            if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
            $exitCode = proc_close($proc2);
        }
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
