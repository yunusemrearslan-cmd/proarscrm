<?php
/**
 * Proars CRM - auditLog CLI/Sistem işaretleyici regresyon testi
 *
 * CLI çağrısında user_agent alanına "CLI", HTTP bağlamı olmayan CLI dışı
 * çağrıda "Sistem" yazıldığını doğrular. Test verilerini temizler.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'audit.php';

$pass = 0;
$fail = 0;
$failures = [];
$check = static function (string $name, bool $condition, string $detail = '') use (&$pass, &$fail, &$failures): void {
    if ($condition) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$pdo = getDBConnection();
$fetchRow = static function (string $module, string $table, int $recordId) use ($pdo): ?array {
    $stmt = $pdo->prepare(
        'SELECT user_agent, ip_address FROM audit_log
         WHERE module_key = ? AND table_name = ? AND record_id = ? AND action = ?
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$module, $table, $recordId, 'create']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
};

// 1) CLI çağrısı: user_agent = CLI
$cliModule = 'qa.audit_cli';
$cliTable = 'qa_audit_cli_test';
$cliRecordId = 990001;
$pdo->beginTransaction();
try {
    auditLog($cliModule, $cliTable, $cliRecordId, 'create', null, null);
    $row = $fetchRow($cliModule, $cliTable, $cliRecordId);
    $check('CLI auditLog kaydında user_agent CLI olur', ($row['user_agent'] ?? null) === 'CLI', 'user_agent=' . var_export($row['user_agent'] ?? null, true));
    $check('CLI auditLog kaydında IP boş kalır', $row !== null && ($row['ip_address'] ?? null) === null, 'ip_address=' . var_export($row['ip_address'] ?? null, true));
} catch (Throwable $e) {
    $check('CLI auditLog testi hatasız çalışır', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// 2) HTTP bağlamı olmayan CLI dışı çağrı: user_agent = Sistem
$sysModule = 'qa.audit_system';
$sysTable = 'qa_audit_system_test';
$sysRecordId = 990002;
$router = tempnam(sys_get_temp_dir(), 'qa_audit_router_');
$serverLog = tempnam(sys_get_temp_dir(), 'qa_audit_server_');
$serverProc = null;

try {
    $routerCode = "<?php\n"
        . 'require ' . var_export(__DIR__ . '/../config/app.php', true) . ";\n"
        . "require INCLUDES_PATH . 'audit.php';\n"
        . "unset(\$_SERVER['HTTP_USER_AGENT'], \$_SERVER['REMOTE_ADDR']);\n"
        . "auditLog('{$sysModule}', '{$sysTable}', {$sysRecordId}, 'create');\n"
        . "echo 'OK';";
    file_put_contents($router, $routerCode);

    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = $sock ? (int)substr((string)strrchr((string)stream_socket_get_name($sock, false), ':'), 1) : 0;
    if ($sock) {
        fclose($sock);
    }

    if ($port > 0) {
        $serverProc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
            $pipes,
            dirname(__DIR__, 2)
        );
        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }
    }

    $body = false;
    for ($i = 0; $i < 30 && $serverProc; $i++) {
        usleep(100000);
        $ctx = stream_context_create(['http' => ['timeout' => 1]]);
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, $ctx);
        if ($body === 'OK') {
            break;
        }
    }
    $check('Sistem işaretleyici test isteği çalışır', $body === 'OK', 'yanıt=' . var_export($body, true));

    $row = $fetchRow($sysModule, $sysTable, $sysRecordId);
    $check('Bağlamı olmayan auditLog kaydında user_agent Sistem olur', ($row['user_agent'] ?? null) === 'Sistem', 'user_agent=' . var_export($row['user_agent'] ?? null, true));
    $check('Sistem auditLog kaydında IP boş kalır', $row !== null && ($row['ip_address'] ?? null) === null, 'ip_address=' . var_export($row['ip_address'] ?? null, true));
} catch (Throwable $e) {
    $check('Sistem auditLog testi hatasız çalışır', false, $e->getMessage());
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    @unlink($router);
    @unlink($serverLog);
    try {
        $pdo->prepare('DELETE FROM audit_log WHERE module_key = ? AND table_name = ? AND record_id = ?')
            ->execute([$sysModule, $sysTable, $sysRecordId]);
    } catch (Throwable $e) {
        // Temizlik hatası test sonucunu değiştirmez.
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız\n";
if ($failures) {
    echo "Başarısızlar:\n - " . implode("\n - ", $failures) . "\n";
}
exit($fail > 0 ? 1 : 0);
