<?php
/**
 * Proars CRM · IT SM — deploy sonrası doğrulama
 *
 * Kullanım (PHP 8.2 CLI):
 *   php deploy/postdeploy.php --root="C:/path/public_html" --url="https://crm.example.com" \
 *       --db-host=127.0.0.1 --db-port=3306 --db-name=proars_crm --db-user=... --db-pass=...
 *
 * Çıkış kodu: 0 = tüm kontroller geçti, 1 = en az bir kontrol başarısız.
 */

require_once __DIR__ . '/_lib.php';

$opts = getopt('', ['root:', 'url:', 'db-host::', 'db-port::', 'db-name::', 'db-user::', 'db-pass::']);
$root   = rtrim(str_replace('\\', '/', $opts['root'] ?? getcwd()), '/');
$url    = rtrim((string)($opts['url'] ?? ''), '/');
$dbHost = (string)($opts['db-host'] ?? '127.0.0.1');
$dbPort = (int)($opts['db-port'] ?? 3306);
$dbName = (string)($opts['db-name'] ?? 'proars_crm');
$dbUser = (string)($opts['db-user'] ?? 'root');
$dbPass = (string)($opts['db-pass'] ?? '');

// --- 1) Ortam -------------------------------------------------------------
check('PHP >= 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION);

foreach (['pdo_mysql', 'mbstring', 'json', 'curl', 'gd'] as $ext) {
    check("extension: $ext", extension_loaded($ext), extension_loaded($ext) ? 'yüklü' : 'EKSİK');
}
foreach (['imap', 'zip', 'intl'] as $ext) {
    extension_loaded($ext)
        ? check("opsiyonel extension: $ext", true, 'yüklü')
        : warn("opsiyonel extension: $ext", 'yok (gerekiyorsa kurun)');
}

// display_errors web SAPI üzerinden ölçülür; CLI ini'si sunucuyu temsil etmez.
check('error_log tanımlı', (string)ini_get('error_log') !== '', (string)ini_get('error_log'));

// --- 2) Dosya düzeni / yazma izinleri ------------------------------------
foreach (['crm/config/local.php', 'crm/config/app.php', 'crm/vendor/autoload.php', 'itsm/index.php', 'portal/quote.php'] as $rel) {
    check("dosya: $rel", is_file($root . '/' . $rel));
}
check('.htaccess sertleştirme', is_file($root . '/.htaccess'), 'docroot kökünde .htaccess');

foreach (['crm/storage', 'crm/uploads', 'crm/logs'] as $rel) {
    $path = $root . '/' . $rel;
    $ok = is_dir($path) && is_writable($path);
    check("yazılabilir: $rel", $ok, is_dir($path) ? ($ok ? 'writable' : 'WRITABLE DEĞİL') : 'dizin yok');
}
check('yedek dizini docroot dışında', !is_readable($root . '/crm/storage/backups'), 'üretimde yedekler kopyalanmamalı');

// --- 3) Veritabanı --------------------------------------------------------
$pdo = null;
try {
    $pdo = new PDO("mysql:host=$dbHost;port=$dbPort;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    check('DB bağlantısı', true, "$dbHost:$dbPort/$dbName");
} catch (Throwable $e) {
    check('DB bağlantısı', false, $e->getMessage());
}

if ($pdo !== null) {
    $tables = (int)$pdo->query(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"'
    )->fetchColumn();
    check('şema tablo sayısı >= 60', $tables >= 60, $tables . ' tablo');

    foreach (['quotes', 'quote_items', 'customers', 'users', 'tickets', 'audit_log'] as $table) {
        $found = (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table))->fetchColumn();
        check("tablo: $table", $found);
    }

    check('quotes.second_currency kolonu', (bool)$pdo->query("SHOW COLUMNS FROM quotes LIKE 'second_currency'")->fetch());

    $dual = (int)$pdo->query('SELECT COUNT(*) FROM quotes WHERE second_currency IS NOT NULL AND exchange_rate > 0')->fetchColumn();
    check('çift dövizli teklif var', $dual > 0, $dual . ' kayıt');

    // grand_total_second ≈ grand_total × exchange_rate (kuruş toleransı)
    $inconsistent = 0;
    $rows = $pdo->query(
        'SELECT grand_total, exchange_rate, grand_total_second FROM quotes
         WHERE second_currency IS NOT NULL AND exchange_rate > 0 AND grand_total_second IS NOT NULL'
    );
    foreach ($rows as $row) {
        $expected = round((float)$row['grand_total'] * (float)$row['exchange_rate'], 2);
        if (abs($expected - (float)$row['grand_total_second']) > 0.02) {
            $inconsistent++;
        }
    }
    check('çift döviz tutar tutarlılığı', $inconsistent === 0, $inconsistent . ' tutarsız satır');

    $badSource = (int)$pdo->query("SELECT COUNT(*) FROM quotes WHERE rate_source NOT IN ('manual','tcmb')")->fetchColumn();
    check('rate_source allowlist', $badSource === 0, $badSource . ' geçersiz kaynak');
}

// --- 4) HTTP yüzeyi -------------------------------------------------------
if ($url !== '') {
    // display_errors: geçici probe ile web SAPI'nin gerçek değeri ölçülür
    $probe = $root . '/_pd_probe.php';
    $written = @file_put_contents(
        $probe,
        '<?php echo "de=", ini_get("display_errors") === "" ? "off" : ini_get("display_errors");'
    ) !== false;
    if ($written) {
        [$code, $body] = http_get($url . '/_pd_probe.php');
        @unlink($probe);
        check('display_errors kapalı (web)', $code === 200 && str_contains($body, 'de=off'), 'HTTP ' . $code . ' ' . trim($body));
    } else {
        check('display_errors kapalı (web)', false, 'probe dosyası yazılamadı');
    }

    [$code, $body] = http_get($url . '/crm/');
    check('GET /crm/ 200 + giriş formu', $code === 200 && str_contains($body, 'loginForm'), 'HTTP ' . $code);

    [$code] = http_get($url . '/crm/dashboard.php');
    check('oturumsuz /crm/dashboard.php yönlendirir', in_array($code, [301, 302], true), 'HTTP ' . $code);

    [$code] = http_get($url . '/itsm/');
    check('GET /itsm/ yönlendirir', in_array($code, [301, 302], true), 'HTTP ' . $code);

    [$code, $body] = http_get($url . '/crm/assets/css/style.css');
    check('statik varlık (CSS)', $code === 200 && $body !== '', 'HTTP ' . $code);

    [$code] = http_get($url . '/crm/vendor/composer/installed.json');
    check('vendor/composer/installed.json kapalı', in_array($code, [403, 404], true), 'HTTP ' . $code);

    // PHP olarak çalışır (200) ve kaynak sızdırmaz
    [$code, $body] = http_get($url . '/crm/config/local.php');
    check('config/local.php kaynak sızdırmıyor', $code === 200 && !str_contains($body, 'DB_PASS'), 'HTTP ' . $code);
}

report();
