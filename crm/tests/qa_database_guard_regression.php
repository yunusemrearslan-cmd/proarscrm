<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - QA veritabanı koruması regresyon testi
 *
 * Kapsam:
 *  - crm/tests altındaki bir betik database.php dosyasını QA dışı adla yükleyemez.
 *  - QA veritabanı adıyla yükleme serbesttir.
 *  - e2e_seed.php de QA dışı veritabanında engellenir; istisna değildir.
 *
 * Çalıştırma: php crm/tests/run_regression.php qa_database_guard
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0;
$fail = 0;
$failures = [];

function qdg_check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($condition) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' - ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function qdg_run(array $command, array $env): array
{
    $proc = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $env
    );
    if (!is_resource($proc)) {
        return [127, '', 'betik baslatilamadi'];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return [$exit, $out, $err];
}

$probeCode = '$_SERVER["SCRIPT_FILENAME"] = ' . var_export(__FILE__, true)
    . '; require ' . var_export(dirname(__DIR__) . '/config/database.php', true)
    . '; echo "LOADED";';
$probe = [PHP_BINARY, '-r', $probeCode];
$seed = [PHP_BINARY, __DIR__ . '/e2e_seed.php'];
$qaDb = (string)(getenv('CRM_DB_NAME') ?: 'proars_crm_qa_guard');
$baseEnv = getenv() ?: [];
$baseEnv['CRM_DB_NAME'] = 'proars_crm';
$qaEnv = $baseEnv;
$qaEnv['CRM_DB_NAME'] = $qaDb;

[$exit, $out, $err] = qdg_run($probe, $baseEnv);
qdg_check(
    'crm/tests altindaki betik non-QA veritabaninda engellenir',
    $exit === 2 && !str_contains($out, 'LOADED'),
    "exit={$exit} out={$out} err={$err}"
);

[$exit, $out, $err] = qdg_run($probe, $qaEnv);
qdg_check(
    'QA veritabani adiyla yukleme serbesttir',
    $exit === 0 && str_contains($out, 'LOADED'),
    "exit={$exit} out={$out} err={$err}"
);

[$exit, $out, $err] = qdg_run($seed, $baseEnv);
qdg_check(
    'e2e_seed.php non-QA veritabaninda engellenir',
    $exit === 2 && !str_contains($out, 'Seeded:'),
    "exit={$exit} out={$out} err={$err}"
);

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
