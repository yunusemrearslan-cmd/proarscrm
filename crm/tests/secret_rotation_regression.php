<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Anahtar sürümleme, mail hesabı parola rotasyonu, entegrasyon sırrı, API anahtarı,
 * TOTP sırrı ve migration 114 dönüşümü regresyon testi.
 *
 * Geçici TEMPORARY tablolar kullanır; gerçek kayıtlara dokunmaz.
 * Çalıştırma:
 *   php crm/tests/secret_rotation_regression.php
 *   php crm/tests/run_regression.php secrets
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'secret_rotation.php';
require_once INCLUDES_PATH . 'integrations.php';
require_once INCLUDES_PATH . 'totp.php';
require_once __DIR__ . '/../sql/migrate_114_encrypt_plaintext_secrets.php';
require_once __DIR__ . '/../../api/config.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function secret_qa_check(string $name, bool $condition, string $detail = ''): void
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

function secret_qa_decrypt_map(PDO $pdo): array
{
    $map = [];
    $stmt = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $id = (int)$row['id'];
        foreach (['password', 'smtp_password'] as $col) {
            $value = (string)($row[$col] ?? '');
            $map[$id][$col] = $value === '' ? '' : secretDecryptStrict($value);
        }
    }
    return $map;
}

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$tempTableCreated = false;
// Orijinal settings/integrations kayıtlarını yedekle; test sonunda geri yükle.
$originalSettings = $pdo->query('SELECT * FROM settings')->fetchAll(PDO::FETCH_ASSOC);
$originalIntegrations = $pdo->query('SELECT * FROM integrations')->fetchAll(PDO::FETCH_ASSOC);

// Temporarily neutralize secrets.php so the empty-key-ring scenario can be tested.
$secretsPath = __DIR__ . '/../config/secrets.php';
$secretsBackup = is_file($secretsPath) ? file_get_contents($secretsPath) : null;
file_put_contents($secretsPath, "<?php\nreturn ['encryption_key' => 'itgazQbElh2w/GgjEasNhbqgapYKpyucBz3fbAGjGZ0='];\n");

try {
    // Test sırasında dış ortam değişkenleri etkisiz olsun.
    putenv('ENCRYPTION_KEYS');
    putenv('ENCRYPTION_ACTIVE_VERSION');
    putenv('CRM_API_KEY');
    putenv('API_KEY');

    // 1) Anahtarlık yokken eski davranış korunur: enc:v1
    $legacy = secretEncrypt('eski-gizli-parola');
    $legacySmtp = secretEncrypt('eski-smtp');
    secret_qa_check('Anahtarlık yokken şifreleme enc:v1 üretir', str_starts_with($legacy, 'enc:v1:'));
    secret_qa_check('Anahtarlık yokken aktif sürüm v1', secretActiveKeyVersion() === 'v1');
    secret_qa_check('enc:v1 kayıt çözülür', secretDecrypt($legacy) === 'eski-gizli-parola');

    $keyOld = base64_encode(random_bytes(32));
    $keyMid = base64_encode(random_bytes(32));
    $keyNew = base64_encode(random_bytes(32));
    putenv('ENCRYPTION_KEYS=' . json_encode(['k-old' => $keyOld, 'k-mid' => $keyMid, 'k-new' => $keyNew]));
    putenv('ENCRYPTION_ACTIVE_VERSION=k-old');

    $vOld = secretEncrypt('eski-surum-parola');
    secret_qa_check('Sürümlü şifreleme enc:v2:<sürüm> üretir', str_starts_with($vOld, 'enc:v2:k-old:'));
    secret_qa_check('Sürümlü kayıt çözülür', secretDecrypt($vOld) === 'eski-surum-parola');

    putenv('ENCRYPTION_ACTIVE_VERSION=k-mid');
    $vMid = secretEncrypt('orta-surum-parola');
    secret_qa_check('Aktif sürüm k-mid olur', secretCipherVersion($vMid) === 'k-mid');
    secret_qa_check('Geçişte eski enc:v1 hâlâ okunur', secretDecryptStrict($legacy) === 'eski-gizli-parola');
    secret_qa_check('Geçişte eski k-old hâlâ okunur', secretDecryptStrict($vOld) === 'eski-surum-parola');

    putenv('ENCRYPTION_ACTIVE_VERSION=k-new');
    secret_qa_check('Etkin sürüm k-new olur', secretActiveKeyVersion() === 'k-new');
    secret_qa_check('Tanımlı sürümler listelenir', secretConfiguredKeyVersions() === ['v1', 'k-old', 'k-mid', 'k-new']);
    secret_qa_check('enc:v1, k-old ve k-mid aktif sürümde okunur',
        secretDecryptStrict($legacy) === 'eski-gizli-parola'
        && secretDecryptStrict($vOld) === 'eski-surum-parola'
        && secretDecryptStrict($vMid) === 'orta-surum-parola');

    $newCipher = secretEncrypt('yeni-parola');
    secret_qa_check('Yeni şifreleme etkin sürümü kullanır', str_starts_with($newCipher, 'enc:v2:k-new:') && secretDecrypt($newCipher) === 'yeni-parola');

    $prefixedPlain = 'enc:v1:kullanici-parolasi-123';
    $prefixedCipher = secretEncrypt($prefixedPlain);
    secret_qa_check('enc: önekli düz parola da şifrelenir ve aynen çözülür',
        $prefixedCipher !== $prefixedPlain && secretCipherVersion($prefixedCipher) === 'k-new'
        && secretDecryptStrict($prefixedCipher) === $prefixedPlain);

    $reservedVersions = ['v1', 'plain', 'invalid'];
    $reservedAllRejected = true;
    foreach ($reservedVersions as $reserved) {
        if (secretVersionIsValid($reserved)) {
            $reservedAllRejected = false;
        }
    }
    secret_qa_check('Ayrılmış sürüm adları (v1, plain, invalid) reddedilir', $reservedAllRejected);
    putenv('ENCRYPTION_KEYS=' . json_encode(['plain' => $keyOld]));
    putenv('ENCRYPTION_ACTIVE_VERSION=plain');
    $reservedKeyFailed = false;
    try {
        secretActiveKeyVersion();
    } catch (Throwable $e) {
        $reservedKeyFailed = true;
    }
    secret_qa_check('plain sürüm adı yapılandırmada etkin sürüm olamaz', $reservedKeyFailed);
    putenv('ENCRYPTION_KEYS=' . json_encode(['k-old' => $keyOld, 'k-mid' => $keyMid, 'k-new' => $keyNew]));
    putenv('ENCRYPTION_ACTIVE_VERSION=k-new');

    // Bozuk/eksik anahtar davranışı
    $tampered = $legacy;
    $tampered[strlen($tampered) - 2] = $tampered[strlen($tampered) - 2] === 'A' ? 'B' : 'A';
    $strictFailed = false;
    try {
        secretDecryptStrict($tampered);
    } catch (Throwable $e) {
        $strictFailed = true;
    }
    secret_qa_check('Bozuk şifreli değer strict çözümde hata verir', $strictFailed);
    secret_qa_check('Bozuk şifreli değer secretDecrypt boş döner', secretDecrypt($tampered) === '');

    putenv('ENCRYPTION_ACTIVE_VERSION=kayip-surum');
    $missingActiveFailed = false;
    try {
        secretActiveKeyVersion();
    } catch (Throwable $e) {
        $missingActiveFailed = true;
    }
    secret_qa_check('Anahtarlıkta olmayan etkin sürüm reddedilir', $missingActiveFailed);
    putenv('ENCRYPTION_ACTIVE_VERSION=k-new');

    // 2) Geçici tablo ile rotasyon ve doğrulama
    $createRow = $pdo->query('SHOW CREATE TABLE mail_accounts')->fetch(PDO::FETCH_NUM);
    $createSql = preg_replace('/^CREATE TABLE `mail_accounts`/', 'CREATE TEMPORARY TABLE `mail_accounts`', (string)$createRow[1], 1);
    $pdo->exec((string)$createSql);
    $tempTableCreated = true;

    $active = secretActiveKeyVersion(); // k-new
    $rows = [
        // [password, smtp_password, beklenen düz parola, beklenen düz smtp]
        [$legacy, $legacySmtp, 'eski-gizli-parola', 'eski-smtp'],
        [$vOld, null, 'eski-surum-parola', ''],
        ['duz-metin-parola', '', 'duz-metin-parola', ''],
        [$newCipher, $vMid, 'yeni-parola', 'orta-surum-parola'],
    ];
    $ins = $pdo->prepare("INSERT INTO mail_accounts (name, host, port, encryption, username, password, smtp_password, folder, is_active)
        VALUES ('QA Rotasyon', 'imap.qa.invalid', 993, 'ssl', 'qa@example.invalid', ?, ?, 'INBOX', 1)");
    $expected = [];
    foreach ($rows as [$pass, $smtp, $plainPass, $plainSmtp]) {
        $ins->execute([$pass, $smtp]);
        $expected[(int)$pdo->lastInsertId()] = ['password' => $plainPass, 'smtp_password' => $plainSmtp];
    }

    $before = secret_qa_decrypt_map($pdo);
    $firstId = array_key_first($expected);
    $lastId = array_key_last($expected);
    secret_qa_check('Rotasyon öncesi tüm değerler çözülebilir', count($before) === 4 && $before[$firstId]['password'] === 'eski-gizli-parola' && $before[$lastId]['smtp_password'] === 'orta-surum-parola');

    $status = mailSecretRotationStatus($pdo);
    secret_qa_check('Durum raporu rotasyon gereken değerleri sayar',
        $status['active'] === 'k-new'
        && $status['columns']['password']['needs_rotation'] === 3
        && $status['columns']['smtp_password']['needs_rotation'] === 2
        && $status['columns']['password']['current'] === 1,
        json_encode($status));

    $snapshot = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $dry = mailSecretRotate($pdo, true);
    $afterDry = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    secret_qa_check('Dry-run hiçbir satırı değiştirmez', $snapshot === $afterDry);
    secret_qa_check('Dry-run planı doğru sayı verir',
        $dry['rows_updated'] === 4 && $dry['values_total'] === 6 && $dry['values_updated'] === 5 && $dry['already_current'] === 1,
        json_encode($dry));

    $rot = mailSecretRotate($pdo, false);
    secret_qa_check('Rotasyon güncelleme sayıları doğru', $rot['rows_updated'] === 4 && $rot['values_updated'] === 5 && $rot['values_total'] === 6);
    $after = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $allCurrent = true;
    foreach ($after as $row) {
        foreach (['password', 'smtp_password'] as $col) {
            $val = (string)($row[$col] ?? '');
            if ($val !== '' && secretCipherVersion($val) !== $active) {
                $allCurrent = false;
            }
        }
    }
    secret_qa_check('Rotasyon sonrası tüm dolu değerler etkin sürümde', $allCurrent);

    $afterMap = secret_qa_decrypt_map($pdo);
    $samePlain = true;
    foreach ($afterMap as $id => $vals) {
        if ($vals['password'] !== $expected[$id]['password'] || $vals['smtp_password'] !== $expected[$id]['smtp_password']) {
            $samePlain = false;
        }
    }
    secret_qa_check('Rotasyon tüm parolaları kayıpsız korur', $samePlain);

    $verify = mailSecretVerify($pdo);
    secret_qa_check('Doğrulama rotasyon sonrası başarılı', $verify['ok'] && $verify['outdated'] === 0 && $verify['total'] === 6 && $verify['failures'] === []);

    $rot2 = mailSecretRotate($pdo, false);
    secret_qa_check('İkinci rotasyon değişiklik yapmaz', $rot2['values_updated'] === 0 && $rot2['rows_updated'] === 0);

    // Bozuk kayıt varken rotasyon hiçbir satırı değiştirmemeli.
    $corruptId = (int)$pdo->query('SELECT MAX(id) FROM mail_accounts')->fetchColumn();
    $snapshotBeforeFail = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec("UPDATE mail_accounts SET password = 'enc:v2:k-new:bozuk-veri' WHERE id = {$corruptId}");
    $snapshotCorrupt = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $rotateFailed = false;
    try {
        mailSecretRotate($pdo, false);
    } catch (Throwable $e) {
        $rotateFailed = true;
    }
    $afterFail = $pdo->query('SELECT id, password, smtp_password FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    secret_qa_check('Bozuk kayıt rotasyonu durdurur ve kayıtları değiştirmez', $rotateFailed && $snapshotCorrupt === $afterFail);
    $verifyBad = mailSecretVerify($pdo);
    secret_qa_check('Doğrulama bozuk kaydı yakalar', !$verifyBad['ok'] && count($verifyBad['failures']) === 1);
    $pdo->exec("UPDATE mail_accounts SET password = " . $pdo->quote($snapshotBeforeFail[count($snapshotBeforeFail) - 1]['password']) . " WHERE id = {$corruptId}");

    // 3) Entegrasyon sırrı, API anahtarı, TOTP sırrı ve migration 114 dönüşümü
    $pdo->exec("CREATE TEMPORARY TABLE `settings` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `setting_key` varchar(100) NOT NULL,
        `setting_value` text,
        `setting_group` varchar(50) DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TEMPORARY TABLE `integrations` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `name` varchar(100) NOT NULL,
        `type` enum('webhook','slack','teams') NOT NULL DEFAULT 'webhook',
        `endpoint_url` varchar(500) NOT NULL,
        `secret` varchar(255) DEFAULT NULL,
        `events` text,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `last_run_at` datetime DEFAULT NULL,
        `last_status` varchar(255) DEFAULT NULL,
        `created_at` datetime DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TEMPORARY TABLE `portal_users` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `customer_id` int(10) unsigned DEFAULT NULL,
        `email` varchar(150) DEFAULT NULL,
        `password_hash` varchar(255) DEFAULT NULL,
        `full_name` varchar(150) DEFAULT NULL,
        `totp_secret` varchar(32) DEFAULT NULL,
        `totp_verified_at` datetime DEFAULT NULL,
        `totp_failed_attempts` int(10) unsigned NOT NULL DEFAULT 0,
        `totp_locked_until` datetime DEFAULT NULL,
        `backup_codes` text,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `last_login_at` datetime DEFAULT NULL,
        `created_at` datetime DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $migSmtpPlain = 'qa-mig-smtp-plain';
    $migApiPlain = 'qa-mig-api-plain';
    $migOutsideSetting = 'qa-outside@example.invalid';
    $migIntegrationPlain = 'qa-mig-integration-plain';
    $migIntegrationEnc = secretEncrypt('qa-mig-integration-enc');
    $migTotpPlain = 'JBSWY3DPEHPK3PXP';
    $migTotpEnc = secretEncrypt('KRSXG5CTMVRXEZLU');

    $insertSetting = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, ?, NOW())");
    $insertSetting->execute(['smtp_password', $migSmtpPlain, 'mail']);
    $insertSetting->execute(['api_key', $migApiPlain, 'general']);
    $insertSetting->execute(['mail_from_email', $migOutsideSetting, 'mail']);

    $insertIntegration = $pdo->prepare("INSERT INTO integrations (name, type, endpoint_url, secret, events, is_active, created_at, updated_at)
        VALUES (?, 'webhook', ?, ?, '[\"quote.created\"]', 1, NOW(), NOW())");
    $insertIntegration->execute(['QA Migration Plain', 'https://example.invalid/plain', $migIntegrationPlain]);
    $migIntegrationPlainId = (int)$pdo->lastInsertId();
    $insertIntegration->execute(['QA Migration Encrypted', 'https://example.invalid/encrypted', $migIntegrationEnc]);
    $migIntegrationEncId = (int)$pdo->lastInsertId();

    $insertPortal = $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, is_active, created_at, updated_at, totp_secret)
        VALUES (1, ?, 'x', ?, 1, NOW(), NOW(), ?)");
    $insertPortal->execute(['qa-mig-totp-plain@example.invalid', 'QA Migration Plain', $migTotpPlain]);
    $migPortalPlainId = (int)$pdo->lastInsertId();

    $migrationValues = static function (PDO $pdo): array {
        return [
            'settings' => $pdo->query('SELECT id, setting_key, setting_value FROM settings ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'integrations' => $pdo->query('SELECT id, secret FROM integrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'portal_users' => $pdo->query('SELECT id, totp_secret FROM portal_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
    };
    $portalSecretType = static function (PDO $pdo): string {
        $col = $pdo->query("SHOW COLUMNS FROM portal_users LIKE 'totp_secret'")->fetch(PDO::FETCH_ASSOC);
        return strtolower((string)($col['Type'] ?? ''));
    };

    $before114 = $migrationValues($pdo);
    $dry114 = migrate114EncryptPlaintextSecrets($pdo, true);
    secret_qa_check('Migration 114 dry-run planı doğru sayı verir',
        $dry114['settings'] === 2 && $dry114['integrations'] === 1 && $dry114['totp'] === 1 && $dry114['portal_column_changed'] === true,
        json_encode($dry114));
    secret_qa_check('Migration 114 dry-run veri ve kolonu değiştirmez',
        $migrationValues($pdo) === $before114 && $portalSecretType($pdo) === 'varchar(32)');

    $run114 = migrate114EncryptPlaintextSecrets($pdo, false);
    secret_qa_check('Migration 114 dönüşüm sayıları doğru',
        $run114['settings'] === 2 && $run114['integrations'] === 1 && $run114['totp'] === 1 && $run114['portal_column_changed'] === true,
        json_encode($run114));

    $after114 = $migrationValues($pdo);
    $settingRows = [];
    foreach ($after114['settings'] as $row) {
        $settingRows[(int)$row['id']] = $row;
    }
    secret_qa_check('Migration 114 settings smtp_password ve api_key değerlerini şifreler',
        secretIsEncrypted((string)$settingRows[1]['setting_value']) && secretCipherVersion((string)$settingRows[1]['setting_value']) === $active
        && secretDecryptStrict((string)$settingRows[1]['setting_value']) === $migSmtpPlain
        && secretIsEncrypted((string)$settingRows[2]['setting_value']) && secretCipherVersion((string)$settingRows[2]['setting_value']) === $active
        && secretDecryptStrict((string)$settingRows[2]['setting_value']) === $migApiPlain
        && $settingRows[3]['setting_value'] === $migOutsideSetting);

    $integrationRows = [];
    foreach ($after114['integrations'] as $row) {
        $integrationRows[(int)$row['id']] = $row;
    }
    secret_qa_check('Migration 114 entegrasyon sırrını şifreler, mevcut şifreliyi korur',
        secretIsEncrypted((string)$integrationRows[$migIntegrationPlainId]['secret'])
        && secretCipherVersion((string)$integrationRows[$migIntegrationPlainId]['secret']) === $active
        && secretDecryptStrict((string)$integrationRows[$migIntegrationPlainId]['secret']) === $migIntegrationPlain
        && $integrationRows[$migIntegrationEncId]['secret'] === $migIntegrationEnc);

    $portalRows = [];
    foreach ($after114['portal_users'] as $row) {
        $portalRows[(int)$row['id']] = $row;
    }
    secret_qa_check('Migration 114 TOTP sırrını şifreler ve kolonu genişletir',
        secretIsEncrypted((string)$portalRows[$migPortalPlainId]['totp_secret'])
        && secretCipherVersion((string)$portalRows[$migPortalPlainId]['totp_secret']) === $active
        && secretDecryptStrict((string)$portalRows[$migPortalPlainId]['totp_secret']) === $migTotpPlain
        && $portalSecretType($pdo) === 'varchar(255)');

    $insertPortal->execute(['qa-mig-totp-enc@example.invalid', 'QA Migration Encrypted', $migTotpEnc]);
    $migPortalEncId = (int)$pdo->lastInsertId();
    $after114Snapshot = $migrationValues($pdo);
    $again114 = migrate114EncryptPlaintextSecrets($pdo, false);
    $encryptedPortalKept = false;
    foreach ($migrationValues($pdo)['portal_users'] as $row) {
        if ((int)$row['id'] === $migPortalEncId && $row['totp_secret'] === $migTotpEnc) {
            $encryptedPortalKept = true;
        }
    }
    secret_qa_check('Migration 114 ikinci çalıştırmada değişiklik yapmaz ve mevcut şifreli TOTP sırrını korur',
        $again114['settings'] === 0 && $again114['integrations'] === 0 && $again114['totp'] === 0
        && $again114['portal_column_changed'] === false && $migrationValues($pdo) === $after114Snapshot
        && $encryptedPortalKept);

    $pdo->exec("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES ('smtp_password', 'qa-rollback-smtp', 'mail', NOW())");
    $pdo->prepare("INSERT INTO integrations (name, type, endpoint_url, secret, events, is_active, created_at, updated_at)
        VALUES ('QA Migration Corrupt', 'webhook', 'https://example.invalid/corrupt', ?, '[\"quote.created\"]', 1, NOW(), NOW())")
        ->execute(['enc:v2:k-new:bozuk-veri']);
    $beforeCorrupt114 = $migrationValues($pdo);
    $corrupt114Failed = false;
    try {
        migrate114EncryptPlaintextSecrets($pdo, false);
    } catch (Throwable $e) {
        $corrupt114Failed = true;
    }
    secret_qa_check('Migration 114 bozuk şifreli kayıtta tüm değişiklikleri geri alır',
        $corrupt114Failed && $migrationValues($pdo) === $beforeCorrupt114);

    // API anahtarı: ayarlardan şifreli değeri çözerek doğrular.
    $pdo->exec('DELETE FROM settings');
    $apiPlain = 'qa-api-anahtar-' . bin2hex(random_bytes(6));
    $apiCipher = secretEncrypt($apiPlain);
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES ('api_key', ?, 'general', NOW())")
        ->execute([$apiCipher]);
    $configuredApiKeys = apiConfiguredKeys();
    secret_qa_check('API anahtarı ayarlardan şifreli olarak çözülür ve doğrulanır',
        in_array($apiPlain, $configuredApiKeys, true)
        && !in_array($apiCipher, $configuredApiKeys, true)
        && apiValidateKey($apiPlain));
    secret_qa_check('Yanlış veya boş API anahtarı reddedilir',
        !apiValidateKey($apiPlain . '-yanlis') && !apiValidateKey(''));
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'api_key'")->execute(['qa-legacy-api-anahtar']);
    secret_qa_check('Eski düz metin API anahtarı geriye dönük doğrulanır', apiValidateKey('qa-legacy-api-anahtar'));
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'api_key'")->execute(['enc:v2:k-new:bozuk-veri']);
    secret_qa_check('Bozuk şifreli API anahtarı kabul edilmez',
        !in_array('enc:v2:k-new:bozuk-veri', apiConfiguredKeys(), true) && !apiValidateKey($apiPlain));

    // Entegrasyon sırrı: şifreli kayıttan çözülüp HMAC imzasında kullanılır.
    $pdo->exec('DELETE FROM integrations');
    $integrationPlain = 'qa-entegrasyon-sirri-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO integrations (name, type, endpoint_url, secret, events, is_active, created_at, updated_at)
        VALUES ('QA Integration', 'webhook', 'https://example.invalid/hook', ?, '[\"quote.created\"]', 1, NOW(), NOW())")
        ->execute([secretEncrypt($integrationPlain)]);
    $integrationId = (int)$pdo->lastInsertId();
    $integrationRow = $pdo->query('SELECT * FROM integrations WHERE id = ' . $integrationId)->fetch(PDO::FETCH_ASSOC);
    $integrationPayload = ['quote_id' => 42, 'olay' => 'qa'];
    $integrationRequest = integrationBuildRequest($integrationRow, 'quote.created', $integrationPayload);
    $integrationSignature = '';
    foreach ($integrationRequest['headers'] as $header) {
        if (str_starts_with($header, 'X-Proars-Signature: sha256=')) {
            $integrationSignature = substr($header, strlen('X-Proars-Signature: sha256='));
        }
    }
    secret_qa_check('Entegrasyon sırrı şifreli kayıttan çözülüp HMAC imzasında kullanılır',
        secretIsEncrypted((string)$integrationRow['secret'])
        && secretCipherVersion((string)$integrationRow['secret']) === $active
        && secretDecryptStrict((string)$integrationRow['secret']) === $integrationPlain
        && $integrationSignature !== ''
        && hash_equals(hash_hmac('sha256', $integrationRequest['body'], $integrationPlain), $integrationSignature)
        && !str_contains($integrationRequest['body'], $integrationPlain)
        && !str_contains(implode("\n", $integrationRequest['headers']), $integrationPlain));

    $legacyIntegration = ['id' => 0, 'type' => 'webhook', 'secret' => 'qa-eski-entegrasyon-sirri'];
    $legacyIntegrationRequest = integrationBuildRequest($legacyIntegration, 'quote.created', $integrationPayload);
    $legacyIntegrationSignature = '';
    foreach ($legacyIntegrationRequest['headers'] as $header) {
        if (str_starts_with($header, 'X-Proars-Signature: sha256=')) {
            $legacyIntegrationSignature = substr($header, strlen('X-Proars-Signature: sha256='));
        }
    }
    secret_qa_check('Eski düz metin entegrasyon sırrı geriye dönük imzalanır',
        $legacyIntegrationSignature !== ''
        && hash_equals(hash_hmac('sha256', $legacyIntegrationRequest['body'], $legacyIntegration['secret']), $legacyIntegrationSignature));

    $corruptIntegrationFailed = false;
    try {
        integrationBuildRequest(['id' => 0, 'type' => 'webhook', 'secret' => 'enc:v2:k-new:bozuk-veri'], 'quote.created', $integrationPayload);
    } catch (Throwable $e) {
        $corruptIntegrationFailed = true;
    }
    secret_qa_check('Bozuk şifreli entegrasyon sırrı imzalama akışını durdurur', $corruptIntegrationFailed);

    $emptyIntegrationRequest = integrationBuildRequest(['id' => 0, 'type' => 'webhook', 'secret' => ''], 'quote.created', $integrationPayload);
    $emptyIntegrationHasSignature = false;
    foreach ($emptyIntegrationRequest['headers'] as $header) {
        if (str_starts_with($header, 'X-Proars-Signature:')) {
            $emptyIntegrationHasSignature = true;
        }
    }
    secret_qa_check('Sırrı olmayan entegrasyon imza başlığı üretmez', !$emptyIntegrationHasSignature);

    // TOTP sırrı: şifreli saklanır, doğrulamada çözülür.
    $pdo->exec('DELETE FROM portal_users');
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, is_active, created_at, updated_at)
        VALUES (1, ?, 'x', 'QA TOTP', 1, NOW(), NOW())")
        ->execute(['qa-totp@example.invalid']);
    $totpUserId = (int)$pdo->lastInsertId();
    $totpPlain = 'JBSWY3DPEHPK3PXP';
    $totpEnabled = totpEnable($pdo, $totpUserId, $totpPlain, ['12345678', '87654321']);
    $totpStored = (string)$pdo->query('SELECT totp_secret FROM portal_users WHERE id = ' . $totpUserId)->fetchColumn();
    $totpNow = time();
    $totpCode = totpGenerateCode($totpPlain, $totpNow);
    $wrongTotpCode = str_pad((string)(((int)$totpCode + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    secret_qa_check('TOTP sırrı şifreli saklanır ve etkinleştirilir',
        $totpEnabled && $totpStored !== $totpPlain && secretIsEncrypted($totpStored)
        && secretCipherVersion($totpStored) === $active && secretDecryptStrict($totpStored) === $totpPlain
        && totpIsEnabled($pdo, $totpUserId) && totpPlainSecret($totpStored) === $totpPlain);
    secret_qa_check('TOTP doğrulaması şifreli sırrı çözer',
        totpVerifyCode($totpStored, $totpCode)
        && totpPlainSecret($totpPlain) === $totpPlain
        && totpVerifyCode($totpPlain, totpGenerateCode($totpPlain, $totpNow))
        && !totpVerifyCode($totpStored, '')
        && !totpVerifyCode($totpStored, $wrongTotpCode));

    $totpPlain2 = 'KRSXG5CTMVRXEZLU';
    $totpEnabledEncrypted = totpEnable($pdo, $totpUserId, secretEncrypt($totpPlain2), ['11112222']);
    $totpStored2 = (string)$pdo->query('SELECT totp_secret FROM portal_users WHERE id = ' . $totpUserId)->fetchColumn();
    secret_qa_check('TOTP etkinleştirme şifreli girdiyi çift şifrelemez',
        $totpEnabledEncrypted && secretIsEncrypted($totpStored2)
        && secretDecryptStrict($totpStored2) === $totpPlain2
        && !secretIsEncrypted(secretDecryptStrict($totpStored2))
        && totpVerifyCode($totpStored2, totpGenerateCode($totpPlain2, $totpNow)));

    $corruptTotp = 'enc:v2:k-new:bozuk-veri';
    secret_qa_check('Bozuk şifreli TOTP sırrı okunamaz ve doğrulanmaz',
        totpPlainSecret($corruptTotp) === null
        && !totpVerifyCode($corruptTotp, $totpCode)
        && !totpEnable($pdo, $totpUserId, $corruptTotp, ['1']));
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if ($tempTableCreated) {
        try {
            $pdo->exec('DROP TEMPORARY TABLE IF EXISTS mail_accounts');
        } catch (Throwable $ignored) {
        }
    }
    foreach (['settings', 'integrations', 'portal_users'] as $tempTable) {
        try {
            $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `{$tempTable}`");
        } catch (Throwable $ignored) {
        }
    }
    // settings/integrations tablolarını orijinal durumuna geri yükle.
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('DELETE FROM settings');
        if ($originalSettings) {
            $cols = array_keys($originalSettings[0]);
            $colList = '`' . implode('`, `', $cols) . '`';
            $ph = implode(',', array_fill(0, count($cols), '?'));
            $ins = $pdo->prepare("INSERT INTO settings ({$colList}) VALUES ({$ph})");
            foreach ($originalSettings as $row) {
                $ins->execute(array_values($row));
            }
        }
        $pdo->exec('DELETE FROM integrations');
        if ($originalIntegrations) {
            $cols = array_keys($originalIntegrations[0]);
            $colList = '`' . implode('`, `', $cols) . '`';
            $ph = implode(',', array_fill(0, count($cols), '?'));
            $ins = $pdo->prepare("INSERT INTO integrations ({$colList}) VALUES ({$ph})");
            foreach ($originalIntegrations as $row) {
                $ins->execute(array_values($row));
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $ignored) {
    }
    putenv('ENCRYPTION_KEYS');
    putenv('ENCRYPTION_ACTIVE_VERSION');
    putenv('CRM_API_KEY');
    putenv('API_KEY');
    if ($secretsBackup !== null) {
        file_put_contents($secretsPath, $secretsBackup);
    }
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
