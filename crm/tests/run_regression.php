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

function qaClearLoginAttempts(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): void
{
    qaMysqlDatabaseRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, 'DELETE FROM login_attempts;');
}

/**
 * Count leftover seeded QA rows after a test. Empty result means clean.
 *
 * @return array{total:int, detail:string, error:string}
 */
function qaFindLeftoverQaRows(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): array
{
    $sql = "SELECT 'users' AS kind, COUNT(*) AS cnt FROM users WHERE username = 'qa_admin' OR email = 'qa_admin@example.invalid'"
        . " UNION ALL SELECT 'customers' AS kind, COUNT(*) AS cnt FROM customers WHERE email = 'qa1@example.invalid'"
        . " UNION ALL SELECT 'quotes' AS kind, COUNT(*) AS cnt FROM quotes WHERE quote_no = 'QA-QUOTE-1'";
    $cmd = qaMysqlBase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass)
        . ' -N -B ' . escapeshellarg($qaDb) . ' -e ' . escapeshellarg($sql) . ' 2>&1';
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        return ['total' => 0, 'detail' => '', 'error' => trim(implode(' ', $out))];
    }

    $total = 0;
    $parts = [];
    foreach ($out as $line) {
        $cols = explode("\t", trim($line));
        if (count($cols) < 2) {
            continue;
        }
        $count = (int)$cols[1];
        if ($count > 0) {
            $total += $count;
            $parts[] = $cols[0] . '=' . $count;
        }
    }

    return ['total' => $total, 'detail' => implode(', ', $parts), 'error' => ''];
}

function qaProvisionDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $dbUser, string $dbPass, string $qaDb): bool
{
    crmRequireTestDatabaseName($qaDb, 'provision');
    $safePass = str_replace(['\\', "'"], ['\\\\', "''"], $dbPass);
    // CREATE USER IF NOT EXISTS works on both MySQL 8 and MariaDB.
    $sql = "CREATE DATABASE IF NOT EXISTS `{$qaDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        . " CREATE USER IF NOT EXISTS '{$dbUser}'@'{$dbHost}' IDENTIFIED BY '{$safePass}';"
        . " GRANT ALL PRIVILEGES ON `{$qaDb}`.* TO '{$dbUser}'@'{$dbHost}';"
        . " CREATE USER IF NOT EXISTS '{$dbUser}'@'localhost' IDENTIFIED BY '{$safePass}';"
        . " GRANT ALL PRIVILEGES ON `{$qaDb}`.* TO '{$dbUser}'@'localhost';"
        . " CREATE USER IF NOT EXISTS '{$dbUser}'@'%' IDENTIFIED BY '{$safePass}';"
        . " GRANT ALL PRIVILEGES ON `{$qaDb}`.* TO '{$dbUser}'@'%';";
    // Add FLUSH PRIVILEGES to ensure grant tables are updated immediately.
    $sql .= '; FLUSH PRIVILEGES;';
    $sqlFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_qa_provision_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sql';
    if (file_put_contents($sqlFile, $sql) === false) {
        fwrite(STDERR, "QA DB provision SQL file could not be written.
");
        return false;
    }
    try {
        [$rc, $out] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '< ' . escapeshellarg(str_replace(chr(92), '/', $sqlFile)));
    } finally {
        @unlink($sqlFile);
    }
    if ($rc !== 0) {
        fwrite(STDERR, "QA DB provision failed:\n" . implode("\n", $out) . "\n");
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
    [$rc, $out] = qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, escapeshellarg($qaDb) . ' < ' . escapeshellarg($baseline));
    if ($rc !== 0) {
        $error = "mysql import exited with rc={$rc}: " . implode(' | ', array_slice($out, -5));
        return false;
    }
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

function qaSnapshotDatabase(string $mysqldumpBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, string $snapshotFile): bool
{
    $cmd = qaMysqlBase($mysqldumpBin, $dbHost, $dbPort, $adminUser, $adminPass) . ' --single-transaction --routines --triggers ' . escapeshellarg($qaDb) . ' > ' . escapeshellarg($snapshotFile) . ' 2>&1';
    $rc = 0; $out = [];
    exec($cmd, $out, $rc);
    return $rc === 0;
}

function qaRestoreSnapshot(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb, string $snapshotFile): bool
{
    $cmd = qaMysqlBase($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass) . ' ' . escapeshellarg($qaDb) . ' < ' . escapeshellarg($snapshotFile) . ' 2>&1';
    $rc = 0; $out = [];
    exec($cmd, $out, $rc);
    return $rc === 0;
}

function qaCleanupDatabase(string $mysqlBin, string $dbHost, string $dbPort, string $adminUser, string $adminPass, string $qaDb): void
{
    crmRequireTestDatabaseName($qaDb, 'cleanup');
    qaMysqlRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, '-e ' . escapeshellarg("DROP DATABASE IF EXISTS `{$qaDb}`;"));
}

$tests = [
    'secrets' => ['label' => 'Parola şifreleme ve anahtar sürümleme/rotasyon', 'script' => 'secret_rotation_regression.php'],
    'email' => ['label' => 'E-posta yetki, veri görünürlüğü, CSRF, menü ve İlgili Mailler kartı', 'script' => 'email_security_regression.php'],
    'email_phase3' => ['label' => 'E-posta faz 3 regresyon', 'script' => 'email_phase3_regression.php'],
    'email_scope' => ['label' => 'E-posta arama kapsamı: klasör/tüm posta sonuçları ve AJAX sayfa parametreleri', 'script' => 'email_scope_regression.php'],
    'email_attachment_cleanup' => ['label' => 'E-posta ek temizliği: kalıcı silmede ek dosyaları temizlenir', 'script' => 'email_attachment_cleanup_regression.php'],
    'email_task' => ['label' => 'E-posta görevi oluşturma yetkisi: manage oluşturur, view kart/form görmez ve POST 403', 'script' => 'email_task_permission_regression.php'],
    'email_sync' => ['label' => 'E-posta senkronizasyon regresyon testi (manuel, otomatik, tekrar kayıt, hata UI)', 'script' => 'email_sync_regression.php'],
    'email_sync_save_failure_repeat' => ['label' => 'E-posta senkron kaydetme hatası (tekrar): uid 4 üç denemeden sonra atlanır, imleç onun ötesine ilerler ve sonraki koşu onu yeniden indirmez (fake IMAP sunucusu gerekir)', 'script' => 'email_sync_save_failure_repeat_regression.php'],
    'email_sync_save_failure' => ['label' => 'E-posta senkron kaydetme hatası: kaydedilemeyen mail düşürülmez, imleç geride kalır, sonraki koşuda yeniden indirilir (fake IMAP sunucusu gerekir)', 'script' => 'email_sync_save_failure_regression.php'],
    'email_sync_concurrency' => ['label' => 'E-posta senkron eşzamanlılığı: aynı hesap için ikinci koşu kilitlenir, mail iki kez indirilmez, UID durumu korunur (fake IMAP sunucusu gerekir)', 'script' => 'email_sync_concurrency_regression.php'],
    'email_sync_kill_resume' => ['label' => 'E-posta senkron yarıda kesilme: öldürülen koşudan sonra ikinci koşu yalnızca eksik mailleri içe aktarır, UID durumu korunur (fake IMAP sunucusu gerekir)', 'script' => 'email_sync_kill_resume_regression.php'],
    'email_mime_charset' => ['label' => 'E-posta gövde okuma: eksik/geçersiz charset, UTF-8 ve JSON güvenliği', 'script' => 'email_mime_charset_regression.php'],
    'email_imap_sync_read' => ['label' => 'IMAP senkron: okunmuş mailler ve gövde okuma (sahte IMAP sunucusu)', 'script' => 'email_imap_sync_read_regression.php'],
    'email_page_load_guard' => ['label' => 'E-posta sayfa acilisi guard regresyon testi: SMTP timeout/kilit butcesi', 'script' => 'email_page_load_guard_regression.php'],
    'email_page_load_slow_smtp' => ['label' => 'E-posta yavaş SMTP sayfa açılışı guard: 5 saniyelik bütçe aşılmaz', 'script' => 'email_page_load_slow_smtp_regression.php'],
    'email_outbox' => ['label' => 'E-posta gönderim kuyruğu: iş tanımı, status dosyası, hata kaydı', 'script' => 'email_outbox_regression.php'],
    'email_retry' => ['label' => 'E-posta kuyruk retry / backoff / stuck recovery', 'script' => 'email_retry_regression.php'],
    'email_delete_linked' => ['label' => 'E-posta bağlı maili silme: mail → bağlı kayıda kopyalanır → Çöp kutusuna taşınır', 'script' => 'email_delete_linked_regression.php'],
    'email_imap_folder' => ['label' => 'IMAP klasör senkronu ve bayrak aktarımı: 60li parçacık senkronu ve bayraktransferi', 'script' => 'email_imap_folder_regression.php'],
    'email_phase1' => ['label' => 'E-posta 1. faz regresyon: eklilerin diskte tutulması, kopyala, IMAP bayrak yardımcıları', 'script' => 'email_phase1_regression.php'],
    'email_phase2' => ['label' => 'E-posta 2. faz regresyon: konu grubu, toplu işlem, yıldızlılar, alıcı önerisi, imza, gönderim kuyruğu / geri al, yanıt işaretleri, hesap rozetleri, OAuth alanları', 'script' => 'email_phase2_regression.php'],
    'calls' => ['label' => 'Çağrı modülü: yetki, CSRF, sahiplik, arama/not/kapanış, kontroller, aktarma, ITSM bağlama', 'script' => 'calls_regression.php'],
    'calls_reference_time' => ['label' => 'Çağrı referans zamanı ve answered_at SQL bağlama regresyon testi', 'script' => 'calls_reference_time_regression.php'],
    'softphone_smoke' => ['label' => 'WebRTC softphone duman testi: sayfa/varlık, SIP config parolası, CSRF, çağrı yaşam döngüsü', 'script' => 'softphone_smoke_regression.php'],
    'soft_delete_permission' => ['label' => 'Soft-delete işleyicileri: yetki, CSRF ve geçerli başarı (calls, customers, quotes, orders, tickets)', 'script' => 'soft_delete_permission_http_regression.php'],
    'save_permission' => ['label' => 'Save isleyicileri: yetki, CSRF ve gecerli basari', 'script' => 'save_permission_http_regression.php'],
    'calls_widget_js' => ['label' => 'Çağrı penceresi JS: çağrı CSRF jetonu, uzaktan kapanan çağrıda not kaybını önleme', 'script' => 'calls_widget_js_regression.php'],
    'telephony' => ['label' => 'Santral adapter katmanı: mock sağlayıcı, şifreli ayarlar, gelen arama olayı işleme', 'script' => 'telephony_adapter_regression.php'],
    'telephony_worker_lock' => ['label' => 'Santral işçisi tek örnek kilidi: kilit doluysa süreç iş yapmadan çıkar', 'script' => 'telephony_worker_lock_regression.php'],
    'telephony_worker_connection_log' => ['label' => 'Santral işçisi bağlantı hatası logu: hata bir kez yazılır, tekrar basılmaz', 'script' => 'telephony_worker_connection_log_regression.php'],
    'telephony_worker_db_reconnect' => ['label' => 'Santral işçisi veritabanı kopma/yeniden bağlanma: tek log, tekrar yok, çalışmaya devam', 'script' => 'telephony_worker_db_reconnect_regression.php'],
    'telephony_worker_health_check' => ['label' => 'Santral işçisi --health-check: kilit yok, bayat/ileri tarihli kayıt, veritabanı yok ve sağlıklı durum (salt okunur QA)', 'script' => 'telephony_worker_health_check_regression.php'],
    'telephony_worker_stale_closes' => ['label' => 'Santral işçisi eski mock çağrı kurtarma: yalnız eski ringing mock çağrı kapatılır', 'script' => 'telephony_worker_stale_closes_regression.php'],
    'runner_baseline_failure' => ['label' => 'Regresyon koşucusu baseline içe aktarma hatası: hemen sıfır dışı çıkış, sıfır hata raporu yok', 'script' => 'runner_baseline_failure_regression.php'],
    'runner_sharding' => ['label' => 'Regresyon koşucusu eski shard ortamını yok sayar: tam liste tek kez döner', 'script' => 'runner_sharding_regression.php'],
    'migration_rollback_exclusion' => ['label' => 'Migration koşucusu: rollback dosyaları durum ve --all listesinden hariç', 'script' => 'migration_rollback_exclusion_regression.php'],
    'run_migration_ledger' => ['label' => 'Migration koşucusu kayıt defteri: dosya adı ve checksum doğru saklanır', 'script' => 'run_migration_ledger_regression.php'],
    'ci_shard_check' => ['label' => 'CI shard kapsam kontrolü: eksik, tekrar eden ve boş shard reddedilir', 'script' => 'ci_shard_check_regression.php'],
    'qa_database_guard' => ['label' => 'QA veritabanı koruması: non-QA engelleme, QA erişimi ve e2e_seed.php', 'script' => 'qa_database_guard_regression.php'],
    'telephony_connection_watch' => ['label' => 'Santral bağlantı hatası izleyici: eşik, tekrar azaltma, toparlanma ve yapılandırılmış hata imzası', 'script' => 'telephony_connection_watch_regression.php'],
    'telephony_health_single_instance' => ['label' => 'Santral sağlık/bağlantı izleme tek örnek kilidi ve atomik durum/uyarı yazımı', 'script' => 'telephony_health_single_instance_regression.php'],
    'telephony_health_contract' => ['label' => 'Santral sağlık kontrolü çıktı sözleşmesi ve uyarı kanalı: ayrı uyarılar, tekrar azaltma, toparlanma', 'script' => 'telephony_health_contract_regression.php'],
    'telephony_health_admin' => ['label' => 'Admin santral sağlık yardımcıları: worker kalp atışı ve zamanlanmış görev durumları', 'script' => 'telephony_health_admin_regression.php'],
    'telephony_preflight' => ['label' => 'Santral salt okunur ön kontrol: DNS, TCP, AMI, ARI ve WebSocket erişimi', 'script' => 'telephony_preflight_regression.php'],
    'asterisk_ami_variables' => ['label' => 'Asterisk AMI Originate çoklu kanal değişkeni gönderimi', 'script' => 'asterisk_ami_variables_regression.php'],
    'telephony_trunk' => ['label' => 'SIP Trunk originate: trunk kanalı, dış hat öneki ve dahili modu uyumluluğu', 'script' => 'telephony_trunk_regression.php'],
    'telephony_trunk_http' => ['label' => 'SIP Trunk HTTP: trunk ayarları ve trunk modunda arama başlatma', 'script' => 'telephony_trunk_http_regression.php'],
    'telephony_trunk_check' => ['label' => 'Trunk kontrol betiği: sahte AMI/ARI ile JSON ve metin raporu, şifre maskeleme', 'script' => 'telephony_trunk_check_regression.php'],
    'telephony_trunk_check_failure' => ['label' => 'Trunk kontrolü kısmi/yavaş hata senaryoları: kimlik, zaman aşımı, bozuk JSON, gizli bilgi maskesi', 'script' => 'telephony_trunk_check_failure_regression.php'],
    'supplier_invoice_null_handling' => ['label' => 'Tedarikçi faturası null değer işleme regresyon testi', 'script' => 'supplier_invoice_null_handling_regression.php'],
    'calendar_delete' => ['label' => 'Takvimden aktivite silme: manage/view yetkisi, CSRF ve takvimden kalkma', 'script' => 'calendar_activity_delete_regression.php'],
    'activities_bulk_cancel' => ['label' => 'Aktivite toplu iptal: etkilenen kayıtlar için audit_log satırları', 'script' => 'activities_bulk_cancel_regression.php'],
    'activities_bulk_ui' => ['label' => 'Aktivite toplu işlem arayüzü: manage için form, tümünü seç ve satır seçim kutuları; view kullanıcı bunları görmez', 'script' => 'activities_bulk_ui_regression.php'],
    'audit_cli_user_agent' => ['label' => 'CLI/Sistem auditLog kaydı user_agent işaretleyicileri', 'script' => 'audit_cli_user_agent_regression.php'],
    'activities_bulk_ids' => ['label' => 'Aktivite toplu işlem kimlikleri: geçerli, tekrar, boş ve geçersiz değerler', 'script' => 'activities_bulk_ids_regression.php'],
    'activities_bulk_post' => ['label' => 'Aktivite toplu POST doğrulama: view 403, eksik/geçersiz CSRF, geçersiz durum ve 405', 'script' => 'activities_bulk_post_regression.php'],
    'calendar_permission' => ['label' => 'Takvim ve aktivite none/view/manage HTTP yetki: buton görünürlüğü, 403/405, CSRF', 'script' => 'calendar_activity_permission_http_regression.php'],
    'calendar_token_page' => ['label' => 'Takvim token sayfası: yalnız token sahibinin aktiviteleri, geçersiz token oturuma düşmez', 'script' => 'calendar_token_page_regression.php'],
    'calendar_token' => ['label' => 'Takvim abonelik tokenları: hash saklama, eski kayıt dönüşümü ve aktif bağlantılar', 'script' => 'calendar_token_regression.php'],
    'customer_360_timeline' => ['label' => 'Müşteri 360 zaman çizelgesi - tüm entity tipleri', 'script' => 'customer_360_timeline_regression.php'],
    'global_search_entity' => ['label' => 'Global arama - calls, emails, orders entity sonuçları', 'script' => 'global_search_entity_regression.php'],
    'sla_breach_email' => ['label' => 'SLA ihlal e-posta bildirimleri - assignee ve yönetici', 'script' => 'sla_breach_email_regression.php'],
    'sla_escalation_inapp' => ['label' => 'SLA eskalasyon in-app: ihlal edilen cagri icin aliciya uygulama ici bildirim olusur', 'script' => 'sla_escalation_inapp_regression.php'],
    'dead_letter_cron_inapp' => ['label' => 'Dead-letter cron in-app: yeterli dead satir varsa yoneticilere uygulama ici bildirim olusur', 'script' => 'dead_letter_cron_inapp_regression.php'],
    'itsm_sla' => ['label' => 'ITSM SLA motoru: süre hesabı ve ihlal kontrolleri', 'script' => 'itsm_sla_regression.php'],
    'notification_deep_links' => ['label' => 'Bildirim derin baglantilari: ticket, invoice, order, customer, contract', 'script' => 'notification_deep_links_regression.php'],
    'notification_preferences' => ['label' => 'Bildirim tercihleri sayfasi: toggle ve sessiz saatler', 'script' => 'notification_preferences_regression.php'],
    'notification_admin_preferences' => ['label' => 'Admin bildirim tercihleri sayfasi: rol korumasi, kullanici listesi ve kaydetme', 'script' => 'notification_admin_preferences_regression.php'],
    'notification_channel_toggle' => ['label' => 'Kanal toggle: setUserChannelEnabled / isUserChannelEnabled', 'script' => 'notification_channel_toggle_regression.php'],
    'notification_my_page' => ['label' => 'My notifications sayfasi redirect ve yukleme', 'script' => 'notification_my_page_regression.php'],
    'notification_recipient_routing' => ['label' => 'Bildirim alıcı yönlendirme: ticket assignee ve in-app satırlar', 'script' => 'notification_recipient_routing_regression.php'],
    'notification_customer_order_invoice' => ['label' => 'Müşteri/Sipariş/Fatura bildirimleri: alıcı yönlendirme ve dedup', 'script' => 'notification_customer_order_invoice_regression.php'],
    'notification_resolve' => ['label' => 'Bildirim çözme: ticket kapanınca ilgili bildirimler is_read=1 ve resolved_at set edilir', 'script' => 'notification_resolve_regression.php'],
    'notification_resolve_e2e_http' => ['label' => 'Bildirim cozme HTTP e2e: ticket durumu kapatilinca ilgili bildirimler cozulur', 'script' => 'notification_resolve_e2e_http_regression.php'],
    'notification_escalation' => ['label' => 'Bildirim escalasyon: test resolves notifications and checks resolved_at column', 'script' => 'notification_escalation_regression.php'],
    'notification_unresolve' => ['label' => 'Bildirim geri alma: kapatilan bildirimler tekrar okunmadi durumuna doner', 'script' => 'notification_unresolve_regression.php'],
    'notification_acknowledge' => ['label' => 'Bildirim onaylama: acknowledged_at set edilir ve tekrarli cagri degistirmez', 'script' => 'notification_acknowledge_regression.php'],
    'notification_queue_health' => ['label' => 'Bildirim kuyruğu sağlık kontrolü: sıkışmış kuyruk yöneticilere bildirilir', 'script' => 'notification_queue_health_regression.php'],
    'notification_queue_process' => ['label' => 'Bildirim kuyruğu işleme: kuyruktaki satırları işler, processed/sent/failed sayılarını döndürür', 'script' => 'notification_queue_process_regression.php'],
    'notification_idempotency' => ['label' => 'Bildirim dedup: aynı event+related_id ikinci çağrıda dedup edilir', 'script' => 'notification_idempotency_regression.php'],
    'notification_record_grouping' => ['label' => 'Bildirim kayıt düzeyinde gruplama: aynı kayıt için farklı olaylar tek bildirimde birleşir', 'script' => 'notification_record_grouping_regression.php'],
    'notification_email_grouping' => ['label' => 'Bildirim e-posta gruplama: aynı kayıt için tek mail_outbox satırı', 'script' => 'notification_email_grouping_regression.php'],
    'notification_inapp_grouping' => ['label' => 'Bildirim in-app gruplama: aynı kayıt için birden fazla uyarı tek okunmamış bildirime çöker', 'script' => 'notification_inapp_grouping_regression.php'],
    'notification_quiet_hours' => ['label' => 'Kullanıcı sessiz saatleri: okunma/yazma aralığı kaydedilir', 'script' => 'notification_quiet_hours_regression.php'],
    'notification_quiet_deferred' => ['label' => 'Sessiz saatte gecikmeli bildirim: kuyruga yazılır', 'script' => 'notification_quiet_deferred_regression.php'],
    'notification_dead_letter_retry' => ['label' => 'Dead-letter yeniden deneme: geçici hata yeniden denenir, kalıcı hata reddedilir', 'script' => 'notification_dead_letter_retry_regression.php'],
    'notification_rate_limit' => ['label' => 'Bildirim rate limit: 30/saat aşımı ertelenir, altıda gönderilir', 'script' => 'notification_rate_limit_regression.php'],
    'notification_attachment_restore' => ['label' => 'Bildirim ek geri yükleme: veri ve yol ekleri kuyruktan işlenir ve temp dosyalar temizlenir', 'script' => 'notification_attachment_restore_regression.php'],
    'notification_attachment_restore' => ['label' => 'Bildirim ek geri yükleme: veri ve yol ekleri kuyruktan doğru şekilde geri yüklenir', 'script' => 'notification_attachment_restore_regression.php'],
    'notification_cleanup' => ['label' => 'Bildirim temizliği: dedup, sessiz saat erteleme, kuyruk işleme', 'script' => 'notification_cleanup_regression.php'],
    'notification_business_events' => ['label' => 'İş olayı bildirimleri: sözleşme, fatura ve SLA olayları doğru olay anahtarıyla gider', 'script' => 'notification_business_events_regression.php'],
    'notification_unsubscribe' => ['label' => 'Bildirim aboneliği iptali: geçerli imzalı token kabul edilir, geçersiz token reddedilir', 'script' => 'notification_unsubscribe_regression.php'],
    'customer_360' => ['label' => 'Müşteri 360 görünüm sayfası yükleme ve deep link çözümlenmesi', 'script' => 'customer_360_regression.php'],
    'global_search' => ['label' => 'Global arama sayfası yükleme ve deep link çözümlenmesi', 'script' => 'global_search_regression.php'],
    'dashboard' => ['label' => 'Dashboard HTTP ve PHP hata kontrolü', 'script' => 'dashboard_regression.php'],
    'permission_matrix_rollback' => ['label' => 'İzin matrisi geçmiş kaydı başarısız olunca geri alma', 'script' => 'portal_permission_matrix_rollback_regression.php'],
    'jobs' => ['label' => 'Zamanlanmış iş sağlığı ve yönetici uyarısı', 'script' => 'job_health_regression.php'],
    'live_cron_health' => ['label' => 'Canlı cron ve yedek dosyası hata/gecikme uyarıları', 'script' => 'live_cron_health_regression.php'],
    'restore_drill' => ['label' => 'Şifreli off-PC yedekten otomatik geri yükleme tatbikatı ve hata uyarısı', 'script' => 'restore_drill_regression.php'],
    'portal' => ['label' => 'Müşteri portalı RBAC: admin/editor/viewer GET ve CSRF jetonlu POST/PUT/DELETE erişimleri', 'script' => 'portal_rbac_http_regression.php'],
    'portal_roles' => ['label' => 'Müşteri portalı rol seçimi, user_role geçmişi ve geri alma', 'script' => 'portal_role_history_regression.php'],
    'portal_rbac_audit_trail' => ['label' => 'Portal rol/yetki denetim izi: kim, eski/yeni değer, zaman, IP ve yönetici görünümü', 'script' => 'portal_rbac_audit_trail_http_regression.php'],
    'portal_rbac_revert' => ['label' => 'Portal RBAC geçmiş geri alma: yetki matrisi, kullanıcı rolü ve geçersiz kayıtlar', 'script' => 'portal_rbac_history_revert_regression.php'],
    'portal_seed_defaults' => ['label' => 'Portal tohum varsayılanları: PHP ile migrate_116 karşılaştırması', 'script' => 'portal_seed_defaults_regression.php'],
    'portal_manage_capability' => ['label' => 'Portal manage yetkisi kapsamı: ticket yetkileri açılır, diğer modüller kapalı kalır', 'script' => 'portal_manage_capability_regression.php'],
    'portal_viewer_ticket_object_access_http' => ['label' => 'Portal viewer ticket nesne erişimi HTTP: başka ticket açma ve not ekleme engellenir', 'script' => 'portal_viewer_ticket_object_access_http_regression.php'],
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
    'definer_regex' => ['label' => 'Definer regex testi: trigger ve routine DEFINER yorumlari kaldirilir', 'script' => 'definer_regex_regression.php'],
    'restore_drill_weekly' => ['label' => 'Haftalik geri yukleme tatbikati: yedek/tablo varlik kontrolleri ve tablo eksik mesaji', 'script' => 'restore_drill_weekly_regression.php'],
];
$projectRoot = dirname(__DIR__, 2);
$args = array_slice($argv, 1);
$listOnly = false;
$changedOnly = false;
$testTimeout = 120;
$positional = [];
foreach ($args as $a) {
    if ($a === '--list' || $a === '-h') {
        $listOnly = true;
    } elseif ($a === '--changed') {
        $changedOnly = true;
    } elseif (preg_match('/^--timeout=(\d+)$/', $a, $m)) {
        $testTimeout = (int)$m[1] > 0 ? (int)$m[1] : 120;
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

    if (empty($changedTests)) {
        echo "Degisen test betigi bulunamadi.\n";
        exit(0);
    }

    $selected = array_intersect_key($selected, $changedTests);
    if (empty($selected)) {
        echo "Degisen test betigi bulunamadi.\n";
        exit(0);
    }
}

// Verify every registered test script exists before listing or running tests.
$missingScripts = [];
foreach ($tests as $name => $test) {
    $scriptRel = 'crm/tests/' . $test['script'];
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
// Use a dedicated per-run QA database so parallel runs cannot reset each other.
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
$mysqldumpBin = getenv('CRM_MYSQLDUMP_BIN') ?: str_replace('mysql', 'mysqldump', $mysqlBin);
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

// Each run gets a private temp folder for logs and the MySQL option file.
$qaRunTmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'proars_regression_' . getmypid() . '_' . bin2hex(random_bytes(4));
if (!is_dir($qaRunTmpDir) && !mkdir($qaRunTmpDir, 0700, true) && !is_dir($qaRunTmpDir)) {
    fwrite(STDERR, "QA run temp folder could not be created: {$qaRunTmpDir}\n");
    exit(1);
}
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

// Register cleanup + history persistence on shutdown so they survive early exits.
register_shutdown_function(static function () use ($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $dbUser, $dbPass, $qaDb, $runStartedAt, $qaRunTmpDir, &$fakeImapProc, &$serverProc): void {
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

    // Append this run to qa_test_history.json for analyze_test_history.php.
    if ($testsRan) {
        $historyFile = getenv('CRM_TEST_HISTORY_FILE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_test_history.json');
        $history = [];
        if (is_file($historyFile)) {
            $decoded = json_decode((string)@file_get_contents($historyFile), true);
            if (is_array($decoded)) { $history = $decoded; }
        }
        $history[] = [
            'failed_tests' => array_values((array)$GLOBALS['runRegressionFailedNames']),
            'skipped_tests' => array_values((array)($GLOBALS['runRegressionSkippedNames'] ?? [])),
            'retried_tests' => array_values((array)($GLOBALS['runRegressionRetried'] ?? [])),
            'duration_ms' => (int)round((microtime(true) - $runStartedAt) * 1000),
            'passed' => (int)$GLOBALS['runRegressionPassed'],
            'failed' => (int)$GLOBALS['runRegressionFailed'],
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
echo "QA DB ready.\n\n";

// Take a snapshot of the clean baseline for fast restore between tests.
$qaSnapshotFile = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'first_snapshot.sql';
qaSnapshotDatabase($mysqldumpBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $qaSnapshotFile);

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
// Ensure the built-in server always uses the QA database, regardless of
// whether the parent environment propagated these values.
$serverEnv['CRM_DB_NAME'] = $qaDb;
$serverEnv['CRM_DB_HOST'] = getenv('CRM_DB_HOST') ?: '127.0.0.1';
$serverEnv['CRM_DB_PORT'] = getenv('CRM_DB_PORT') ?: '3307';
$serverEnv['CRM_DB_USER'] = getenv('CRM_DB_USER') ?: 'proars_app';
$serverEnv['CRM_DB_PASS'] = getenv('CRM_DB_PASS') ?: 'proars_app';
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
$fakeImapTests = ['email_sync_save_failure', 'email_sync_save_failure_repeat', 'email_imap_folder'];
$fakeImapPort = (int)(getenv('CRM_FAKE_IMAP_PORT') ?: qaFreeTcpPort());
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
    $result = qaStartFakeImapServer($fakeImapPort);
    if ($result === null) {
        return false;
    }
    $fakeImapProc = $result[0];
    $fakeImapReady = true;
    return true;
};
if (array_intersect($fakeImapTests, array_keys($selected))) {
    $ensureFakeImap();
}

$passed = 0;
$failed = 0;
$skipped = 0;
$failedNames = [];
$skippedNames = [];
$junitResults = [];
$GLOBALS["runRegressionJunitResults"] = &$junitResults;
$retryNeeded = false;
$retriedTests = [];
// Expose to shutdown function for history persistence across early exits.
$GLOBALS['runRegressionPassed'] = &$passed;
$GLOBALS['runRegressionRetried'] = &$retriedTests;
$GLOBALS['runRegressionFailed'] = &$failed;
$GLOBALS['runRegressionFailedNames'] = &$failedNames;
$GLOBALS['runRegressionSkippedNames'] = &$skippedNames;

$recordFailure = static function (string $name, string $message, float $duration = 0.0, bool $timeout = false) use (&$failed, &$failedNames, &$junitResults, $testTimeout): void {
    if ($timeout) {
        $message = "{$name} testi zaman asimina ugradi (timeout: {$testTimeout}s)";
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

$firstTest = true;
foreach (array_keys($selected) as $name) {
    $test = $tests[$name];
    $script = $projectRoot . '/crm/tests/' . $test['script'];
    // The startup build is already clean; rebuild before later tests so rows cannot leak forward.
    if ($firstTest) {
        $firstTest = false;
    } else {
        // Restore from snapshot instead of re-importing SQL for speed and reliability.
        $snapshotFile = $qaSnapshotFile;
        $restoreError = null;
        if (!qaRestoreSnapshot($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb, $snapshotFile)) {
            qaBaselineFailure("restore before {$name}", 'snapshot restore failed');
        }
    }
    // Clear login attempts so the IP/username throttle does not carry over between tests.
    qaClearLoginAttempts($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    echo "--- [{$name}] {$test['label']} ---\n";
    if (in_array($name, $fakeImapTests, true) && !$ensureFakeImap()) {
        echo "[SKIP] Sahte IMAP sunucusu 127.0.0.1:{$fakeImapPort} başlatılamadı; test atlandı.\n\n";
        $skipped++;
        $skippedNames[] = $name;
        continue;
    }

    $command = array_merge($php, [$script]);
    if (in_array($name, $fakeImapTests, true)) {
        $command[] = (string)$fakeImapPort;
    }

    $testStart = microtime(true);
    $outLog = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'test_' . $name . '.log';
    $testEnv = getenv() ?: [];
    $testEnv['CRM_DB_NAME'] = $qaDb;
    $testEnv['CRM_TEST_BASE_URL'] = $baseUrl;
    $testEnv['CRM_TEST_TMP_DIR'] = $qaRunTmpDir;
    [$exitCode, $childOut, $timedOut] = $runTestProcess($command, $testEnv, $outLog, $testTimeout);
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
        echo "[SKIP] {$name} testi atlandi.\n\n";
        $skipped++;
        $skippedNames[] = $name;
        continue;
    }

    // Force cleanup of any qa_admin rows left by the child process (defensive).
    qaMysqlDatabaseRun($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb,
        "SET FOREIGN_KEY_CHECKS=0; DELETE FROM users WHERE username = 'qa_admin' OR email = 'qa_admin@example.invalid'; SET FOREIGN_KEY_CHECKS=1;");
    $leaks = qaFindLeftoverQaRows($mysqlBin, $dbHost, $dbPort, $adminUser, $adminPass, $qaDb);
    if ($leaks['error'] !== '' || $leaks['total'] > 0) {
        $leakMsg = $leaks['error'] !== ''
            ? "{$name}: QA leak check failed: {$leaks['error']}"
            : "{$name}: {$leaks['total']} leftover QA row(s): {$leaks['detail']}";
        if ($exitCode !== 0) {
            $leakMsg .= $timedOut
                ? " (test timeout: {$testTimeout}s)"
                : " (test exit code: {$exitCode})";
        }
        $recordFailure($name, $leakMsg, microtime(true) - $testStart);
        continue;
    }

    if ($exitCode === 0) {
        echo "[OK] {$name} testi gecti.\n\n";
        $passed++;
        $junitResults[] = ['name' => $name, 'passed' => true, 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
    } elseif (in_array($name, $flakyTests, true)) {
        echo "[RETRY] {$name} testi ilk calisma basarisiz, bir kez deneme yapiliyor...\n\n";
        $retryOutLog = $qaRunTmpDir . DIRECTORY_SEPARATOR . 'retry_' . $name . '.log';
        [$retryExitCode, $retryOut, $retryTimedOut] = $runTestProcess($command, $testEnv, $retryOutLog, $testTimeout);
        $retryExitCode ??= 1;
        if (trim($retryOut) !== '') { echo $retryOut; }
        if ($retryExitCode === 0) {
            echo "[WARN] {$name} testi denemede gecti ama flakili gosterilmek icin build durduruluyor.\n\n";
            $retryNeeded = true;
            $retriedTests[] = $name;
            $junitResults[] = ['name' => $name, 'passed' => false, 'warning' => 'passed on retry', 'duration' => round((microtime(true) - $testStart) * 1000, 1)];
        } else {
            $retryMsg = $retryTimedOut
                ? "{$name} testi denemede zaman asimina ugradi (timeout: {$testTimeout}s)"
                : "{$name} testi deneme sonunda basarisiz (cikis kodu: {$retryExitCode})";
            $recordFailure($name, $retryMsg, microtime(true) - $testStart, $retryTimedOut);
        }
    } else {
        $failMsg = $timedOut
            ? "{$name} testi zaman asimina ugradi (timeout: {$testTimeout}s)"
            : "{$name} testi basarisiz (cikis kodu: {$exitCode})";
        $recordFailure($name, $failMsg, microtime(true) - $testStart, $timedOut);
    }
}

// JUnit XML is written by the shutdown function (see below) so it is
// always emitted even on early exit or failure.

echo "=== ÖZET ===\n";
echo "Geçen test dosyası: {$passed}
";
echo "Başarısız test dosyası: {$failed}
";
echo "Atlanan test dosyası: {$skipped}
";
if ($failedNames) { echo "Başarısız: " . implode(", ", $failedNames) . "
"; }
if ($skippedNames) { echo "Atlanan: " . implode(", ", $skippedNames) . "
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
    if ($skipped > 0) {
        echo "Atlanan test var: {$skipped}
";
        exit(1);
    }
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
