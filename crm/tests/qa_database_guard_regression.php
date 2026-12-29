<?php
/**
 * Proars CRM - QA veritabanı koruması regresyon testi
 *
 * crm/tests altındaki betikler crm/config/database.php dosyasını yüklerken
 * QA/test dışı CRM_DB_NAME değeriyle engellenmeli; e2e_seed.php de istisna
 * değildir. run_regression.php canlı proars_crm adını reddetmeli, QA adıyla
 * çalışmalıdır.
 *
 * Calistirma: php crm/tests/run_regression.php qa_database_guard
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

function qdg_run(string $script, array $env, array $args = []): array
{
    $proc = proc_open(
        array_merge([PHP_BINARY, $script], $args),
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

$suffix = bin2hex(random_bytes(4));
$probe = __DIR__ . '/.qa_guard_probe_' . $suffix . '.php';
$seedDir = __DIR__ . '/.qa_guard_seed_' . $suffix;
$seedProbe = $seedDir . '/e2e_seed.php';
$runner = __DIR__ . '/run_regression.php';
$qaDb = (string)(getenv('CRM_DB_NAME') ?: '');
if ($qaDb === '') {
    $qaDb = 'proars_crm_qa_guard';
}
$baseEnv = getenv() ?: [];
$baseEnv['CRM_DB_NAME'] = 'proars_crm';

try {
    file_put_contents($probe, "<?php\nrequire __DIR__ . '/../config/database.php';\necho 'LOADED';\n");

    [$exit, $out, $err] = qdg_run($probe, $baseEnv);
    qdg_check(
        'crm/tests altindaki non-QA betik database.php yuklemeyi reddeder',
        $exit === 2 && !str_contains($out, 'LOADED'),
        "exit={$exit} out={$out} err={$err}"
    );
    qdg_check(
        'Engelleme mesaji QA veritabani kuralini aciklar',
        str_contains($err, 'Bu test yalnız QA veritabanında çalışır'),
        "err={$err}"
    );

    $qaEnv = $baseEnv;
    $qaEnv['CRM_DB_NAME'] = $qaDb;
    [$exit, $out, $err] = qdg_run($probe, $qaEnv);
    qdg_check(
        'QA veritabani adiyla dogrudan yukleme serbesttir',
        $exit === 0 && str_contains($out, 'LOADED'),
        "exit={$exit} out={$out} err={$err}"
    );

    @mkdir($seedDir, 0775, true);
    file_put_contents($seedProbe, "<?php\nrequire __DIR__ . '/../../config/database.php';\necho 'LOADED';\n");
    [$exit, $out, $err] = qdg_run($seedProbe, $baseEnv);
    qdg_check(
        'e2e_seed.php non-QA veritabanini reddeder',
        $exit === 2 && !str_contains($out, 'LOADED') && str_contains($err, 'Bu test yalnız QA veritabanında çalışır'),
        "exit={$exit} out={$out} err={$err}"
    );
    [$exit, $out, $err] = qdg_run($seedProbe, $qaEnv);
    qdg_check(
        'e2e_seed.php QA veritabaniyla yuklenir',
        $exit === 0 && str_contains($out, 'LOADED'),
        "exit={$exit} out={$out} err={$err}"
    );

    [$exit, $out, $err] = qdg_run($runner, $baseEnv, ['--list']);
    qdg_check(
        'run_regression.php canli proars_crm adini reddeder',
        $exit === 2 && $out === '' && str_contains($err, 'Güvenlik: Bu test yalnız QA veritabanında çalışır'),
        "exit={$exit} out={$out} err={$err}"
    );

    [$exit, $out, $err] = qdg_run($runner, $qaEnv, ['--list']);
    qdg_check(
        'run_regression.php QA adiyla listelemeye izin verir',
        $exit === 0 && str_contains($out, 'secrets:'),
        "exit={$exit} err={$err}"
    );
} finally {
    if (is_file($probe)) {
        @unlink($probe);
    }
    if (is_file($seedProbe)) {
        @unlink($seedProbe);
    }
    if (is_dir($seedDir)) {
        @rmdir($seedDir);
    }
}

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
