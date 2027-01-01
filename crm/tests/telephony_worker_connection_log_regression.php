<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral işçisi bağlantı hatası log regresyon testi
 *
 * Santral AMI/ARI bağlantısı kurulamayınca worker log'a hata yazar ve aynı
 * hatayı kısa aralıkta tekrar basmaz. Bağlantı hata metni değişince yeni satır yazar.
 * Kullanım: php crm/tests/telephony_worker_connection_log_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$pass = 0; $fail = 0; $failures = [];
function wc_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$worker = __DIR__ . '/../bin/telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_err_' . $suffix . '.lock';
$healthFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_err_' . $suffix . '.json';
$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_err_' . $suffix . '.log';
$savedSettings = [];
$settingKeys = [
    'telephony_provider' => 'asterisk',
    'telephony_enabled' => '1',
    'telephony_ami_host' => '127.0.0.1',
    'telephony_ami_port' => '1',
    'telephony_ari_url' => '',
    'telephony_ws_url' => 'ws://127.0.0.1:1/ws',
];
$proc = null;

try {
    $sel = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
    $upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group, updated_at) VALUES (?, ?, 'telephony', NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = 'telephony'");
    foreach ($settingKeys as $key => $value) {
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $savedSettings[$key] = $row !== false ? $row : null;
        $upsert->execute([$key, $value]);
    }

    wc_check('Worker betiği bulunur', is_file($worker), $worker);

    $cmd = [PHP_BINARY, $worker, '--interval=1', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'a'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
    $started = is_resource($proc);
    if ($started) {
        fclose($pipes[0]);
        $pipes = [];
    }
    wc_check('Worker süreci başlatılabildi', $started);

    $out = '';
    $seenError = false;
    if ($started) {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $outFile);
            $out = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
            if (str_contains($out, 'Santral bağlantı hatası')) {
                $seenError = true;
                break;
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                break;
            }
            usleep(100000);
        }
    }
    wc_check('Bağlantı kurulamayınca worker log\'a hata yazar',
        $seenError
        && str_contains($out, 'Santral bağlantı hatası: AMI bağlantısı kurulamadı (127.0.0.1:1)')
        && str_contains($out, 'ARI olay bağlantısı kurulamadı (ws://127.0.0.1:1/ws)'),
        'out=' . $out);

    if ($seenError) {
        $firstCount = substr_count($out, 'Santral bağlantı hatası');
        usleep(3500000);
        clearstatcache(true, $outFile);
        $outLater = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
        $laterCount = substr_count($outLater, 'Santral bağlantı hatası');
        wc_check('Aynı bağlantı hatası 3 saniyelik aralıkta tekrar yazılmaz',
            $firstCount === 1 && $laterCount === 1,
            'ilk=' . $firstCount . ' sonra=' . $laterCount . ' out=' . $outLater);

        $upsert->execute(['telephony_ami_port', '2']);
        $upsert->execute(['telephony_ws_url', 'ws://127.0.0.1:2/ws']);
        $outChanged = '';
        $seenChanged = false;
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $outFile);
            $outChanged = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
            if (str_contains($outChanged, 'Santral bağlantı hatası: AMI bağlantısı kurulamadı (127.0.0.1:2)')
                && str_contains($outChanged, 'ARI olay bağlantısı kurulamadı (ws://127.0.0.1:2/ws)')) {
                $seenChanged = true;
                break;
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                break;
            }
            usleep(100000);
        }
        $changedCount = substr_count($outChanged, 'Santral bağlantı hatası');
        wc_check('AMI/ARI bağlantı hatası metni değişince worker yeni log satırı yazar',
            $seenChanged && $changedCount === 2
            && substr_count($outChanged, 'AMI bağlantısı kurulamadı (127.0.0.1:1)') === 1
            && substr_count($outChanged, 'AMI bağlantısı kurulamadı (127.0.0.1:2)') === 1,
            'satir=' . $changedCount . ' out=' . $outChanged);

        if ($seenChanged) {
            usleep(3500000);
            clearstatcache(true, $outFile);
            $outChangedLater = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
            $changedLaterCount = substr_count($outChangedLater, 'Santral bağlantı hatası');
            wc_check('Değişen bağlantı hatası 3 saniyelik aralıkta tekrar yazılmaz',
                $changedLaterCount === 2,
                'ilk=' . $changedCount . ' sonra=' . $changedLaterCount . ' out=' . $outChangedLater);
        }
    }
} catch (Throwable $e) {
    wc_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        $st = proc_get_status($proc);
        if ($st['running']) {
            proc_terminate($proc);
        }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
            usleep(50000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
    }
    $restoreOk = false;
    try {
        $upd = $pdo->prepare('UPDATE settings SET setting_value = ?, setting_group = ? WHERE setting_key = ?');
        $del = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        foreach ($savedSettings as $key => $row) {
            if (is_array($row)) {
                $upd->execute([(string)($row['setting_value'] ?? ''), (string)($row['setting_group'] ?? 'general'), $key]);
            } else {
                $del->execute([$key]);
            }
        }
        $restoreOk = true;
        $check = $pdo->prepare('SELECT setting_value, setting_group FROM settings WHERE setting_key = ?');
        foreach ($savedSettings as $key => $row) {
            $check->execute([$key]);
            $now = $check->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if (!is_array($now) || (string)($now['setting_value'] ?? '') !== (string)($row['setting_value'] ?? '')
                    || (string)($now['setting_group'] ?? '') !== (string)($row['setting_group'] ?? '')) {
                    $restoreOk = false;
                }
            } elseif ($now !== false) {
                $restoreOk = false;
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ayar geri yükleme hatası: ' . $e->getMessage() . "\n");
    }
    wc_check('Ayarlar test öncesi haline geri yüklendi', $restoreOk);
    if (is_file($lockFile)) { @unlink($lockFile); }
    if (is_file($healthFile)) { @unlink($healthFile); }
    if (is_file($outFile)) { @unlink($outFile); }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);
