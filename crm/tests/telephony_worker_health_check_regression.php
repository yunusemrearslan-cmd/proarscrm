<?php
/**
 * Proars CRM - Santral işçisi --health-check odaklı regresyon testi
 *
 * Kapsam:
 *  - kilit yok (çalışan worker yok)
 *  - sağlık kaydı yok, eski (bayat) ve ileri tarihli (saat kayması)
 *  - CRM_DB_NAME değişse bile health-check canlı proars_crm kullanır
 *  - kilit ve sağlık kaydı uygunken kilit veya sağlık kaydı uyarısı yok
 *  - aynı AMI/ARI kesintisi için tek uyarı satırı
 *
 * Kullanım: CRM_DB_NAME=proars_crm_qa_... php crm/tests/telephony_worker_health_check_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function whc_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function whc_run_worker(string $worker, array $args, string $outFile, ?string $dbName = null): array {
    @unlink($outFile);
    $env = getenv() ?: [];
    unset($env['CRM_HEALTH_CHECK_DB_NAME']);
    if ($dbName !== null) {
        $env['CRM_DB_NAME'] = $dbName;
    }
    $cmd = array_merge([PHP_BINARY, $worker], $args);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2), $env);
    if (!is_resource($proc)) {
        return [null, ''];
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 20.0;
    $exit = null;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $exit = (int)$st['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($exit === null) {
        proc_terminate($proc);
        proc_close($proc);
        $exit = 124;
    } else {
        proc_close($proc);
    }
    $out = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
    return [$exit, $out];
}

$worker = __DIR__ . '/../bin/telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_health_check_' . $suffix . '.lock';
$healthFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_health_check_' . $suffix . '.json';
$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_health_check_' . $suffix . '.log';
$args = ['--health-check', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
$lockFp = null;
$writeFreshHealth = static function (int $updatedTs = 0) use ($healthFile): void {
    $ts = $updatedTs > 0 ? $updatedTs : time();
    file_put_contents($healthFile, json_encode([
        'status' => 'healthy',
        'pid' => getmypid(),
        'interval_seconds' => 3,
        'issues' => [],
        'updated_at' => date('c', $ts),
        'updated_ts' => $ts,
    ]));
};

try {
    whc_check('Worker betiği bulunur', is_file($worker), $worker);

    // 1) Kilit yokken uyarı verilmeli.
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    whc_check('Kilit yokken sağlık kontrolü uyarı verir ve hata koduyla çıkar',
        $exit === 1
        && str_contains($out, 'Uyarı: Çağrı işçisi çalışmıyor (kilit boş).')
        && str_contains($out, 'Kod: lock_empty')
        && str_contains($out, 'Sonuç: sorun var'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 2) Kilit ve sağlık kaydı uygunken kilit/sağlık kaydı uyarısı olmamalı.
    $lockFp = @fopen($lockFile, 'c');
    $locked = is_resource($lockFp) && flock($lockFp, LOCK_EX | LOCK_NB);
    if ($locked) {
        ftruncate($lockFp, 0);
        fwrite($lockFp, (string)getmypid() . ' ' . date('c'));
        fflush($lockFp);
    }
    whc_check('Test süreci kilit dosyasını kilitledi', $locked);
    $writeFreshHealth();
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    whc_check('Kilit ve sağlık kaydı uygunken kilit veya sağlık kaydı uyarısı vermez',
        in_array($exit, [0, 1], true)
        && str_contains($out, 'Kilit: çalışıyor')
        && str_contains($out, 'Sağlık kaydı:')
        && str_contains($out, 'Veritabanı:')
        && str_contains($out, 'AMI/ARI:')
        && str_contains($out, 'Sonuç:')
        && !str_contains($out, 'Uyarı: Çağrı işçisi çalışmıyor (kilit boş).')
        && !str_contains($out, 'Kod: lock_empty')
        && !str_contains($out, 'Kod: health_record_missing')
        && !str_contains($out, 'Kod: health_record_stale')
        && !str_contains($out, 'Kod: health_record_future')
        && !str_contains($out, 'Kod: health_record_invalid'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 2b) Sağlık kaydı yokken uyarı verilmeli.
    if (is_file($healthFile)) { @unlink($healthFile); }
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    whc_check('Kilit dolu ama sağlık kaydı yokken uyarı verir',
        $exit === 1
        && str_contains($out, 'Uyarı: Sağlık kaydı bulunamadı')
        && str_contains($out, 'Kod: health_record_missing')
        && !str_contains($out, 'kilit boş')
        && str_contains($out, 'Sonuç: sorun var'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 2c) Bayat sağlık kaydı (eski zaman) uyarı vermeli.
    $writeFreshHealth(time() - 3600);
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    whc_check('Bayat sağlık kaydı uyarı verir',
        $exit === 1
        && str_contains($out, 'Uyarı: Sağlık kaydı güncel değil')
        && str_contains($out, 'Kod: health_record_stale')
        && str_contains($out, 'Sonuç: sorun var'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 2d) İleri tarihli sağlık kaydı (saat kayması) uyarı vermeli.
    $writeFreshHealth(time() + 3600);
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    whc_check('İleri tarihli sağlık kaydı saat kayması uyarısı verir',
        $exit === 1
        && str_contains($out, 'Uyarı: Sağlık kaydı ileri tarihli')
        && str_contains($out, 'Kod: health_record_future')
        && str_contains($out, 'Sonuç: sorun var'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 3) CRM_DB_NAME değişse bile health-check canlı proars_crm kullanır.
    $writeFreshHealth();
    $missingDb = 'proars_missing_' . $suffix;
    [$exit, $out] = whc_run_worker($worker, $args, $outFile, $missingDb);
    whc_check('Health-check CRM_DB_NAME degerini yok sayar ve proars_crm kullanir',
        in_array($exit, [0, 1], true)
        && str_contains($out, 'Veritabanı:')
        && !str_contains($out, $missingDb),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 4) Sağlık kaydındaki ve canlı kontroldeki aynı AMI/ARI kesintisi tek uyarı üretir.
    file_put_contents($healthFile, json_encode([
        'status' => 'warning',
        'pid' => getmypid(),
        'interval_seconds' => 3,
        'issues' => [[
            'code' => 'telephony',
            'message' => 'AMI/ARI erişimi başarısız: AMI bağlantısı kurulamadı (127.0.0.1:1). ARI olay bağlantısı kurulamadı (ws://127.0.0.1:1/ws).',
        ]],
        'updated_at' => date('c'),
        'updated_ts' => time(),
    ]));
    [$exit, $out] = whc_run_worker($worker, $args, $outFile);
    $telephonyWarningCount = substr_count($out, 'Uyarı: AMI/ARI erişimi başarısız:');
    whc_check('Aynı AMI/ARI kesintisi tek uyarı satırı üretir',
        $exit === 1
        && $telephonyWarningCount === 1
        && substr_count($out, 'Kod: telephony_unavailable') === 1
        && str_contains($out, 'AMI/ARI:')
        && str_contains($out, 'Sonuç: sorun var'),
        'exit=' . var_export($exit, true) . ' uyari=' . $telephonyWarningCount . ' out=' . $out);
} catch (Throwable $e) {
    whc_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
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
