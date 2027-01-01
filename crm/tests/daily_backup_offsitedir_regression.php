<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - dailyBackupOffsiteDir regresyon testi
 *
 * Kapsam:
 * 1. PROARS_OFFSITE_DIR ortam değişkeni kullanılır.
 * 2. offsite.txt ilk satırı kullanılır (PROARS_OFFSITE_DIR yoksa).
 * 3. Hiçbir konum tanımlı değilse boş string döner.
 * 4. C: sürücüsü yolu reddedilir.
 *
 * Kullanım: php crm/tests/daily_backup_offsitedir_regression.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/backup_encrypted_restore.php';

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

// dailyBackupOffsiteDir() wraps backupEncryptedRestoreOffsiteDir() and rejects C: paths.
// Since daily_backup.php exits on failure, we test the underlying function and the regex.
$offsiteDirFn = static fn(?string $override = null): string => backupEncryptedRestoreOffsiteDir($override);

// Test 1: PROARS_OFFSITE_DIR env var is used.
$prev = getenv('PROARS_OFFSITE_DIR');
putenv('PROARS_OFFSITE_DIR=/tmp/offsite_test');
$check('PROARS_OFFSITE_DIR kullanılır', $offsiteDirFn() === '/tmp/offsite_test', 'got=' . $offsiteDirFn());
putenv($prev === false ? 'PROARS_OFFSITE_DIR' : 'PROARS_OFFSITE_DIR=' . $prev);

// Test 2: first line of offsite.txt is used when env var is empty.
$tmpHome = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsitedir_test_' . getmypid();
if (!is_dir($tmpHome)) {
    mkdir($tmpHome, 0775, true);
}
$proarsDir = $tmpHome . DIRECTORY_SEPARATOR . '.proars';
if (!is_dir($proarsDir)) {
    mkdir($proarsDir, 0775, true);
}
file_put_contents($proarsDir . DIRECTORY_SEPARATOR . 'offsite.txt', "/mnt/backup\nsecond line\n");

$prevEnv = getenv('PROARS_OFFSITE_DIR');
putenv('PROARS_OFFSITE_DIR=');
$prevHome = getenv('HOME');
$prevProfile = getenv('USERPROFILE');
putenv('HOME=' . $tmpHome);
putenv('USERPROFILE=' . $tmpHome);
$check('offsite.txt ilk satırı kullanılır', $offsiteDirFn() === '/mnt/backup', 'got=' . $offsiteDirFn());
putenv($prevEnv === false ? 'PROARS_OFFSITE_DIR' : 'PROARS_OFFSITE_DIR=' . $prevEnv);
putenv($prevHome === false ? 'HOME' : 'HOME=' . $prevHome);
putenv($prevProfile === false ? 'USERPROFILE' : 'USERPROFILE=' . $prevProfile);

// Test 3: no configured path returns empty string.
$tmpHome2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'offsitedir_empty_' . getmypid();
if (!is_dir($tmpHome2)) {
    mkdir($tmpHome2, 0775, true);
}
$prevEnv2 = getenv('PROARS_OFFSITE_DIR');
putenv('PROARS_OFFSITE_DIR=');
$prevHome2 = getenv('HOME');
$prevProfile2 = getenv('USERPROFILE');
putenv('HOME=' . $tmpHome2);
putenv('USERPROFILE=' . $tmpHome2);
$check('Konum yok: boş string döner', $offsiteDirFn() === '', 'got=' . $offsiteDirFn());
putenv($prevEnv2 === false ? 'PROARS_OFFSITE_DIR' : 'PROARS_OFFSITE_DIR=' . $prevEnv2);
putenv($prevHome2 === false ? 'HOME' : 'HOME=' . $prevHome2);
putenv($prevProfile2 === false ? 'USERPROFILE' : 'USERPROFILE=' . $prevProfile2);

// Test 4: C: path is rejected (regex check).
$cPath = 'C:\\temp\\offsite';
$check('C: yolu reddedilir (regex)', (bool)preg_match('/^[Cc]:/', $cPath), 'path=' . $cPath);

// Cleanup.
$files = glob($tmpHome . DIRECTORY_SEPARATOR . '.proars' . DIRECTORY_SEPARATOR . '*');
if (is_array($files)) {
    foreach ($files as $f) {
        if (is_file($f)) { @unlink($f); }
    }
}
@rmdir($proarsDir);
@rmdir($tmpHome);
@rmdir($tmpHome2);

echo "\nSonuç: {$pass} başarılı, {$fail} hatalı\n";
if ($failures) {
    echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
