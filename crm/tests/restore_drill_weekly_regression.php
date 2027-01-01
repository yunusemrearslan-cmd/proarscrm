<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Haftalik sifreli off-PC geri yukleme tatbikati sarmalayici testi
 *
 * Kapsam:
 *  - tools/backup/restore_drill_weekly.ps1 bin/restore_drill.php betigini cagirir.
 *  - Hata halinde FAIL log yazar ve 1 kodu ile cikar.
 *  - PowerShell sozdizimi gecerlidir ve hata durumu calistirmada dogrulanir.
 *
 * Kullanim: php crm/tests/run_regression.php restore_drill_weekly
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

$scriptPath = dirname(__DIR__, 2) . '/tools/backup/restore_drill_weekly.ps1';
$source = is_file($scriptPath) ? (string)file_get_contents($scriptPath) : '';

$check('Geri yukleme tatbikati betigi bulunur', $source !== '');
$check('Haftalik tatbikat PHP sifreli geri yukleme betigini cagirir',
    str_contains($source, 'restore_drill.php') && str_contains($source, '$drillScript'));
$check('Tatbikat PHP cikis kodunu ve ciktiyi isler',
    str_contains($source, '$exitCode = $LASTEXITCODE') && str_contains($source, '$output = & $phpExe $drillScript'));
$check('Tatbikat hatada FAIL log yazar ve 1 kodu ile cikar',
    str_contains($source, "Write-LogEntry \$logFile 'FAIL'") && str_contains($source, 'exit 1'));
$check('Tatbikat gectiginde OK log yazar ve 0 kodu ile cikar',
    str_contains($source, "Write-LogEntry \$logFile 'OK'") && str_contains($source, 'exit 0'));
$check('Tatbikat ortam degiskenleriyle test edilebilir',
    str_contains($source, 'PROARS_RESTORE_DRILL_SCRIPT') && str_contains($source, 'PROARS_PHP_EXE'));

if (PHP_OS_FAMILY === 'Windows') {
    $parseCommand = '$tokens = $null; $errors = $null; [System.Management.Automation.Language.Parser]::ParseFile('
        . var_export($scriptPath, true) . ', [ref]$tokens, [ref]$errors) | Out-Null; '
        . 'if ($errors.Count -eq 0) { "PARSE_OK" } else { $errors | ForEach-Object { $_.Message } }';
    $psParse = trim((string)shell_exec('powershell.exe -NoProfile -Command ' . escapeshellarg($parseCommand) . ' 2>&1'));
    $check('Geri yukleme tatbikati PowerShell sozdizimi gecerli', str_contains($psParse, 'PARSE_OK'), $psParse);

    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_rd_weekly_' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0775, true);
    $fakeFail = $tmpDir . DIRECTORY_SEPARATOR . 'fail.php';
    $fakeOk = $tmpDir . DIRECTORY_SEPARATOR . 'ok.php';
    $logDir = $tmpDir . DIRECTORY_SEPARATOR . 'logs';
    mkdir($logDir, 0775, true);
    file_put_contents($fakeFail, "<?php\necho \"Geri yukleme tatbikati basarisiz: test decrypt hatasi\\n\";\nexit(1);\n");
    file_put_contents($fakeOk, "<?php\necho \"Geri yukleme tatbikati gecti: test\\n\";\nexit(0);\n");
    try {
        $run = static function (string $fake) use ($scriptPath, $tmpDir, $logDir): array {
            $env = getenv() ?: [];
            $env['PROARS_PHP_EXE'] = PHP_BINARY;
            $env['PROARS_RESTORE_DRILL_SCRIPT'] = $fake;
            $env['PROARS_LOG_DIR'] = $logDir;
            $env['PROARS_WATCHDOG_NO_MSG'] = '1';
            $cmd = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $scriptPath];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
            if (!is_resource($proc)) {
                return [127, ''];
            }
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            return [$code, (string)$out];
        };
        [$failCode, $failOut] = $run($fakeFail);
        $logFile = $logDir . DIRECTORY_SEPARATOR . 'restore_drill.log';
        $failLog = is_file($logFile) ? (string)file_get_contents($logFile) : '';
        $check('Tatbikat hata durumunda 1 kodu ile cikar ve FAIL log yazar',
            $failCode === 1 && str_contains($failLog, '[FAIL]') && str_contains($failLog, 'test decrypt hatasi'),
            'exit=' . var_export($failCode, true) . ' log=' . $failLog . ' out=' . $failOut);

        [$okCode, $okOut] = $run($fakeOk);
        $okLog = is_file($logFile) ? (string)file_get_contents($logFile) : '';
        $check('Tatbikat basarili durumda 0 kodu ile cikar ve OK log yazar',
            $okCode === 0 && str_contains($okLog, '[OK]') && str_contains($okLog, 'test'),
            'exit=' . var_export($okCode, true) . ' log=' . $okLog . ' out=' . $okOut);
    } finally {
        foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $item) {
            if (is_dir($item)) {
                foreach (glob($item . DIRECTORY_SEPARATOR . '*') ?: [] as $sub) {
                    @unlink($sub);
                }
                @rmdir($item);
            } else {
                @unlink($item);
            }
        }
        @rmdir($tmpDir);
    }
}

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($failures) {
    echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
