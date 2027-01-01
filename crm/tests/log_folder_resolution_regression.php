<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - SYSTEM log klasoru cozumleme regresyon testi
 *
 * Kapsam:
 *  - Repo kullanici profili altindaysa (C:\Users\<ad>\Documents\Proars CRM)
 *    varsayilan log klasoru gorunur profilin logs klasorudur (C:\Users\<ad>\logs)
 *  - SYSTEM hesabinda USERPROFILE sistem profiline isaret etse bile gorunur profil kullanilir
 *  - PROARS_LOG_DIR ve PROARS_USER_HOME ortam degiskenleri onceliklidir
 *
 * Ortak cozumleme tools/common/log.ps1 icindeki Get-ProarsLogDir fonksiyonundadir.
 *
 * Kullanim: php crm/tests/log_folder_resolution_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0; $fail = 0; $failures = [];
function lfr_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$isWindows = PHP_OS_FAMILY === 'Windows';
if (!$isWindows) {
    echo "[SKIP] PowerShell log klasoru cozumlemesi yalniz Windows'ta calisir.\n";
    echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
    exit($fail > 0 ? 1 : 0);
}

$repoRoot = dirname(__DIR__, 2);
$profileCandidate = dirname($repoRoot, 2);
$visibleLogs = $profileCandidate . DIRECTORY_SEPARATOR . 'logs';
$commonLog = $repoRoot . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'common' . DIRECTORY_SEPARATOR . 'log.ps1';

$resolutionSnippet = <<<PS
. "{$commonLog}"
\$logDir = Get-ProarsLogDir -RepoRoot \$env:REPO_ROOT
Write-Output \$logDir
PS;

function lfr_run(array $env): string {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lfr_' . bin2hex(random_bytes(4)) . '.ps1';
    file_put_contents($tmp, $GLOBALS['resolutionSnippet']);
    $cmd = ['powershell.exe', '-NoLogo', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $tmp];
    $base = getenv() ?: [];
    $merged = array_merge($base, $env);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $merged);
    if (!is_resource($proc)) { @unlink($tmp); return ''; }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($tmp);
    return trim((string)$out);
}

// 1) Varsayilan: gorunur profil logs klasoru.
$env1 = ['REPO_ROOT' => $repoRoot, 'PROARS_LOG_DIR' => '', 'PROARS_USER_HOME' => '', 'USERPROFILE' => ''];
$res1 = lfr_run($env1);
lfr_check('Varsayilan cozumleme gorunur profil logs klasorunu verir',
    strcasecmp($res1, $visibleLogs) === 0,
    'beklenen=' . $visibleLogs . ' alinan=' . $res1);

// 2) SYSTEM USERPROFILE: gorunur profil yine kullanilir.
$env2 = ['REPO_ROOT' => $repoRoot, 'USERPROFILE' => 'C:\\Windows\\System32\\config\\systemprofile', 'PROARS_LOG_DIR' => '', 'PROARS_USER_HOME' => ''];
$res2 = lfr_run($env2);
lfr_check('SYSTEM USERPROFILE durumunda gorunur profil logs klasoru kullanilir',
    strcasecmp($res2, $visibleLogs) === 0,
    'beklenen=' . $visibleLogs . ' alinan=' . $res2);

// 3) PROARS_LOG_DIR onceliklidir.
$overrideDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_lfr_override';
$env3 = ['REPO_ROOT' => $repoRoot, 'PROARS_LOG_DIR' => $overrideDir, 'PROARS_USER_HOME' => ''];
$res3 = lfr_run($env3);
lfr_check('PROARS_LOG_DIR ortam degiskeni onceliklidir',
    strcasecmp($res3, $overrideDir) === 0,
    'beklenen=' . $overrideDir . ' alinan=' . $res3);

// 4) PROARS_USER_HOME onceliklidir.
$homeOverride = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_lfr_home';
$env4 = ['REPO_ROOT' => $repoRoot, 'PROARS_USER_HOME' => $homeOverride, 'PROARS_LOG_DIR' => ''];
$res4 = lfr_run($env4);
lfr_check('PROARS_USER_HOME ortam degiskeni onceliklidir',
    strcasecmp($res4, $homeOverride . DIRECTORY_SEPARATOR . 'logs') === 0,
    'beklenen=' . $homeOverride . '\\logs' . ' alinan=' . $res4);

echo "\nSonuc: {$pass} gecti, {$fail} basarisiz.\n";
if ($fail > 0) {
    echo 'Basarisiz: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
