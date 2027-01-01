<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral işçisi veritabanı kopma/yeniden bağlanma regresyon testi
 *
 * QA veritabanında worker'ı --offline --interval=1 ile başlatır. Worker'ın MySQL
 * bağlantısı başka bir bağlantıdan KILL edilir. Worker bir kez koptuğunu loglar,
 * bir kez yeniden bağlanır, aynı hatayı tekrarlamaz ve sağlık kaydını güncellemeye
 * devam eder.
 *
 * Kullanım: php crm/tests/run_regression.php telephony_worker_db_reconnect
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function wdr_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$worker = __DIR__ . '/../bin/telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_db_reconnect_' . $suffix . '.lock';
$healthFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_db_reconnect_' . $suffix . '.json';
$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_db_reconnect_' . $suffix . '.log';
$proc = null;

$readHealth = static function () use ($healthFile): ?array {
    clearstatcache(true, $healthFile);
    if (!is_file($healthFile)) { return null; }
    $data = json_decode((string)@file_get_contents($healthFile), true);
    return is_array($data) ? $data : null;
};
$readLog = static function () use ($outFile): string {
    clearstatcache(true, $outFile);
    return is_file($outFile) ? (string)@file_get_contents($outFile) : '';
};

try {
    wdr_check('Worker betiği bulunur', is_file($worker), $worker);

    $cmd = [PHP_BINARY, $worker, '--interval=1', '--offline', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'a'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
    $started = is_resource($proc);
    if ($started) {
        fclose($pipes[0]);
        $pipes = [];
    }
    wdr_check('Worker süreci başlatılabildi', $started);

    $firstHealth = null;
    $deadline = microtime(true) + 12.0;
    if ($started) {
        while (microtime(true) < $deadline) {
            $h = $readHealth();
            if (is_array($h) && !empty($h['database']['ok']) && !empty($h['database']['connection_id'])) {
                $firstHealth = $h;
                break;
            }
            usleep(100000);
        }
    }
    $firstConnId = (int)($firstHealth['database']['connection_id'] ?? 0);
    wdr_check('Worker ilk veritabanı bağlantısını sağlık kaydına yazdı', $firstConnId > 0,
        'health=' . json_encode($firstHealth));

    $killed = false;
    $killError = '';
    if ($firstConnId > 0) {
        try {
            // Test sürecinin kendi bağlantısından worker bağlantısını sonlandır.
            $killer = getDBConnection(true);
            $killerConnId = (int)$killer->query('SELECT CONNECTION_ID()')->fetchColumn();
            if ($killerConnId === $firstConnId) {
                $killError = 'Worker ile test aynı bağlantı kimliğini bildirdi.';
            } else {
                $killer->exec('KILL ' . $firstConnId);
                $killed = true;
            }
        } catch (Throwable $e) {
            $killError = $e->getMessage();
        }
    }
    wdr_check('Worker veritabanı bağlantısı sonlandırıldı', $killed, $killError);

    $reconnected = false;
    $deadline = microtime(true) + 12.0;
    if ($killed) {
        while (microtime(true) < $deadline) {
            $logText = $readLog();
            if (str_contains($logText, 'Veritabanı bağlantısı koptu:') && substr_count($logText, 'Veritabanı bağlantısı kuruldu.') >= 2) {
                $reconnected = true;
                break;
            }
            usleep(100000);
        }
    }
    wdr_check('Worker kopmayı fark edip yeniden bağlandı', $reconnected, 'log=' . $readLog());

    // Yeniden bağlandıktan sonra en az iki tur bekle; tekrar log ve yeni bağlantı kimliği kontrol edilir.
    usleep(2500000);
    $secondHealth = $readHealth();
    $secondConnId = (int)($secondHealth['database']['connection_id'] ?? 0);
    $logText = $readLog();
    $running = is_resource($proc) && proc_get_status($proc)['running'];

    wdr_check('Worker yeniden bağlandıktan sonra çalışmaya devam eder',
        $running && is_array($secondHealth) && !empty($secondHealth['database']['ok']) && $secondConnId > 0 && $secondConnId !== $firstConnId,
        'running=' . var_export($running, true) . ' first=' . $firstConnId . ' second=' . $secondConnId . ' health=' . json_encode($secondHealth));
    wdr_check('Kopma logu yalnız bir kez yazılır ve tekrar etmez',
        substr_count($logText, 'Veritabanı bağlantısı koptu:') === 1,
        'kopma=' . substr_count($logText, 'Veritabanı bağlantısı koptu:') . ' log=' . $logText);
    wdr_check('Yeniden bağlanma sonrası bağlantı kurulamadı hatası yok',
        !str_contains($logText, 'Veritabanı bağlantısı kurulamadı:'),
        'log=' . $logText);
    wdr_check('Worker logu MySQL server has gone away satırını en fazla bir kez taşır',
        substr_count(strtolower($logText), 'mysql server has gone away') <= 1,
        'adet=' . substr_count(strtolower($logText), 'mysql server has gone away'));
} catch (Throwable $e) {
    wdr_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        $st = proc_get_status($proc);
        if ($st['running']) { proc_terminate($proc); }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
            usleep(50000);
        }
        if (proc_get_status($proc)['running']) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    foreach ([$lockFile, $healthFile, $outFile] as $file) {
        if (is_file($file)) { @unlink($file); }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
