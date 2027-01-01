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
 *   php crm/tests/run_regression.php --changed  # yalnız değişen test betiklerini çalıştır
 *   php crm/tests/run_regression.php --parallel=4  # testleri 4 süreçte paylaştırarak çalıştır
 * Her test kendi geçici QA kullanıcı/verisini oluşturur ve sonunda
 * temizler; çıkış kodu 0 ise tümü geçti.
 */

declare(strict_types=1);

require_once __DIR__ . '/fake_imap_helper.php';
require_once __DIR__ . '/../config/test_db_guard.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

// Test runner may only target a QA/test database. Never accept live proars_crm.
$requestedBaseDb = getenv('CRM_DB_NAME');
if ($requestedBaseDb === false || trim((string)$requestedBaseDb) === '') {
    $requestedBaseDb = 'proars_crm_qa';
}
$requestedBaseDb = trim((string)$requestedBaseDb);
crmRequireTestDatabaseName($requestedBaseDb, 'run_regression.php CRM_DB_NAME');

// Guard the shared QA database: only one full regression run at a time.
// Read-only list calls never touch the database and must not block on the lock.
$cliArgs = array_slice($argv, 1);
$readOnlyCommand = in_array('--list', $cliArgs, true) || in_array('-h', $cliArgs, true);
if (!$readOnlyCommand && getenv('CRM_TEST_SKIP_LOCK') !== '1' && getenv('CRM_TEST_PORT') === false) {
    $qaLockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_crm_qa_regression.lock';
    $qaLockHandle = fopen($qaLockFile, 'c');
    if (!is_resource($qaLockHandle)) {
        fwrite(STDERR, "QA veritabani kilidi acilamadi: {$qaLockFile}\n");
        exit(1);
    }
    if (!flock($qaLockHandle, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Baska bir regresyon kosusu QA veritabanini kullaniyor. Bekleyin veya onceki kosuyu durdurun.\n");
        fclose($qaLockHandle);
        exit(1);
    }
    register_shutdown_function(static function () use ($qaLockHandle, $qaLockFile): void {
        if (is_resource($qaLockHandle)) {
            flock($qaLockHandle, LOCK_UN);
            fclose($qaLockHandle);
        }
        @unlink($qaLockFile);
    });
}

function qaMysqlOptionValue(string $value): string
{
    // MySQL option files accept double-quoted values with backslash escapes.
    $escaped = str_replace(
        ['\\', '"', "\n", "\r", "\t"],
        ['\\\\', '\\"', '\\n', '\\r', '\\t'],
        $value
    );
    return '"' . $escaped . '"';
}

function qaMysqlBase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass): string
{
    // Read the password from the run's private option file, so shell-special
    // characters in the password are not mangled by cmd.exe.
    $defaults = (string)($GLOBALS['qaMysqlDefaultsFile'] ?? '');
    if ($defaults !== '' && is_file($defaults)) {
        return escapeshellarg($mysqlBin) . ' --defaults-extra-file=' . escapeshellarg($defaults);
    }
    putenv('MYSQL_PWD=' . $adminPass);
    return escapeshellarg($mysqlBin)
        . ' -h' . escapeshellarg($dbHost)
        . ' -P' . escapeshellarg($dbPort)
        . ' -u' . escapeshellarg($adminUser);
}

function qaMysqlRun(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $args): array
{
    $cmd = qaMysqlBase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass) . ' ' . $args . ' 2>&1';
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    return [$rc, $out];
}

function qaMysqlDatabaseRun(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, string $sql): array
{
    return qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, escapeshellarg($qaDb) . ' -e ' . escapeshellarg($sql));
}

/**
 * List the tables in the QA database. Returns [tables, error].
 *
 * @return array{0: array<int, string>, 1: string}
 */
function qaListTables(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): array
{
    [$rc, $out] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-N -B ' . escapeshellarg($qaDb) . ' -e ' . escapeshellarg('SHOW TABLES'));
    if ($rc !== 0) {
        return [[], trim(implode(' ', $out))];
    }
    $tables = array_values(array_filter(array_map('trim', $out), static fn(string $t): bool => $t !== ''));
    return [$tables, ''];
}

function qaCountTables(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, array $tables): array
{
    $result = [];
    // Keep each UNION query below MySQL's default max_allowed_packet on wide schemas.
    foreach (array_chunk($tables, 15) as $chunk) {
        $parts = [];
        foreach ($chunk as $t) {
            $parts[] = "SELECT '" . str_replace("'", "''", $t) . "' AS t, COUNT(*) AS c FROM `" . str_replace('`', '``', $t) . "`";
        }
        $sql = implode(' UNION ALL ', $parts);
        [$rc, $out] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-N -B ' . escapeshellarg($qaDb) . ' -e ' . escapeshellarg($sql));
        if ($rc !== 0) {
            return [$result, trim(implode(" ", $out))];
        }
        foreach ($out as $line) {
            $cols = explode("	", trim($line));
            if (count($cols) >= 2) {
                $result[$cols[0]] = (int)$cols[1];
            }
        }
    }
    return [$result, ""];
}

function qaSnapshotBaselineCounts(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, string $file): bool
{
    [$tables, $error] = qaListTables($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    if ($error !== '' || $tables === []) {
        return false;
    }
    [$counts, $countError] = qaCountTables($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $tables);
    if ($countError !== "") {
        return false;
    }
    if ($counts === []) {
        return false;
    }
    return @file_put_contents($file, json_encode($counts)) !== false;
}

/**
 * Count leftover QA rows compared with the clean baseline snapshot.
 *
 * @return array{total:int, detail:string, error:string}
 */
function qaFindLeftoverQaRows(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): array
{
    $baselineFile = $GLOBALS['qaBaselineCountsFile'] ?? '';
    if ($baselineFile === '' || !is_file($baselineFile)) {
        return ['total' => 0, 'detail' => '', 'error' => 'baseline count snapshot missing'];
    }
    $baseline = json_decode((string)file_get_contents($baselineFile), true);
    if (!is_array($baseline)) {
        return ['total' => 0, 'detail' => '', 'error' => 'baseline count snapshot invalid'];
    }

    [$tables, $error] = qaListTables($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    if ($error !== '') {
        return ['total' => 0, 'detail' => '', 'error' => $error];
    }
    [$current, $countError] = qaCountTables($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $tables);
    if ($countError !== "") {
        return ["total" => 0, "detail" => "", "error" => $countError];
    }

    $total = 0;
    $partsDetail = [];
    foreach ($current as $table => $count) {
        $diff = $count - (int)($baseline[$table] ?? 0);
        if ($diff > 0) {
            $total += $diff;
            $partsDetail[] = $table . '=' . $diff;
        }
    }
    return ['total' => $total, 'detail' => implode(', ', $partsDetail), 'error' => ''];
}

function qaProvisionDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $dbPass, string $qaDb): bool
{
    crmRequireTestDatabaseName($qaDb, 'provision');
    $safePass = str_replace(['\\', "'"], ['\\\\', "''"], $dbPass);
    $safeUser = str_replace(['\\', "'"], ['\\\\', "''"], $dbUser);
    $sql = "CREATE DATABASE IF NOT EXISTS `{$qaDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
    foreach (array_values(array_unique(['localhost', $dbHost])) as $host) {
        // CREATE USER IF NOT EXISTS works on MySQL 8 and MariaDB; ALTER USER
        // ensures password changes take effect for existing users.
        $safeHost = str_replace(['\\', "'"], ['\\\\', "''"], $host);
        $sql .= " CREATE USER IF NOT EXISTS '{$safeUser}'@'{$safeHost}' IDENTIFIED BY '{$safePass}';"
            . " ALTER USER '{$safeUser}'@'{$safeHost}' IDENTIFIED BY '{$safePass}';"
            . " GRANT ALL PRIVILEGES ON `{$qaDb}`.* TO '{$safeUser}'@'{$safeHost}';";
    }
    // Send SQL over stdin so cmd.exe cannot expand %..% or ! in passwords.
    $cmd = [$mysqlBin];
    $defaults = (string)($GLOBALS['qaMysqlDefaultsFile'] ?? '');
    $env = getenv() ?: [];
    if ($defaults !== '' && is_file($defaults)) {
        $cmd[] = '--defaults-extra-file=' . $defaults;
    } else {
        $cmd[] = '-h' . $dbHost;
        $cmd[] = '-P' . $dbPort;
        $cmd[] = '-u' . $adminUser;
        $env['MYSQL_PWD'] = $adminPass;
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        fwrite(STDERR, "QA DB provision failed: mysql could not be started\n");
        return false;
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    if ($rc !== 0) {
        fwrite(STDERR, "QA DB provision failed:\n" . trim($stdout . "\n" . $stderr) . "\n");
    }
    return $rc === 0;
}

function qaBuildBaseline(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, ?string &$error = null): bool
{
    crmRequireTestDatabaseName($qaDb, 'baseline import');
    $error = null;
    $baseline = dirname(__DIR__, 2) . '/crm/sql/proars_crm_baseline.sql';
    if (!is_file($baseline)) {
        $error = 'baseline dump not found: ' . $baseline;
        return false;
    }
    // Reuse the shared MySQL option file (created at run start) so the
    // password is never on the command line and no second .cnf is needed.
    $defaultsFile = (string)($GLOBALS['qaMysqlDefaultsFile'] ?? '');
    // On Windows, shell redirection is needed for large SQL files; use a
    // temporary .bat file to run mysql with the option file.
    $importRunId = getmypid() . '_' . bin2hex(random_bytes(4));
    $importLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_baseline_import_' . $importRunId . '.log';
    @unlink($importLog);
    $batFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_baseline_import_' . $importRunId . '.bat';
    $bat = "@echo off
"
        . '"' . $mysqlBin . '" --defaults-extra-file="' . $defaultsFile . '"'
        . ' ' . $qaDb . ' < "' . $baseline . '"'
        . ' > "' . $importLog . '" 2>&1' . "
"
        . 'exit /b %ERRORLEVEL%' . "
";
    file_put_contents($batFile, $bat);
    $cmd = escapeshellarg($batFile);
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    @unlink($batFile);
    if ($rc !== 0) {
        $tail = '';
        if (is_file($importLog)) {
            $lines = file($importLog, FILE_IGNORE_NEW_LINES);
            $tail = implode(' ', array_slice($lines ?: [], -5));
        }
        $error = 'mysql import exited with rc=' . $rc . '.' . ($tail !== '' ? ' ' . $tail : '');
        @unlink($importLog);
        return false;
    }
    @unlink($importLog);
    // An import that returns 0 but leaves no core tables is still a broken setup.
    [$checkRc, $checkOut] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-N -B -e ' . escapeshellarg("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$qaDb}' AND table_name IN ('users','settings','migrations')"));
    $tableCount = $checkRc === 0 ? (int)trim((string)($checkOut[0] ?? '0')) : 0;
    if ($checkRc !== 0 || $tableCount < 3) {
        $error = 'baseline schema missing after import (core tables found: ' . $tableCount . ')';
        return false;
    }
    return true;
}

function qaBaselineFailure(string $stage, string $detail): never
{
    $message = 'QA DB baseline import failed' . ($stage !== '' ? " ({$stage})" : '') . ': ' . $detail;
    fwrite(STDERR, "qaBuildBaseline failed: {$message}\n");
    echo "[FAIL] {$message}\n";
    $GLOBALS['runRegressionJunitResults'][] = [
        'name' => 'qa_baseline_import',
        'passed' => false,
        'duration' => 0.0,
        'message' => $message,
    ];
    $GLOBALS['runRegressionFailed'] = 1;
    $GLOBALS['runRegressionFailedNames'] = ['qa_baseline_import'];
    exit(1);
}

function qaCleanupDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): void
{
    crmRequireTestDatabaseName($qaDb, 'cleanup');
    qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-e ' . escapeshellarg("DROP DATABASE IF EXISTS `{$qaDb}`;"));
}

$tests = [
    'secrets' => ['label' => 'Parola şifreleme ve anahtar sürümleme/rotasyon', 'script' => 'secret_rotation_regression.php'],
    'email' => ['label' => 'E-posta yetki, veri görünürlüğü, CSRF, menü ve İlgili Mailler kartı', 'script' => 'email_security_regression.php'],
    'email_phase3' => ['label' => 'E-posta faz 3 regresyon'],
    'email_scope' => ['label' => 'E-posta arama kapsamı: klasör/tüm posta sonuçları ve AJAX sayfa parametreleri'],
    'email_attachment_cleanup' => ['label' => 'E-posta ek temizliği: kalıcı silmede ek dosyaları temizlenir'],
    'email_task' => ['label' => 'E-posta görevi oluşturma yetkisi: manage oluşturur, view kart/form görmez ve POST 403', 'script' => 'email_task_permission_regression.php'],
    'email_sync' => ['label' => 'E-posta senkronizasyon regresyon testi (manuel, otomatik, tekrar kayıt, hata UI)'],
    'email_sync_save_failure_repeat' => ['label' => 'E-posta senkron kaydetme hatası (tekrar): UID 4 en fazla 3 kez denenir (imleç UID 4 önünde kalır), ardından atlanır ve imleç ilerler (fake IMAP)'],
    'email_sync_save_success_repeat' => ['label' => 'E-posta senkron basarili retry: hata giderilince UID kaydedilir, kalici hata satiri silinir (fake IMAP)', 'script' => 'email_sync_save_success_repeat_regression.php'],
    'email_sync_health_dashboard' => ['label' => 'E-posta eşitleme sağlık paneli: başarısız UID kalıcı hata satırı olarak görünür'],
    'email_sync_concurrency' => ['label' => 'E-posta senkron eşzamanlılığı: aynı hesap için ikinci koşu kilitlenir, mail iki kez indirilmez, UID durumu korunur (fake IMAP sunucusu gerekir)'],
    'email_sync_kill_resume' => ['label' => 'E-posta senkron yarıda kesilme: öldürülen koşudan sonra ikinci koşu yalnızca eksik mailleri içe aktarır, UID durumu korunur (fake IMAP sunucusu gerekir)'],
    'email_mime_charset' => ['label' => 'E-posta gövde okuma: eksik/geçersiz charset, UTF-8 ve JSON güvenliği'],
    'email_imap_sync_read' => ['label' => 'IMAP senkron: okunmuş mailler ve gövde okuma (sahte IMAP sunucusu)'],
    'email_page_load_guard' => ['label' => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi'],
    'email_page_load_slow_smtp' => ['label' => 'E-posta yavaş SMTP sayfa açılışı guard: 5 saniyelik bütçe aşılmaz'],
    'email_outbox' => ['label' => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı'],
    'email_retry' => ['label' => 'E-posta kuyruk retry / backoff / stuck recovery'],
    'email_delete_linked' => ['label' => 'E-posta bağlı maili silme: mail → bağlı kayıda kopyalanır → Çöp kutusuna taşınır'],
    'email_imap_folder' => ['label' => 'IMAP klasör senkronu ve bayrak aktarımı: 60li parçacık senkronu ve bayraktransferi'],
    'email_phase1' => ['label' => 'E-posta 1. faz regresyon: eklilerin diskte tutulması, kopyala, IMAP bayrak yardımcıları'],
    'email_phase2' => ['label' => 'E-posta 2. faz regresyon: konu grubu, toplu işlem, yıldızlılar, alıcı önerisi, imza, gönderim kuyruğu / geri al, yanıt işaretleri, hesap rozetleri, OAuth alanları'],
    'calls' => ['label' => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama'],
    'calls_reference_time' => ['label' => 'Çağrı referans zamanı ve answered_at SQL bağlama regresyon testi'],
    'softphone_smoke' => ['label' => 'WebRTC softphone duman testi: sayfa/varlık, SIP config parolası, CSRF, çağrı yaşam döngüsü'],
    'soft_delete_permission' => ['label' => 'Soft-delete işleyicileri: yetki, CSRF ve geçerli başarı (calls, customers, quotes, orders, tickets)', 'script' => 'soft_delete_permission_http_regression.php'],
    'save_permission' => ['label' => 'Save isleyicileri: yetki, CSRF ve gecerli basari', 'script' => 'save_permission_http_regression.php'],
    'calls_widget_js' => ['label' => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme'],
    'telephony' => ['label' => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme', 'script' => 'telephony_adapter_regression.php'],
    'telephony_worker_lock' => ['label' => 'Santral işçisi tek örnek kilidi: kilit doluysa süreç iş yapmadan çıkar'],
    'telephony_worker_connection_log' => ['label' => 'Santral işçisi bağlantı hatası logu: hata bir kez yazılır, tekrar basılmaz'],
    'telephony_worker_db_reconnect' => ['label' => 'Santral işçisi veritabanı kopma/yeniden bağlanma: tek log, tekrar yok, çalışmaya devam'],
    'telephony_worker_health_check' => ['label' => 'Santral işçisi --health-check: kilit yok, sağlık kaydı yok/bayat/ileri tarihli, sağlıklı durum ve DB seçimi'],
    'telephony_worker_stale_closes' => ['label' => 'Santral işçisi eski mock çağrı kurtarma: yalnız eski ringing mock çağrı kapatılır'],
    'runner_baseline_failure' => ['label' => 'Regresyon koşucusu baseline içe aktarma hatası: hemen sıfır dışı çıkış, sıfır hata raporu yok'],
    'runner_sharding' => ['label' => 'Regresyon koşucusu shard/worker ortamını böler: 4 shard tam ve tekrarsız kapsam'],
    'runner_flaky_retry' => ['label' => 'Regresyon koşucusu flaky test retry: yeniden denemede gecen test sayilmaz, WARN yazilir, exit 1'],
    'migration_rollback_exclusion' => ['label' => 'Migration koşucusu: rollback dosyaları durum ve --all listesinden hariç'],
    'run_migration_ledger' => ['label' => 'Migration koşucusu kayıt defteri: dosya adı ve checksum doğru saklanır'],
    'migration_177_dedup' => ['label' => 'Migration 177 dedup: aynı kayıt için eski okunmamış satırlar silinir ve unique index yeniden oluşur'],
    'ci_shard_check' => ['label' => 'CI shard kapsam kontrolü: eksik, tekrar eden ve boş shard reddedilir'],
    'qa_database_guard' => ['label' => 'QA veritabanı koruması: non-QA engelleme, QA erişimi ve e2e_seed.php'],
    'telephony_connection_watch' => ['label' => 'Santral bağlantı hatası izleyici: eşik, tekrar azaltma, toparlanma ve yapılandırılmış hata imzası'],
    'telephony_combined_alert' => ['label' => 'Sağlık kontrolü + bağlantı izleyicisi: aynı AMI/ARI kesintisinde tek uyarı'],
    'telephony_health_single_instance' => ['label' => 'Santral sağlık/bağlantı izleme tek örnek kilidi ve atomik durum/uyarı yazımı'],
    'telephony_health_contract' => ['label' => 'Santral sağlık kontrolü çıktı sözleşmesi ve uyarı kanalı: ayrı uyarılar, tekrar azaltma, toparlanma', 'script' => 'telephony_health_contract_regression.php', 'timeout' => 240],
    'telephony_health_admin' => ['label' => 'Admin santral sağlık yardımcıları: worker kalp atışı ve zamanlanmış görev durumları'],
    'telephony_health_log_folder' => ['label' => 'Santral sağlık betiği log klasörü SYSTEM profilinde çözülür'],
    'log_folder_resolution' => ['label' => 'SYSTEM log klasörü çözümlenmesi: kullanıcı profili ve env önceliği'],
    'telephony_preflight' => ['label' => 'Santral salt okunur ön kontrol: DNS, TCP, AMI, ARI ve WebSocket erişimi'],
    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi'],
    'telephony_trunk' => ['label' => 'SIP Trunk originate: trunk kanalı, dış hat öneki ve dahili modu uyumluluğu'],
    'telephony_trunk_http' => ['label' => 'SIP Trunk HTTP: trunk ayarları ve trunk modunda arama başlatma'],
    'telephony_trunk_check' => ['label' => 'Trunk kontrol betiği: sahte AMI/ARI ile JSON ve metin raporu, şifre maskeleme'],
    'telephony_trunk_check_failure' => ['label' => 'Trunk kontrolü kısmi/yavaş hata senaryoları: kimlik, zaman aşımı, bozuk JSON, gizli bilgi maskesi'],
    'supplier_invoice_null_handling' => ['label' => 'Tedarikçi faturası null değer işleme regresyon testi'],
    'calendar_delete' => ['label' => 'Takvimden aktivite silme: manage/view yetkisi, CSRF ve takvimden kalkma', 'script' => 'calendar_activity_delete_regression.php'],
    'activities_bulk_cancel' => ['label' => 'Aktivite toplu iptal: etkilenen kayıtlar için audit_log satırları'],
    'activities_bulk_ui' => ['label' => 'Aktivite toplu işlem arayüzü: manage için form, tümünü seç ve satır seçim kutuları; view kullanıcı bunları görmez'],
    'audit_cli_user_agent' => ['label' => 'CLI/Sistem auditLog kaydı user_agent işaretleyicileri'],
    'activities_bulk_ids' => ['label' => 'Aktivite toplu işlem kimlikleri: geçerli, tekrar, boş ve geçersiz değerler'],
    'activities_bulk_post' => ['label' => 'Aktivite toplu POST doğrulama: view 403, eksik/geçersiz CSRF, geçersiz durum ve 405'],
    'activities_bulk_audit_rollback' => ['label' => 'Aktivite toplu sorumlu/tarih değişikliği denetim hatasında geri alınır', 'script' => 'activities_bulk_audit_rollback_regression.php'],
    'calendar_permission' => ['label' => 'Takvim ve aktivite none/view/manage HTTP yetki: buton görünürlüğü, 403/405, CSRF', 'script' => 'calendar_activity_permission_http_regression.php'],
    'calendar_token_page' => ['label' => 'Takvim token sayfası: yalnız token sahibinin aktiviteleri, geçersiz token oturuma düşmez'],
    'calendar_token' => ['label' => 'Takvim abonelik tokenları: hash saklama, eski kayıt dönüşümü ve aktif bağlantılar'],
    'customer_360_timeline' => ['label' => 'Müşteri 360 zaman çizelgesi - tüm entity tipleri'],
    'global_search_entity' => ['label' => 'Global arama - calls, emails, orders entity sonuçları'],
    'sla_breach_email' => ['label' => 'SLA ihlal e-posta bildirimleri - assignee ve yönetici'],
    'sla_escalation_inapp' => ['label' => 'SLA eskalasyon in-app: ihlal edilen cagri icin aliciya uygulama ici bildirim olusur'],
    'dead_letter_cron_inapp' => ['label' => 'Dead-letter cron in-app: yeterli dead satir varsa yoneticilere uygulama ici bildirim olusur'],
    'dead_letter_frequency_cap' => ['label' => 'Dead-letter uyarı sıklık sınırı: her çalıştırmada en fazla 1 admin bildirir'],
    'itsm_sla' => ['label' => 'ITSM SLA motoru: süre hesabı ve ihlal kontrolleri'],
    'notification_deep_links' => ['label' => 'Bildirim derin baglantilari: ticket, invoice, order, customer, contract'],
    'notification_preferences' => ['label' => 'Bildirim tercihleri sayfasi: toggle ve sessiz saatler'],
    'notification_digest_preferences' => ['label' => 'Digest modu tercihi: admin ve self-service kayit/yukleme'],
    'notification_digest' => ['label' => 'Bildirim özeti: olaylar gruplanır ve tek e-posta çıkar'],
    'notification_digest_cron' => ['label' => 'Bildirim özeti cron/süreç: bekleyen digest işlenir'],
    'notification_business_events' => ['label' => 'Bildirim iş olayları: contract/invoice/sla anahtarları'],
    'notification_admin_preferences' => ['label' => 'Admin bildirim tercihleri sayfasi: rol korumasi, kullanici listesi ve kaydetme'],
    'notification_my_page' => ['label' => 'My notifications sayfasi redirect ve yukleme'],
    'notification_recipient_routing' => ['label' => 'Bildirim alıcı yönlendirme: ticket assignee ve in-app satırlar'],
    'notification_customer_order_invoice' => ['label' => 'Müşteri/Sipariş/Fatura bildirimleri: alıcı yönlendirme ve dedup'],
    'notification_resolve' => ['label' => 'Bildirim çözme: ticket kapanınca ilgili bildirimler is_read=1 ve resolved_at set edilir'],
    'notification_resolve_e2e_http' => ['label' => 'Bildirim cozme HTTP e2e: ticket durumu kapatilinca ilgili bildirimler cozulur'],
    'notification_unresolve' => ['label' => 'Bildirim geri alma: kapatilan bildirimler tekrar okunmadi durumuna doner'],
    'notification_acknowledge' => ['label' => 'Bildirim onaylama: acknowledged_at set edilir ve tekrarli cagri degistirmez'],
    'notification_queue_health' => ['label' => 'Bildirim kuyruğu sağlık kontrolü: sıkışmış kuyruk yöneticilere bildirilir'],
    'notification_queue_process' => ['label' => 'Bildirim kuyruğu işleme: kuyruktaki satırları işler, processed/sent/failed sayılarını döndürür'],
    'notification_idempotency' => ['label' => 'Bildirim dedup: aynı event+related_id ikinci çağrıda dedup edilir'],
    'notification_upsert' => ['label' => 'Bildirim upsert: aynı kullanıcı/kayıt için ikinci çağrıda tek satır korunur'],
    'notification_record_grouping' => ['label' => 'Bildirim kayıt düzeyinde gruplama: aynı kayıt için farklı olaylar tek bildirimde birleşir'],
    'notification_email_grouping' => ['label' => 'Bildirim e-posta gruplama: aynı kayıt için tek mail_outbox satırı'],
    'notification_delivery_controls' => ['label' => 'Bildirim teslimat kontrolleri: öncelikli kuyruk, test modu, tercih önbelleği'],
    'notification_inapp_grouping' => ['label' => 'Bildirim in-app gruplama: aynı kayıt için birden fazla uyarı tek okunmamış bildirime çöker'],
    'notification_quiet_hours' => ['label' => 'Kullanıcı sessiz saatleri: okunma/yazma aralığı kaydedilir'],
    'notification_quiet_deferred' => ['label' => 'Sessiz saatte gecikmeli bildirim: kuyruga yazılır'],
    'notification_dead_letter_retry' => ['label' => 'Dead-letter yeniden deneme: geçici hata yeniden denenir, kalıcı hata reddedilir'],
    'notification_rate_limit' => ['label' => 'Bildirim rate limit: 30/saat aşımı ertelenir, altıda gönderilir'],
    'notification_attachment_restore' => ['label' => 'Bildirim ek geri yükleme: veri ve yol ekleri kuyruktan işlenir ve temp dosyalar temizlenir'],


    'notification_cleanup' => ['label' => 'Bildirim temizliği: dedup, sessiz saat erteleme, kuyruk işleme'],
    'push_subscriptions' => ['label' => 'Web Push abonelik regresyonu: abonelik kaydedilir ve yönetilir'],
    'push_notification' => ['label' => 'Web Push gönderme: sendPushNotification çağrısı kütüphanede çökmemiş olur'],
    'notification_unsubscribe' => ['label' => 'Bildirim aboneliği iptali: geçerli imzalı token kabul edilir, geçersiz token reddedilir'],
    'customer_360' => ['label' => 'Müşteri 360 görünüm sayfası yükleme ve deep link çözümlenmesi'],
    'global_search' => ['label' => 'Global arama sayfası yükleme ve deep link çözümlenmesi'],
    'dashboard' => ['label' => 'Dashboard HTTP ve PHP hata kontrolü'],
    'permission_matrix_rollback' => ['label' => 'İzin matrisi geçmiş kaydı başarısız olunca geri alma', 'script' => 'portal_permission_matrix_rollback_regression.php'],
    'jobs' => ['label' => 'Zamanlanmış iş sağlığı ve yönetici uyarısı', 'script' => 'job_health_regression.php'],
    'live_cron_health' => ['label' => 'Canlı cron ve yedek dosyası hata/gecikme uyarıları'],
    'cron_archive_mail_outbox_old_schema' => ['label' => 'Mail outbox arşivi: eski şema (resent_at yok) uyumluluğu', 'script' => 'cron_archive_mail_outbox_old_schema_regression.php'],
    'restore_drill' => ['label' => 'Şifreli off-PC yedekten otomatik geri yükleme tatbikatı ve hata uyarısı'],
    'qa_db_provision_password' => ['label' => 'QA DB provision: !, % ve çift tırnak içeren şifrelerle iki kez provision, eski şifre çalışmaz yeni çalışır', 'timeout' => 120],
    'check_offsite_path' => ['label' => 'Off-PC yedek konumu kontrolü: env önceliği, boş dosya, eksik yol ve C: reddi', 'script' => 'check_offsite_path_regression.php', 'timeout' => 60],
    'daily_backup_offsitedir' => ['label' => 'Günlük yedek offsite dizini: PROARS_OFFSITE_DIR, offsite.txt ilk satırı, boş konum ve C: yolu reddi'],
    'daily_backup_offsite_copy' => ['label' => 'Günlük yedek off-PC kopya: PROARS_OFFSITE_DIR ayarliysa kopya yazilir, bos ise atlanir, C: yolunda hata', 'timeout' => 420],
    'daily_backup_offpc' => ['label' => 'Günlük yedek off-PC işleme: yol çözümlenir ve yedek kopyalanır'],
    'portal' => ['label' => 'Müşteri portalı RBAC: admin/editor/viewer GET ve CSRF jetonlu POST/PUT/DELETE erişimleri', 'script' => 'portal_rbac_http_regression.php'],
    'portal_roles' => ['label' => 'Müşteri portalı rol seçimi, user_role geçmişi ve geri alma', 'script' => 'portal_role_history_regression.php'],
    'portal_rbac_audit_trail' => ['label' => 'Portal rol/yetki denetim izi: kim, eski/yeni değer, zaman, IP ve yönetici görünümü', 'script' => 'portal_rbac_audit_trail_http_regression.php'],
    'portal_rbac_revert' => ['label' => 'Portal RBAC geçmiş geri alma: yetki matrisi, kullanıcı rolü ve geçersiz kayıtlar', 'script' => 'portal_rbac_history_revert_regression.php'],
    'portal_seed_defaults' => ['label' => 'Portal tohum varsayılanları: PHP ile migrate_116 karşılaştırması'],
    'portal_manage_capability' => ['label' => 'Portal manage yetkisi kapsamı: ticket yetkileri açılır, diğer modüller kapalı kalır'],
    'portal_viewer_ticket_object_access_http' => ['label' => 'Portal viewer ticket nesne erişimi HTTP: başka ticket açma ve not ekleme engellenir'],
    'portal_rbac_catalog' => ['label' => 'Portal RBAC katalog tutarlılığı: modül, yetki, menü, düğme, tohum ve test kaynakları'],
    'portal_health' => ['label' => 'Admin sağlık sayfası portal rol tohum uyarısı', 'script' => 'portal_health_seed_warning_regression.php'],
    'portal_stale_permissions' => ['label' => 'Portal stale cache: yetki değişikliği anında etkili olur'],
    'portal_active_session_changes' => ['label' => 'Portal aktif oturum: rol düzenleme, yetki matrisi ve hesap devre dışı anında etkili olur', 'script' => 'portal_active_session_changes_http_regression.php'],
    'migration_123' => ['label' => 'Migration 123 portal rol varsayılan düzeltmesi', 'script' => 'portal_migration_123_regression.php'],
    'migration_131' => ['label' => 'Migration 131 portal kullanılmayan yetki temizliği', 'script' => 'portal_migration_131_regression.php'],
    'portal_rbac_matrix' => ['label' => 'Portal RBAC HTTP matris: GET/POST/PUT/DELETE yetki ve CSRF', 'script' => 'portal_rbac_matrix_http_regression.php'],
    'portal_permission_matrix_concurrency' => ['label' => 'Portal yetki matrisi eşzamanlı kaydetme: eski sürüm reddedilir', 'script' => 'portal_permission_matrix_concurrency_http_regression.php'],
    'portal_ticket_object_access' => ['label' => 'Portal ticket nesne erişimi: başka ticket açma ve not ekleme', 'script' => 'portal_ticket_object_access_http_regression.php'],
    'portal_cross_customer_id' => ['label' => 'Portal müşteriler arası ID erişimi: ticket, sipariş, teklif, sözleşme ve ekler', 'script' => 'portal_cross_customer_id_access_http_regression.php'],
    'portal_rbac_compat' => ['label' => 'Portal RBAC geriye dönük uyumluluk: boş rol varsayılanı ve eski oturum'],
    'portal_profile_update_order' => ['label' => 'Portal profil güncellemede e-posta doğrulama sırası'],
    'definer_regex' => ['label' => 'Definer regex testi: trigger ve routine DEFINER yorumlari kaldirilir'],
    'restore_drill_weekly' => ['label' => 'Haftalik geri yukleme tatbikati: yedek/tablo varlik kontrolleri ve tablo eksik mesaji'],
    'restore_drill_large_archive' => ['label' => 'End-to-end tatbikat: multi-chunk PROARSBAK2 arsivi (>1 MiB) calistirilir ve dosyalar byte-for-byte karsilastirilir'],
];
$projectRoot = dirname(__DIR__, 2);
$args = array_slice($argv, 1);
$listOnly = false;
$changedOnly = false;
$testTimeout = 120;
$parallel = max(1, (int)(getenv('CRM_PARALLEL') ?: 1));
$positional = [];
foreach ($args as $a) {
    if ($a === '--list' || $a === '-h') {
        $listOnly = true;
    } elseif ($a === '--changed') {
        $changedOnly = true;
    } elseif (preg_match('/^--timeout=(\d+)$/', $a, $m)) {
        $testTimeout = (int)$m[1] > 0 ? (int)$m[1] : 120;
    } elseif (preg_match('/^--parallel=(\d+)$/', $a, $m)) {
        $parallel = max(1, (int)$m[1]);
    } elseif (preg_match('/^--junit=(.+)$/', $a, $m)) {
        putenv('CRM_JUNIT_FILE=' . $m[1]);
    } elseif (!str_starts_with($a, '-')) {
        $positional[] = $a;
    }
}
$args = $positional;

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
$fullSuite = (count($selected) === count($tests));
$GLOBALS['runRegressionSelected'] = array_keys($selected);

// --changed: run only tests whose source files changed since the last commit.
if ($changedOnly) {
    $changedFiles = [];
    exec('git -C ' . escapeshellarg($projectRoot) . ' diff --name-only HEAD 2>&1', $changedFiles);
    // Also include untracked new test files.
    $untracked = [];
    exec('git -C ' . escapeshellarg($projectRoot) . ' ls-files --others --exclude-standard 2>&1', $untracked);
    $changedFiles = array_merge($changedFiles, $untracked);

    // Build reverse map: script relative path => test key.
    $scriptToTest = [];
    foreach ($tests as $key => $t) {
        $scriptToTest['crm/tests/' . $t['script']] = $key;
    }

    $changedTests = [];
    foreach ($changedFiles as $file) {
        $file = trim(str_replace('\\', '/', $file));
        if (isset($scriptToTest[$file])) {
            $changedTests[$scriptToTest[$file]] = true;
        }
    }

    $selected = array_intersect_key($selected, $changedTests);
    if (empty($selected)) {
        echo "Degisen test betigi bulunamadi.\n";
        exit(0);
    }

}

// Shard: CRM_SHARD_* splits the selected suite into contiguous shards.
$shardIndex = (int)(getenv('CRM_SHARD_INDEX') ?: 0);
$shardTotal = (int)(getenv('CRM_SHARD_TOTAL') ?: 1);
if ($shardTotal > 1) {
    if ($shardIndex < 0 || $shardIndex >= $shardTotal) {
        fwrite(STDERR, "Gecersiz shard indeksi: {$shardIndex} (toplam {$shardTotal})\n");
        exit(2);
    }
    $names = array_keys($selected);
    $count = count($names);
    $start = intdiv($shardIndex * $count, $shardTotal);
    $end = intdiv(($shardIndex + 1) * $count, $shardTotal);
    $selected = array_fill_keys(array_slice($names, $start, $end - $start), true);
}

// Worker: CRM_WORKER_* splits the selected suite into contiguous workers.
$workerIndex = (int)(getenv('CRM_WORKER_INDEX') ?: 0);
$workerTotal = (int)(getenv('CRM_WORKER_TOTAL') ?: 1);
if ($workerTotal > 1) {
    if ($workerIndex < 0 || $workerIndex >= $workerTotal) {
        fwrite(STDERR, "Gecersiz worker indeksi: {$workerIndex} (toplam {$workerTotal})\n");
        exit(2);
    }
    $names = array_keys($selected);
    $count = count($names);
    $start = intdiv($workerIndex * $count, $workerTotal);
    $end = intdiv(($workerIndex + 1) * $count, $workerTotal);
    $selected = array_fill_keys(array_slice($names, $start, $end - $start), true);
}


// Verify every registered test script exists before listing or running tests.
$missingScripts = [];
foreach ($tests as $name => $test) {
    $scriptRel = 'crm/tests/' . ($test['script'] ?? $name . '_regression.php');
    if (!is_file($projectRoot . '/' . $scriptRel)) {
        $missingScripts[] = "{$name}: {$scriptRel}";
    }
}
if ($missingScripts) {
    fwrite(STDERR, "Test betiği bulunamadı; suite başlatılmadı:\n  - " . implode("\n  - ", $missingScripts) . "\n");
    exit(2);
}

if ($listOnly) {
    foreach (array_keys($selected) as $name) {
        echo "{$name}: {$tests[$name]['label']}\n";
    }
    exit(0);
}

// Parallel execution: split the selected tests into chunks, each in its own
// child process with its own QA database and HTTP port.
if ($parallel > 1) {
    $testNames = array_keys($selected);
    $chunkSize = max(1, (int)ceil(count($testNames) / $parallel));
    $chunks = array_chunk($testNames, $chunkSize);
    $basePort = (int)(getenv('CRM_TEST_PORT') ?: 8099);
    $procs = [];
    $anyFailed = false;
    foreach ($chunks as $i => $chunk) {
        $env = getenv() ?: [];
        $env['CRM_PARALLEL'] = '1';
        $env['CRM_DB_NAME'] = preg_replace('/[^A-Za-z0-9_]/', '_', (string)$requestedBaseDb) . '_p' . $i;
        $env['CRM_TEST_PORT'] = (string)($basePort + $i);
        $cmd = array_merge([PHP_BINARY, __FILE__, '--timeout=' . $testTimeout], $chunk);
        $proc = proc_open($cmd, [], $pipes, $projectRoot, $env);
        if (is_resource($proc)) {
            $procs[$i] = $proc;
        } else {
            fwrite(STDERR, "Parallel worker {$i} could not be started.\n");
            $anyFailed = true;
        }
    }
    foreach ($procs as $i => $proc) {
        $workerExit = proc_close($proc);
        if ($workerExit !== 0) {
            $anyFailed = true;
            fwrite(STDERR, "Parallel worker {$i} failed (exit code {$workerExit}).\n");
        }
    }
    exit($anyFailed ? 1 : 0);
}

// Use a dedicated per-run QA database so runs cannot reset each other.
$qaDb = $requestedBaseDb . '_' . getmypid();
crmRequireTestDatabaseName($qaDb, 'run_regression.php QA DB');
putenv('CRM_DB_NAME=' . $qaDb);

// Resolve PHP binary + ini for server and test execution.
$php = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '' && is_file($ini)) {
    $php[] = '-c';
    $php[] = $ini;
}
// Each run starts from a clean per-run QA database built from the committed baseline dump.
$dbHost = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('CRM_DB_PORT') ?: '3307';
$dbUser = getenv('CRM_DB_USER') ?: 'proars_app';
$mysqlBin = getenv('CRM_MYSQL_BIN') ?: ((PHP_OS_FAMILY === 'Windows')
    ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
    : 'mysql');
// Resolve DB passwords from env, or fall back to local.php.
// Default admin credentials use the app account (proars_app), matching port 3307.
$dbPass = getenv('CRM_DB_PASS') ?: null;
$adminUser = getenv('CRM_DB_ADMIN_USER') ?: 'proars_app';
$adminPass = getenv('CRM_DB_ADMIN_PASS') ?: null;
if ($dbPass === null || $adminPass === null) {
    $localFile = $projectRoot . '/crm/config/local.php';
    if (is_file($localFile)) {
        require_once $localFile;
    }
    $localPass = defined('DB_PASS') ? DB_PASS : null;
    $rootPass = defined('MYSQL_ROOT_PASS') ? MYSQL_ROOT_PASS : null;
    $dbPass ??= $localPass;
    $adminPass ??= $adminUser === 'root' ? ($rootPass ?? $localPass) : ($localPass ?? $rootPass);
}
if ($dbPass === null || $dbPass === '') {
    fwrite(STDERR, "CRM_DB_PASS not set and not found in local.php.
");
    exit(1);
}
$adminPass = $adminPass ?? '';
if ($adminPass === '') {
    fwrite(STDERR, "CRM_DB_ADMIN_PASS is not set (no MYSQL_ROOT_PASS in local.php).
");
    fwrite(STDERR, "Each run creates a new QA database. Set CRM_DB_ADMIN_PASS or define MYSQL_ROOT_PASS in local.php.
");
    exit(1);
}

$runStartedAt = microtime(true);

// Each run gets a private temp folder for logs, sessions and the MySQL option file.
$qaRunTmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'proars_regression_' . getmypid() . '_' . bin2hex(random_bytes(4));
$GLOBALS['qaRunTmpDir'] = $qaRunTmpDir;
if (!mkdir($qaRunTmpDir, 0700, true) && !is_dir($qaRunTmpDir)) {
    fwrite(STDERR, "QA run temp folder could not be created: {$qaRunTmpDir}\n");
    exit(1);
}
// Shared session save path for the built-in server and test processes.
$php[] = '-d';
$php[] = 'session.save_path=' . $qaRunTmpDir;
$qaMysqlDefaultsFile = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'mysql.cnf';
$qaMysqlDefaults = "[client]\n"
    . 'host=' . qaMysqlOptionValue($dbHost) . "\n"
    . 'port=' . (int)$dbPort . "\n"
    . 'user=' . qaMysqlOptionValue($adminUser) . "\n"
    . 'password=' . qaMysqlOptionValue($adminPass) . "\n"
    . "max_allowed_packet=64M\n";
if (file_put_contents($qaMysqlDefaultsFile, $qaMysqlDefaults) === false) {
    fwrite(STDERR, "QA MySQL option file could not be written: {$qaMysqlDefaultsFile}\n");
    exit(1);
}
@chmod($qaMysqlDefaultsFile, 0600);
$GLOBALS['qaMysqlDefaultsFile'] = $qaMysqlDefaultsFile;
putenv('CRM_TEST_TMP_DIR=' . $qaRunTmpDir);

// DB health check: fail fast if MySQL is unreachable. Runs after the option
// file exists so passwords with special characters work on every platform.
$healthOk = false;
$healthDetail = '';
for ($healthAttempt = 1; $healthAttempt <= 3; $healthAttempt++) {
    [$healthCode, $healthOut] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-N -B -e ' . escapeshellarg('SELECT 1'));
    $healthDetail = trim(implode(' ', $healthOut));
    if ($healthCode === 0 && $healthDetail === '1') {
        $healthOk = true;
        break;
    }
    if ($healthAttempt < 3) {
        sleep(2);
    }
}
if (!$healthOk) {
    fwrite(STDERR, "MySQL health check failed: could not connect to {$dbHost}:{$dbPort} after 3 attempts."
        . ($healthDetail !== '' ? " Last error: {$healthDetail}" : '') . "\n");
    @unlink($qaMysqlDefaultsFile);
    @rmdir($qaRunTmpDir);
    exit(1);
}

// Register cleanup + history persistence on shutdown so they survive early exits.
register_shutdown_function(static function () use ($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, $runStartedAt, $qaRunTmpDir, $fullSuite, &$fakeImapProc, &$serverProc): void {
    $testsRan = isset($GLOBALS['runRegressionPassed']);
    qaCleanupDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    foreach ([$serverProc, $fakeImapProc] as $proc) {
        if (is_resource($proc)) {
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }
    foreach (glob($qaRunTmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $tmpFile) {
        if (is_file($tmpFile)) { @unlink($tmpFile); }
    }
    @rmdir($qaRunTmpDir);
    foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fake_imap_state_*.json') ?: [] as $tmpFile) {
        if (is_file($tmpFile)) { @unlink($tmpFile); }
    }
    foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fake_imap_*.log') ?: [] as $tmpFile) {
        if (is_file($tmpFile)) { @unlink($tmpFile); }
    }

    // Append this run to qa_test_history.json with a full_suite flag.
    if ($testsRan) {
        $finalLeakCount = -1;
        try {
            $finalLeakResult = qaFindLeftoverQaRows($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
            if ($finalLeakResult['error'] === '') {
                $finalLeakCount = (int)$finalLeakResult['total'];
            }
        } catch (Throwable $ignored) {}
        $historyFile = getenv('CRM_TEST_HISTORY_FILE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_test_history.json');
        $history = [];
        if (is_file($historyFile)) {
            $decoded = json_decode((string)@file_get_contents($historyFile), true);
            if (is_array($decoded)) { $history = $decoded; }
        }
        $history[] = [
            'full_suite' => $fullSuite,
            'ran_tests' => array_values((array)($GLOBALS['runRegressionSelected'] ?? [])),
            'failed_tests' => array_values((array)$GLOBALS['runRegressionFailedNames']),
            'retried_tests' => array_values((array)($GLOBALS['runRegressionRetried'] ?? [])),
            'duration_ms' => (int)round((microtime(true) - $runStartedAt) * 1000),
            'passed' => (int)$GLOBALS['runRegressionPassed'],
            'failed' => (int)$GLOBALS['runRegressionFailed'],
            'leak_count' => $finalLeakCount,
            'timestamp' => date('c'),
        ];
        $written = @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        if ($written !== false) {
            echo "Kosu gecmisi: {$historyFile}\n";
        }
    }

    // Always write JUnit XML on exit when CRM_JUNIT_FILE is set or --junit was used.
    $junitFile = getenv('CRM_JUNIT_FILE');
    if ($junitFile !== false && $junitFile !== '') {
        $jr = $GLOBALS['runRegressionJunitResults'] ?? [];
        $failCount = isset($GLOBALS['runRegressionFailed']) ? (int)$GLOBALS['runRegressionFailed'] : 0;
        $xml = '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="proars_regression" tests="' . count($jr) . '" failures="' . $failCount . '">';
        foreach ($jr as $r) {
            $xml .= '<testcase name="' . htmlspecialchars($r['name'], ENT_XML1) . '">';
            if (!empty($r['warning'])) {
                $xml .= '<warning message="' . htmlspecialchars((string)$r['warning'], ENT_XML1) . '"/>';
            } elseif (!$r['passed']) {
                $msg = (string)($r['message'] ?? 'exit code non-zero');
                if (!empty($r['timeout'])) {
                    $msg = '[TIMEOUT] ' . $msg;
                }
                $xml .= '<failure message="' . htmlspecialchars($msg, ENT_XML1) . '"/>';
            }
            $xml .= '</testcase>';
        }
        $xml .= '</testsuite></testsuites>';
        @file_put_contents($junitFile, $xml);
    }
});
if (!qaProvisionDatabase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb)) {
    qaBaselineFailure('provision', 'QA DB provision failed.');
}
echo "QA DB: {$qaDb}\n";
echo "Building QA DB from baseline schema ...\n";
$baselineError = null;
if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $baselineError)) {
    qaBaselineFailure('startup', (string)$baselineError);
}
// Snapshot clean baseline row counts so the leak check can detect any leftover row.
$GLOBALS['qaBaselineCountsFile'] = ($GLOBALS['qaRunTmpDir'] ?? sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qa_baseline_counts.json';
qaSnapshotBaselineCounts($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $GLOBALS['qaBaselineCountsFile']);
echo "QA DB ready.\n\n";

// Migration guard: portal tests need portal_role_capabilities table in the QA DB.
$portalTests = array_filter(array_keys($selected), static fn($k) => str_starts_with($k, 'portal'));
if (!empty($portalTests)) {
    try {
        $guardPdo = new PDO(
            'mysql:host=' . $dbHost . ';port=' . $dbPort . ';dbname=' . $qaDb . ';charset=utf8mb4',
            $dbUser,
            (string)$dbPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $cnt = (int)$guardPdo->query('SELECT COUNT(*) FROM portal_role_capabilities')->fetchColumn();
        if ($cnt === 0) {
            fwrite(STDERR, "ERROR: portal_role_capabilities table is empty. Run e2e_seed.php or migrate_116.\n");
            exit(1);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "ERROR: portal_role_capabilities table missing: " . $e->getMessage() . "\n");
        exit(1);
    }
}

// Tests must use our own server: an external server may point at another DB.
$serverHost = '127.0.0.1';
$serverPort = (int)(getenv('CRM_TEST_PORT') ?: (8099 + (getmypid() % 500)));

// Start our own built-in PHP server on the QA database.
$serverLog = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'server.log';
$serverEnv = getenv() ?: [];
// Ensure the built-in server always uses the QA database and resolved credentials.
$serverEnv['CRM_DB_NAME'] = $qaDb;
$serverEnv['CRM_DB_HOST'] = $dbHost;
$serverEnv['CRM_DB_PORT'] = $dbPort;
$serverEnv['CRM_DB_USER'] = $dbUser;
$serverEnv['CRM_DB_PASS'] = $dbPass;
$serverEnv['CRM_TEST_TMP_DIR'] = $qaRunTmpDir;
$serverProc = null;

// Port sahibi: Windows'ta dinleyen surecin PID'i, yoksa 0.
$portOwnerPid = static function (int $port): int {
    if (PHP_OS_FAMILY !== 'Windows') { return 0; }
    $out = [];
    @exec('netstat -ano -p TCP', $out);
    foreach ($out as $line) {
        if (preg_match('/^\s*TCP\s+\S+:(\d+)\s+\S+:\d+\s+LISTENING\s+(\d+)\s*$/i', $line, $m) !== 1) { continue; }
        if ((int)$m[1] === $port) { return (int)$m[2]; }
    }
    return 0;
};

$processImageName = static function (int $pid): string {
    $out = [];
    @exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH', $out);
    foreach ($out as $line) {
        $cols = str_getcsv($line);
        if (count($cols) >= 2 && (int)$cols[1] === $pid) { return strtolower($cols[0]); }
    }
    return '';
};

// Eski bir PHP sunucusu portu tutuyorsa kapat; yabanci surece dokunma.
$freeServerPort = static function (int $port) use ($portOwnerPid, $processImageName): bool {
    if (PHP_OS_FAMILY !== 'Windows') { return true; }
    $owner = $portOwnerPid($port);
    if ($owner <= 0) { return true; }
    $image = $processImageName($owner);
    if (!in_array($image, ['php.exe', 'php-cgi.exe'], true)) {
        fwrite(STDERR, "Port {$port} baska bir uygulama tarafindan kullaniliyor: {$image} (PID {$owner}).\n");
        return false;
    }
    fwrite(STDERR, "Port {$port} eski PHP sunucusunda (PID {$owner}); kapatiliyor.\n");
    @exec('taskkill /F /PID ' . $owner, $killOut, $killRc);
    for ($i = 0; $i < 30; $i++) {
        if ($portOwnerPid($port) <= 0) { return true; }
        usleep(100000);
    }
    fwrite(STDERR, "Port {$port} kapatilamadi (PID {$owner}, taskkill rc={$killRc}).\n");
    return false;
};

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
    // Cocuk surec yanit verene kadar bekle; olurse port doludur.
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($serverProc);
        if (!$status['running']) { break; }
        $fp = @fsockopen($serverHost, $port, $errno, $errstr, 0.2);
        if ($fp) { fclose($fp); return true; }
        usleep(100000);
    }
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        @proc_close($serverProc);
    }
    $serverProc = null;
    return false;
};
// Only guard/reuse an explicitly requested port; PID-based ports are fresh.
if (getenv('CRM_TEST_PORT') !== false && !$freeServerPort($serverPort)) { exit(1); }
if (!$startServer($serverPort)) {
    fwrite(STDERR, "PHP sunucusu baslatilamadi: {$serverHost}:{$serverPort}. Log: {$serverLog}
");
    exit(1);
}
$baseUrl = 'http://' . $serverHost . ':' . $serverPort . '/crm/';
echo "=== Proars CRM Regresyon Testleri ===\n";
echo "PHP: " . PHP_BINARY . "\nHTTP tabanı: {$baseUrl}\n";

// Start the fake IMAP server for the sync-save-failure tests on demand.
$fakeImapTests = ['email_sync_save_failure_repeat', 'email_sync_save_success_repeat', 'email_imap_folder'];
$fakeImapPort = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: 0);
$fakeImapProc = null;
$fakeImapReady = false;
$ensureFakeImap = static function () use (&$fakeImapProc, &$fakeImapReady, &$fakeImapPort): bool {
    // If a server is already running, verify it is still alive.
    if ($fakeImapReady && $fakeImapPort > 0) {
        $probe = @fsockopen('127.0.0.1', $fakeImapPort, $errno, $errstr, 0.3);
        if ($probe) {
            fclose($probe);
            return true;
        }
        // Process died; clean up before restarting.
        $fakeImapReady = false;
        if (is_resource($fakeImapProc)) {
            @proc_terminate($fakeImapProc);
            @proc_close($fakeImapProc);
        }
        $fakeImapProc = null;
        $fakeImapPort = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: 0);
    }
    // Start a new server (port 0 lets qaStartFakeImapServer pick a free one).
    $result = qaStartFakeImapServer($fakeImapPort > 0 ? $fakeImapPort : null);
    if ($result === null) {
        return false;
    }
    $fakeImapProc = $result[0];
    $fakeImapPort = $result[1];
    $fakeImapReady = true;
    return true;
};
if (array_intersect($fakeImapTests, array_keys($selected))) {
    $ensureFakeImap();
}

$passed = 0;
$failed = 0;
$failedNames = [];
$junitResults = [];
$GLOBALS["runRegressionJunitResults"] = &$junitResults;
$retryNeeded = false;
$retriedTests = [];
// Expose to shutdown function for history persistence across early exits.
$GLOBALS['runRegressionPassed'] = &$passed;
$GLOBALS['runRegressionRetried'] = &$retriedTests;
$GLOBALS['runRegressionFailed'] = &$failed;
$GLOBALS['runRegressionFailedNames'] = &$failedNames;

$currentTestTimeout = $testTimeout;
$recordFailure = static function (string $name, string $message, float $duration = 0.0, bool $timeout = false) use (&$failed, &$failedNames, &$junitResults, &$currentTestTimeout): void {
    if ($timeout) {
        $message = "{$name} testi zaman asimina ugradi (timeout: {$currentTestTimeout}s)";
    }
    echo "[FAIL] {$message}\n\n";
    $failed++;
    $failedNames[] = $name;
    $junitResults[] = ['name' => $name, 'passed' => false, 'message' => $message, 'duration' => round($duration * 1000, 1), 'timeout' => $timeout];
};
$runTestProcess = static function (array $command, array $env, string $logFile, int $timeout) use ($projectRoot): array {
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']];
    $pipes = [];
    $proc = proc_open($command, $descriptors, $pipes, $projectRoot, $env);
    if (!is_resource($proc)) {
        return [null, '', false];
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    $start = time();
    $exitCode = null;
    $timedOut = false;
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }
        if (time() - $start >= $timeout) {
            proc_terminate($proc);
            usleep(200000);
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
            $exitCode = 124;
            $timedOut = true;
            break;
        }
        usleep(200000);
    }
    proc_close($proc);
    $output = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    @unlink($logFile);
    return [$exitCode, $output, $timedOut];
};

// Only these (documented in FLAKY_TESTS.md) are retried once on failure.
$flakyTests = ['calendar_delete', 'calendar_permission'];

$testNames = array_keys($selected);
foreach ($testNames as $i => $name) {
    $test = $tests[$name];
    $currentTestTimeout = max($testTimeout, (int)($test['timeout'] ?? 0));
    $script = $projectRoot . '/crm/tests/' . ($test['script'] ?? $name . '_regression.php');
    // Rebuild the baseline before each test (except the first, which uses
    // the startup build) so rows cannot leak forward.
    if ($i > 0) {
        $restoreError = null;
        if (!qaBuildBaseline($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $restoreError)) {
            qaBaselineFailure("restore before {$name}", 'baseline rebuild failed: ' . (string)$restoreError);
        }
    }
    // Clear login attempts so the IP/username throttle does not carry over between tests.
    qaMysqlDatabaseRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, 'DELETE FROM login_attempts;');
    echo "--- [{$name}] {$test['label']} ---\n";
    if (in_array($name, $fakeImapTests, true) && !$ensureFakeImap()) {
        $recordFailure($name, "{$name}: sahte IMAP sunucusu 127.0.0.1:{$fakeImapPort} başlatılamadı");
        continue;
    }

    $command = array_merge($php, [$script]);
    if (in_array($name, $fakeImapTests, true)) {
        $command[] = (string)$fakeImapPort;
    }

    $testStart = microtime(true);
    $outLog = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'test_' . $name . '.log';
    $testEnv = getenv() ?: [];
    // A nested runner must pick its own port and not kill this run's server.
    unset($testEnv['CRM_TEST_PORT']);
    $testEnv['CRM_DB_NAME'] = $qaDb;
    $testEnv['CRM_TEST_BASE_URL'] = $baseUrl;
    $testEnv['CRM_TEST_TMP_DIR'] = $qaRunTmpDir;
    [$exitCode, $childOut, $timedOut] = $runTestProcess($command, $testEnv, $outLog, $currentTestTimeout);
    if ($exitCode === null) {
        $recordFailure($name, "Test başlatılamadı: {$name}");
        continue;
    }

    // Echo captured child output so failures are visible.
    if (trim($childOut) !== '') {
        echo $childOut;
        if (!str_ends_with($childOut, "\n")) { echo "\n"; }
    }

    if ($exitCode === 0 && str_starts_with(trim($childOut), '[SKIP]')) {
        $skipMsg = trim($childOut);
        if (stripos($skipMsg, "IMAP") !== false || stripos($skipMsg, "baslat") !== false || stripos($skipMsg, "erisilebilir") !== false) {
            $recordFailure($name, "{$name}: IMAP/server basarisizligi (atlandi SKIP): " . $skipMsg);
            continue;
        }
        echo "[SKIP] {$name}: platform sinirlamasi nedeniyle atlandi.

";
        continue;
    }

    // Fail the run if the test left tracked QA rows behind; name the leaking test.
    $leaks = qaFindLeftoverQaRows($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    if ($leaks['error'] !== '') {
        $recordFailure($name, "{$name}: QA leak check error: {$leaks['error']}", microtime(true) - $testStart);
        continue;
    }
    if ($leaks['total'] > 0) {
        $detail = $leaks['detail'] ?: 'unknown table';
        $recordFailure($name, "{$name}: QA leak check failed: {$leaks['total']} leftover QA row(s) in {$detail}", microtime(true) - $testStart);
        continue;
    }

    if ($exitCode === 0) {
        echo "[OK] {$name} testi gecti.\n\n";
        $passed++;
        $junitResults[] = ['name' => $name, 'passed' => true, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
    } elseif (in_array($name, $flakyTests, true)) {
        echo "[RETRY] {$name} testi ilk calisma basarisiz, bir kez deneme yapiliyor...\n\n";
        $retryOutLog = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'retry_' . $name . '.log';
        [$retryExitCode, $retryOut, $retryTimedOut] = $runTestProcess($command, $testEnv, $retryOutLog, $currentTestTimeout);
        $retryExitCode ??= 1;
        if (trim($retryOut) !== '') { echo $retryOut; }
        if ($retryExitCode === 0) {
            echo "[WARN] {$name} testi denemede gecti ama flakili gosterilmek icin build durduruluyor.\n\n";
            $retryNeeded = true;
            $retriedTests[] = $name;
            $junitResults[] = ['name' => $name, 'passed' => false, 'warning' => 'passed on retry', 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
        } else {
            $retryMsg = $retryTimedOut
                ? "{$name} testi denemede zaman asimina ugradi (timeout: {$currentTestTimeout}s)"
                : "{$name} testi deneme sonunda basarisiz (cikis kodu: {$retryExitCode})";
            $recordFailure($name, $retryMsg, microtime(true) - $testStart, $retryTimedOut);
        }
    } else {
        $failMsg = $timedOut
            ? "{$name} testi zaman asimina ugradi (timeout: {$currentTestTimeout}s)"
            : "{$name} testi basarisiz (cikis kodu: {$exitCode})";
        $recordFailure($name, $failMsg, microtime(true) - $testStart, $timedOut);
    }
}

// Per-test leak checks (above) already name the leaking test. A redundant
// final check is not needed and would only report a generic name.

// JUnit XML is written by the shutdown function (see below) so it is
// always emitted even on early exit or failure.

echo "=== ÖZET ===\n";
echo "Geçen test dosyası: {$passed}
";
echo "Başarısız test dosyası: {$failed}
";
if ($failedNames) { echo "Başarısız: " . implode(", ", $failedNames) . "
"; }
if ($retriedTests) { echo "Uyarı (denemede geçen): " . implode(", ", $retriedTests) . "
"; }

// Özet
$total = $passed + $failed;
echo "Toplam: {$total}
";
echo "Kapsama: {$passed}/{$total}
";
// Opsiyonel minimum kapsama kontrolü (CRM_TEST_COVERAGE_MIN env var)
$minCoverage = (float)(getenv('CRM_TEST_COVERAGE_MIN') ?: 0);
if ($minCoverage > 0) {
    if ($total > 0) {
        $pct = ($passed / $total) * 100;
        if ($pct < $minCoverage) {
            echo "Kapsama {$pct}% < minimum {$minCoverage}%
";
            exit(1);
        }
    }
}

exit(($failed > 0 || $retryNeeded) ? 1 : 0);
