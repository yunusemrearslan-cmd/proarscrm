<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Regresyon koşucusu baseline içe aktarma hatası regresyon testi
 *
 * Baseline içe aktarması başarısız olduğunda koşucunun hemen sıfır dışı kodla
 * çıkmasını, JUnit raporunda sıfır hata yazmamasını ve testleri başlatmamasını
 * doğrular. İki yol denenir:
 *  1. mysql istemcisi baseline içe aktarmada hata kodu döndürür.
 *  2. mysql istemcisi 0 döndürür ama şema hiç oluşmaz (sessiz boş içe aktarma).
 *
 * Kullanım: php crm/tests/run_regression.php runner_baseline_failure
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function rbf_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$runner = __DIR__ . '/run_regression.php';
$src = (string)file_get_contents($runner);
rbf_check('Koşucu kaynağı var', $src !== '');
rbf_check('qaBaselineFailure() tanımlı', str_contains($src, 'function qaBaselineFailure('));
rbf_check('qaBaselineFailure() başlangıç ve test öncesi yeniden kurulumda çağrılıyor', substr_count($src, 'qaBaselineFailure(') >= 3);

$suffix = bin2hex(random_bytes(4));
$tmpDir = getenv('CRM_TEST_TMP_DIR') ?: sys_get_temp_dir();
$junitFailRc = $tmpDir . DIRECTORY_SEPARATOR . 'proars_rbf_junit_rc_' . $suffix . '.xml';
$junitEmpty = $tmpDir . DIRECTORY_SEPARATOR . 'proars_rbf_junit_empty_' . $suffix . '.xml';
$wrapper = $tmpDir . DIRECTORY_SEPARATOR . 'proars_rbf_mysql_' . $suffix . (PHP_OS_FAMILY === 'Windows' ? '.cmd' : '.sh');

$realMysql = getenv('CRM_MYSQL_BIN') ?: (PHP_OS_FAMILY === 'Windows'
    ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
    : 'mysql');
if (PHP_OS_FAMILY === 'Windows') {
    $script = "@echo off\r\n"
        . "echo %* | findstr /C:\" -e \" >nul\r\n"
        . "if not errorlevel 1 (\r\n"
        . "  \"" . str_replace('/', '\\', $realMysql) . "\" %*\r\n"
        . "  exit /b %errorlevel%\r\n"
        . ")\r\n"
        . "if \"%FAKE_MYSQL_MODE%\"==\"empty\" exit /b 0\r\n"
        . "echo ERROR 1064 (42000) at line 1: simulated baseline import failure 1>&2\r\n"
        . "exit /b 1\r\n";
} else {
    $script = "#!/bin/sh\n"
        . "for a in \"\$@\"; do\n"
        . "  if [ \"\$a\" = \"-e\" ]; then exec " . escapeshellarg($realMysql) . " \"\$@\"; fi\n"
        . "done\n"
        . "if [ \"\$FAKE_MYSQL_MODE\" = \"empty\" ]; then exit 0; fi\n"
        . "echo 'ERROR 1064 (42000) at line 1: simulated baseline import failure' >&2\n"
        . "exit 1\n";
}
file_put_contents($wrapper, $script);
@chmod($wrapper, 0755);
rbf_check('Sahte mysql sarmalayıcısı oluşturuldu', is_file($wrapper));

$runRunner = static function (string $mode, string $junitFile) use ($runner, $wrapper): array {
    $env = getenv() ?: [];
    $env['CRM_MYSQL_BIN'] = $wrapper;
    $env['CRM_JUNIT_FILE'] = $junitFile;
    $env['FAKE_MYSQL_MODE'] = $mode;
    $env['CRM_TEST_SKIP_LOCK'] = '1';
    $log = $junitFile . '.log';
    $proc = proc_open([PHP_BINARY, $runner, 'secrets'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
    $out = '';
    $exit = null;
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            usleep(50000);
        }
        if ($exit === null) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    if (is_file($log)) {
        $out = (string)file_get_contents($log);
        @unlink($log);
    }
    return [$exit, $out];
};

try {
    foreach ([
        'hata kodu' => ['rc', $junitFailRc, 'mysql import exited'],
        'sessiz boş içe aktarma' => ['empty', $junitEmpty, 'baseline schema missing'],
    ] as $label => [$mode, $junitFile, $expected]) {
        [$exit, $out] = $runRunner($mode, $junitFile);
        rbf_check("{$label}: koşucu sıfır dışı kodla çıktı", $exit !== null && $exit !== 0, 'exit=' . var_export($exit, true));
        rbf_check("{$label}: hata mesajı yazıldı", str_contains($out, 'QA DB baseline import failed') && str_contains($out, $expected), substr($out, 0, 500));
        rbf_check("{$label}: sıfır hata özeti yok", !str_contains($out, 'Başarısız test dosyası: 0'));
        rbf_check("{$label}: testler başlatılmadı", !str_contains($out, 'testi gecti') && !str_contains($out, '=== Proars CRM Regresyon Testleri ==='));
        $xml = is_file($junitFile) ? (string)file_get_contents($junitFile) : '';
        $failuresInXml = preg_match('/testsuite[^>]*failures="(\d+)"/', $xml, $m) ? (int)$m[1] : 0;
        rbf_check("{$label}: JUnit raporu sıfır hata demiyor",
            $xml !== '' && $failuresInXml >= 1 && str_contains($xml, 'qa_baseline_import'),
            'junit=' . substr($xml, 0, 300));
    }
} catch (Throwable $e) {
    rbf_check('Test istisnası', false, $e->getMessage());
} finally {
    foreach ([$wrapper, $junitFailRc, $junitEmpty, $junitFailRc . '.log', $junitEmpty . '.log'] as $f) {
        if (is_file($f)) { @unlink($f); }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
