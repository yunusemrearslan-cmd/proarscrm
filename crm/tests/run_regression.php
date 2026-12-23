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

    'email_mime_charset' => ['label' => 'E-posta gövde okuma: eksik/geçersiz charset, UTF-8 ve JSON güvenliği', 'script' => 'email_mime_charset_regression.php'],

    'email_page_load_guard' => ['label' => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi', 'script' => 'email_page_load_guard_regression.php'],

    'email_outbox' => ['label' => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı', 'script' => 'email_outbox_regression.php'],

    'email_retry' => ['label' => 'E-posta kuyruk retry / backoff / stuck recovery', 'script' => 'email_retry_regression.php'],

    'calls' => ['label' => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama', 'script' => 'calls_regression.php'],
    'soft_delete_permission' => ['label' => 'Soft-delete işleyicileri: yetki, CSRF ve geçerli başarı (calls, customers, quotes, orders, tickets)', 'script' => 'soft_delete_permission_http_regression.php'],
    'save_permission' => ['label' => 'Save isleyicileri: yetki, CSRF ve gecerli basari', 'script' => 'save_permission_http_regression.php'],

    'calls_widget_js' => ['label' => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme', 'script' => 'calls_widget_js_regression.php'],

    'telephony' => ['label' => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme', 'script' => 'telephony_adapter_regression.php'],

    'telephony_worker_lock' => ['label' => 'Santral işçisi tek örnek kilidi: kilit doluysa süreç iş yapmadan çıkar', 'script' => 'telephony_worker_lock_regression.php'],

    'telephony_worker_connection_log' => ['label' => 'Santral işçisi bağlantı hatası logu: hata bir kez yazılır, tekrar basılmaz', 'script' => 'telephony_worker_connection_log_regression.php'],

    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi', 'script' => 'asterisk_ami_variables_regression.php'],
    'telephony_trunk' => ['label' => 'SIP Trunk originate: trunk kanalı, dış hat öneki ve dahili modu uyumluluğu', 'script' => 'telephony_trunk_regression.php'],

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

    'portal_ticket_object_access' => ['label' => 'Portal ticket nesne erişimi: başka ticket açma ve not ekleme', 'script' => 'portal_ticket_object_access_http_regression.php'],

    'portal_cross_customer_id' => ['label' => 'Portal müşteriler arası ID erişimi: ticket, sipariş, teklif, sözleşme ve ekler', 'script' => 'portal_cross_customer_id_access_http_regression.php'],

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



// Use a dedicated per-run QA database so parallel runs cannot reset each other.
$baseDb = getenv('CRM_DB_NAME') ?: 'proars_crm_qa';
$baseDb = preg_replace('/[^A-Za-z0-9_]/', '_', $baseDb);
if ($baseDb === '') {
    $baseDb = 'proars_crm_qa';
}
$runSuffix = '_' . getmypid() . '_' . bin2hex(random_bytes(3));
$qaDb = substr($baseDb, 0, 64 - strlen($runSuffix)) . $runSuffix;
putenv('CRM_DB_NAME=' . $qaDb);

// Resolve PHP binary + ini for migrations, server and test execution.
$php = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '' && is_file($ini)) {
    $php[] = '-c';
    $php[] = $ini;
}

// Every run builds a clean QA DB baseline before the first test and between tests.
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
        // Create the per-run database and grant the app user access to it.
    function qaProvisionDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $qaDb): bool {
        $opt = tempnam(sys_get_temp_dir(), 'qa_admin_');
        $quotedPass = str_replace(['\\', '"'], ['\\\\', '\\"'], $adminPass);
        if ($opt === false || file_put_contents($opt, "[client]\nuser=" . $adminUser . "\npassword=\"" . $quotedPass . "\"\n") === false) {
            fwrite(STDERR, "QA admin credentials temp file could not be written.\n");
            return false;
        }
        $grantUser = str_replace("'", "''", $dbUser);
        $sql = 'CREATE DATABASE IF NOT EXISTS `' . $qaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; '
            . 'GRANT ALL PRIVILEGES ON `' . $qaDb . '`.* TO \'' . $grantUser . '\'@\'localhost\'; FLUSH PRIVILEGES;';
        $out = [];
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $opt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $adminUser . ' -e "' . $sql . '"', $out, $rc);
        @unlink($opt);
        if ($rc !== 0) {
            fwrite(STDERR, "QA DB provision failed rc={$rc}: " . implode(' ', $out) . "\n");
            return false;
        }
        return true;
    }

    function qaMysqlCredentialsFile(string $password): string|false {
        $opt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
        $quoted = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);
        if ($opt === false || file_put_contents($opt, "[client]\npassword=\"" . $quoted . "\"\n") === false) {
            if ($opt !== false) {
                @unlink($opt);
            }
            return false;
        }
        return $opt;
    }

    function qaResetDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $dbUser, string $dbPass, string $qaDb): bool {
        $opt = qaMysqlCredentialsFile($dbPass);
        if ($opt === false) {
            fwrite(STDERR, "QA DB credentials temp file could not be written.\n");
            return false;
        }
        $sql = 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci; DROP DATABASE IF EXISTS `' . $qaDb . '`; CREATE DATABASE `' . $qaDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;';
        $out = [];
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $opt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' -e "' . $sql . '"', $out, $rc);
        @unlink($opt);
        if ($rc !== 0) {
            fwrite(STDERR, "QA DB reset failed rc={$rc}: " . implode(' ', $out) . "\n");
            return false;
        }
        return true;
    }

    function qaSnapshotDatabase(string $mysqldumpBin, string $dbHost, string $dbPort, string $dbUser, string $dbPass, string $qaDb, string $snapshotFile): bool {
        $opt = qaMysqlCredentialsFile($dbPass);
        if ($opt === false) {
            fwrite(STDERR, "QA DB credentials temp file could not be written.\n");
            return false;
        }
        $log = tempnam(sys_get_temp_dir(), 'qa_dump_log_');
        $baseArgs = [$mysqldumpBin, '--defaults-extra-file=' . $opt, '-h', $dbHost, '-P', $dbPort, '-u', $dbUser, '--single-transaction', '--skip-lock-tables', '--skip-comments', '--triggers'];
        $attempts = [
            array_merge($baseArgs, ['--column-statistics=0', $qaDb]),
            array_merge($baseArgs, [$qaDb]),
        ];
        foreach ($attempts as $attempt => $cmd) {
            $proc = proc_open($cmd, [1 => ['file', $snapshotFile, 'w'], 2 => ['file', $log, 'w']], $pipes);
            if (!is_resource($proc)) {
                continue;
            }
            $rc = proc_close($proc);
            $dumpOut = trim((string)@file_get_contents($log));
            if ($rc === 0) {
                @unlink($log);
                @unlink($opt);
                return true;
            }
            if ($attempt === 0 && stripos($dumpOut, 'column-statistics') === false) {
                break;
            }
        }
        $dumpOut = trim((string)@file_get_contents($log));
        @unlink($log);
        @unlink($opt);
        fwrite(STDERR, "QA DB snapshot failed: {$dumpOut}\n");
        return false;
    }

    function qaRestoreSnapshot(string $mysqlBin, string $dbHost, string $dbPort, string $dbUser, string $dbPass, string $qaDb, string $snapshotFile): bool {
        if (!qaResetDatabase($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb)) {
            return false;
        }
        $opt = qaMysqlCredentialsFile($dbPass);
        if ($opt === false) {
            fwrite(STDERR, "QA DB credentials temp file could not be written.\n");
            return false;
        }
        $log = tempnam(sys_get_temp_dir(), 'qa_restore_log_');
        $proc = proc_open(
            [$mysqlBin, '--defaults-extra-file=' . $opt, '-h', $dbHost, '-P', $dbPort, '-u', $dbUser, $qaDb],
            [0 => ['file', $snapshotFile, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes
        );
        $rc = is_resource($proc) ? proc_close($proc) : 1;
        $restoreOut = trim((string)@file_get_contents($log));
        @unlink($log);
        @unlink($opt);
        if ($rc !== 0) {
            fwrite(STDERR, "QA DB snapshot restore failed (rc={$rc}): {$restoreOut}\n");
            return false;
        }
        return true;
    }

    // Build the QA database from schema_fresh.sql plus migrations (CI approach).
    // This avoids mysqldump, FK stripping and DEFINER handling.
    function qaBuildBaseline(string $mysqlBin, string $dbHost, string $dbPort, string $dbUser, string $dbPass, string $qaDb, array $php): bool {
        if (!qaResetDatabase($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb)) {
            return false;
        }
        $opt = qaMysqlCredentialsFile($dbPass);
        if ($opt === false) {
            fwrite(STDERR, "QA DB credentials temp file could not be written.\n");
            return false;
        }
        $mysqlBase = '"' . $mysqlBin . '" --defaults-extra-file="' . $opt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser;

        // Run a mysql import from a SQL file, capture all output, and report failures.
        $runSqlFile = static function (string $label, string $sqlFile) use ($mysqlBin, $opt, $dbHost, $dbPort, $dbUser, $qaDb): bool {
            $log = tempnam(sys_get_temp_dir(), 'qa_import_');
            $proc = proc_open(
                [$mysqlBin, '--defaults-extra-file=' . $opt, '-h', $dbHost, '-P', $dbPort, '-u', $dbUser, $qaDb],
                [0 => ['file', $sqlFile, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
                $pipes
            );
            if (!is_resource($proc)) {
                @unlink($log);
                fwrite(STDERR, "{$label} import could not start.\n");
                return false;
            }
            $importRc = proc_close($proc);
            $importOut = trim((string)@file_get_contents($log));
            @unlink($log);
            if ($importRc !== 0) {
                fwrite(STDERR, "{$label} import failed (rc={$importRc}): {$importOut}\n");
                return false;
            }
            return true;
        };

        // 1) Import schema tables first (DEFINER stripped so proars_app can import).
        $schemaFile = dirname(__DIR__, 2) . '/crm/sql/proars_crm_schema_fresh.sql';
        $schemaSql = @file_get_contents($schemaFile);
        if (!is_string($schemaSql) || $schemaSql === '') {
            fwrite(STDERR, "Schema file could not be read: {$schemaFile}\n");
            @unlink($opt);
            return false;
        }
        $schemaSql = preg_replace('/\/\*!\d+\s+DEFINER=[^*]+\*\//i', '', $schemaSql);
        $schemaSql = preg_replace('/DEFINER\s*=\s*[^ ]+/i', '', $schemaSql);
        $schemaTmp = tempnam(sys_get_temp_dir(), 'qa_schema_');
        file_put_contents($schemaTmp, $schemaSql);
        $schemaOk = $runSqlFile('Schema', $schemaTmp);
        @unlink($schemaTmp);
        if (!$schemaOk) {
            @unlink($opt);
            return false;
        }

        // 2) Run migrations before any seed inserts.
        $migEnv = getenv() ?: [];
        $migEnv['CRM_DB_NAME'] = $qaDb;
        $migLog = tempnam(sys_get_temp_dir(), 'qa_migrate_');
        $migCmd = array_merge($php, [dirname(__DIR__, 2) . '/crm/sql/run_migration.php', '--all']);
        $migProc = proc_open($migCmd, [0 => ['pipe', 'r'], 1 => ['file', $migLog, 'w'], 2 => ['file', $migLog, 'a']], $migPipes, dirname(__DIR__, 2), $migEnv);
        $migOut = '';
        $migRc = 1;
        if (is_resource($migProc)) {
            if (isset($migPipes[0])) fclose($migPipes[0]);
            $migRc = proc_close($migProc);
            $migOut = trim((string)@file_get_contents($migLog));
        }
        @unlink($migLog);
        if (!is_string($migOut)) {
            $migOut = '';
        }

        // 3) Force-run critical migrations that schema_fresh.sql may not include.
        $criticalMigrations = [
            'migrate_111_email_module.sql',
            'migrate_120_email_phase1.sql',
            'migrate_128_calls_module.sql',
            'migrate_134_customers_soft_delete.sql',
            'migrate_135_orders_soft_delete.sql',
            'migrate_136_tickets_soft_delete.sql',
            'migrate_137_calls_soft_delete.sql',
        ];
        foreach ($criticalMigrations as $migName) {
            $migPath = dirname(__DIR__, 2) . '/crm/sql/' . $migName;
            if (!is_file($migPath)) {
                fwrite(STDERR, "Required migration missing: {$migName}\n");
                @unlink($opt);
                return false;
            }
            $reqLog = tempnam(sys_get_temp_dir(), 'qa_reqmig_');
            $reqProc = proc_open(
                array_merge($php, [dirname(__DIR__, 2) . '/crm/sql/run_migration.php', $migPath, '--force']),
                [0 => ['pipe', 'r'], 1 => ['file', $reqLog, 'w'], 2 => ['file', $reqLog, 'a']],
                $reqPipes, dirname(__DIR__, 2), $migEnv
            );
            if (!is_resource($reqProc)) {
                @unlink($reqLog);
                fwrite(STDERR, "Required migration could not start: {$migName}\n");
                @unlink($opt);
                return false;
            }
            if (isset($reqPipes[0])) fclose($reqPipes[0]);
            $reqRc = proc_close($reqProc);
            $reqOut = trim((string)@file_get_contents($reqLog));
            @unlink($reqLog);
            if ($reqRc !== 0) {
                fwrite(STDERR, "Required migration failed: {$migName}\n{$reqOut}\n");
                @unlink($opt);
                return false;
            }
        }

        // 4) Import seed inserts after all tables and columns exist.
        $seedFile = dirname(__DIR__, 2) . '/crm/sql/qa_seed.sql';
        if (!is_file($seedFile)) {
            fwrite(STDERR, "QA seed file missing: {$seedFile}\n");
            @unlink($opt);
            return false;
        }
        if (!$runSqlFile('QA seed', $seedFile)) {
            @unlink($opt);
            return false;
        }
        // Recreate receive-flow trigger.
        $trigFile = __DIR__ . '/receive_trigger.sql';
        if (is_file($trigFile) && !$runSqlFile('Receive trigger', $trigFile)) {
            @unlink($opt);
            return false;
        }

        // Verify the rebuilt database is complete before returning success.
        $verifyQuery = "SELECT "
            . "(SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" . $qaDb . "') AS tables_count, "
            . "(SELECT COUNT(*) FROM `" . $qaDb . "`.app_modules WHERE is_enabled=1) AS modules_count, "
            . "(SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='" . $qaDb . "' AND column_name='deleted_at' AND table_name IN ('customers','orders','tickets','calls')) AS soft_delete_columns, "
            . "(SELECT COUNT(*) FROM `" . $qaDb . "`.users WHERE username='qa_admin') AS qa_admin, "
            . "(SELECT COUNT(*) FROM `" . $qaDb . "`.customers WHERE email='qa1@example.invalid') AS qa_customer, "
            . "(SELECT COUNT(*) FROM `" . $qaDb . "`.quotes WHERE quote_no='QA-QUOTE-1') AS qa_quote";
        $verifyOut = [];
        exec($mysqlBase . ' -N -B -e "' . $verifyQuery . '"', $verifyOut, $verifyRc);
        $v = preg_split('/\s+/', trim((string)($verifyOut[0] ?? '')));
        $okVerify = $verifyRc === 0
            && is_array($v) && count($v) === 6
            && (int)$v[0] >= 116
            && (int)$v[1] >= 30
            && (int)$v[2] === 4
            && (int)$v[3] === 1
            && (int)$v[4] === 1
            && (int)$v[5] === 1;
        if (!$okVerify) {
            fwrite(STDERR, "QA DB verification failed: " . trim((string)($verifyOut[0] ?? '')) . "\n");
            if ($migRc !== 0 && $migOut !== '') {
                fwrite(STDERR, "Migration output: " . substr($migOut, -2000) . "\n");
            }
            @unlink($opt);
            return false;
        }
        @unlink($opt);
        return true;
    }

    if ($adminPass !== false && $adminPass !== '') {
        if (!qaProvisionDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $qaDb)) {
            fwrite(STDERR, "QA DB provision failed.\n");
            exit(1);
        }
    } else {
        fwrite(STDERR, "CRM_DB_ADMIN_PASS not set; assuming existing grants for {$qaDb}.\n");
    }
    echo "QA DB: {$qaDb}\n";
    echo "Building QA DB from schema_fresh.sql + migrations ...\n";
    if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb, $php)) {
        fwrite(STDERR, "QA DB build failed.\n");
        exit(1);
    }
    $qaTableCount = static function () use ($mysqlBin, $dbHost, $dbPort, $dbUser, $qaDb, $dbPass): int {
        $opt = tempnam(sys_get_temp_dir(), 'qa_mysql_');
        file_put_contents($opt, "[client]\npassword=" . $dbPass . "\n");
        $out = [];
        exec('"' . $mysqlBin . '" --defaults-extra-file="' . $opt . '" -h ' . $dbHost . ' -P ' . $dbPort . ' -u ' . $dbUser . ' -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = \'' . $qaDb . '\'"', $out, $rc);
        @unlink($opt);
        return $rc === 0 ? (int)($out[0] ?? 0) : -1;
    };
    $expectedTables = $qaTableCount();
    echo "QA DB ready: {$expectedTables} tables.\n\n";
    if ($expectedTables < 116) {
        fwrite(STDERR, "QA DB baseline incomplete: only {$expectedTables} tables.\n");
        exit(1);
    }
    $mysqldumpBin = getenv('CRM_MYSQLDUMP_BIN') ?: preg_replace('/mysql(\.exe)?$/i', 'mysqldump$1', $mysqlBin);
    $snapshotFile = tempnam(sys_get_temp_dir(), 'qa_snapshot_');
    if ($snapshotFile === false) {
        fwrite(STDERR, "QA snapshot temp file could not be created.\n");
        exit(1);
    }
    echo "Creating QA DB snapshot...\n";
    if (!qaSnapshotDatabase($mysqldumpBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb, $snapshotFile)) {
        fwrite(STDERR, "QA DB snapshot failed.\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($snapshotFile): void {
        @unlink($snapshotFile);
    });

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
$serverProc = null;
$stopServer = static function () use (&$serverProc): void {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    $serverProc = null;
};
$startServer = static function () use (&$serverProc, $serverCmd, $serverHost, $serverPort, $projectRoot, $serverLog, $serverEnv): bool {
    // Wait briefly for a stopped server to release the port.
    $probe = false;
    for ($i = 0; $i < 20; $i++) {
        $probe = @fsockopen($serverHost, $serverPort, $errno, $errstr, 0.2);
        if (!$probe) { break; }
        fclose($probe);
        usleep(100000);
    }
    if ($probe) {
        return false;
    }
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']];
    $pipes = [];
    $serverProc = proc_open($serverCmd, $descriptors, $pipes, $projectRoot, $serverEnv);
    if (!is_resource($serverProc)) {
        $serverProc = null;
        return false;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) { fclose($pipes[0]); }
    for ($i = 0; $i < 50; $i++) {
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
    fwrite(STDERR, "Could not start built-in PHP server on {$serverHost}:{$serverPort} (port busy or startup failed).\n");
    exit(1);
}

echo 'Çalışacak testler: ' . implode(', ', array_keys($selected)) . "\n\n";



$passed = 0;

$failed = 0;

$failedNames = [];

$cwd = dirname(__DIR__, 2);
$isFirstTest = true;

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

    // Restore the seeded snapshot between tests to avoid state leakage and migration replay.
    // Stop the built-in server first so its DB connections do not block DROP DATABASE.
    if (!$isFirstTest) {
        $stopServer();
        if (!qaRestoreSnapshot($mysqlBin, $dbHost, $dbPort, $dbUser, $dbPass, $qaDb, $snapshotFile)) {
            fwrite(STDERR, "QA DB snapshot restore failed before {$name}; stopping the run.
");
            exit(1);
        }
        if (!$startServer()) {
            fwrite(STDERR, "Built-in PHP server restart failed before {$name}; stopping the run.
");
            exit(1);
        }
    }
    $isFirstTest = false;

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

