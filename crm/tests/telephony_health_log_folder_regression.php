<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral saglik betigi log klasoru SYSTEM profilinde regresyon testi
 *
 * telephony_health_check.ps1 SYSTEM hesabi altinda calisirken log klasorunu
 * gorunur kullanici profilindeki logs klasorune (C:\Users\<ad>\logs)
 * cozumlemelidir; gizli sistem profilini kullanmamalidir.
 *
 * Kullanim: php crm/tests/telephony_health_log_folder_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); echo "CLI only\n"; exit(1); }

$pass = 0; $fail = 0; $failures = [];
function thlf_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

if (PHP_OS_FAMILY !== 'Windows') {
    echo "[SKIP] Yalniz Windows.\n"; echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n"; exit(0);
}

$repoRoot = dirname(__DIR__, 2);
$healthScript = $repoRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'health' . DIRECTORY_SEPARATOR . 'telephony_health_check.ps1';
$commonLog = $repoRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'common' . DIRECTORY_SEPARATOR . 'log.ps1';
$visibleLogs = dirname($repoRoot, 2) . DIRECTORY_SEPARATOR . 'logs';

// 1) Statik koruma: betik paylasilan cozumleyiciyi kullanmali.
$src = is_file($healthScript) ? (string)file_get_contents($healthScript) : '';
thlf_check('Saglik betigi Get-ProarsLogDir paylasilan cozumleyiciyi kullanir',
    strpos($src, 'Get-ProarsLogDir') !== false,
    'telephony_health_check.ps1 Get-ProarsLogDir cagrisi icermiyor');

// 2) Calisma zamani: SYSTEM profili altinda cozumleme gorunur profil logs klasorunu verir.
$snippet = <<<PS
. "{$commonLog}"
\$logDir = Get-ProarsLogDir -RepoRoot \$env:REPO_ROOT
Write-Output \$logDir
PS;
function thlf_run(array $env): string {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'thlf_' . bin2hex(random_bytes(4)) . '.ps1';
    file_put_contents($tmp, $GLOBALS['snippet']);
    $cmd = ['powershell.exe', '-NoLogo', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $tmp];
    $base = getenv() ?: [];
    $proc = proc_open($cmd, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, null, array_merge($base, $env));
    if (!is_resource($proc)) { @unlink($tmp); return ''; }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc); @unlink($tmp);
    return trim((string)$out);
}
$res = thlf_run(['REPO_ROOT' => $repoRoot, 'USERPROFILE' => 'C:\\Windows\\System32\\config\\systemprofile', 'PROARS_LOG_DIR' => '', 'PROARS_USER_HOME' => '']);
thlf_check('SYSTEM profilinde saglik betigi log klasoru gorunur profile cozulur',
    strcasecmp($res, $visibleLogs) === 0,
    'beklenen=' . $visibleLogs . ' alinan=' . $res);

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) { echo 'Basarisiz: ' . implode(', ', $failures) . "\n"; exit(1); }
exit(0);
