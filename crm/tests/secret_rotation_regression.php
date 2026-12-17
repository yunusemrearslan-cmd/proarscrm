<?php
/**
 * Anahtar sürümleme ve mail hesabı parola rotasyonu regresyon testi.
 *
 * Geçici bir TEMPORARY mail_accounts tablosu kullanır; gerçek kayıtlara dokunmaz.
 * Çalıştırma:
 *   php crm/tests/secret_rotation_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'secret_rotation.php';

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

try {
    // Test sırasında dış ortam değişkenleri etkisiz olsun.
    putenv('ENCRYPTION_KEYS');
    putenv('ENCRYPTION_ACTIVE_VERSION');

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
    putenv('ENCRYPTION_KEYS');
    putenv('ENCRYPTION_ACTIVE_VERSION');
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
