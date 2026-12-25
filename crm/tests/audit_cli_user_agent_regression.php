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

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_audit_cli_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));

// 1) CLI çağrısı: user_agent = CLI
$cliModule = 'qa.audit_cli';
$cliTable = 'qa_audit_cli_test';
$cliRecordId = 900000 + random_int(1, 99999);
$cliMarker = 'audit-cli-' . $suffix;
$ownTransaction = !$pdo->inTransaction();

if ($ownTransaction) {
    $pdo->beginTransaction();
}

try {
    auditLog($cliModule, $cliTable, $cliRecordId, 'create', ['marker' => $cliMarker], null, null);

    $stmt = $pdo->prepare(
        'SELECT user_agent, ip_address, new_values FROM audit_log
         WHERE module_key = ? AND table_name = ? AND record_id = ? AND action = ?
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$cliModule, $cliTable, $cliRecordId, 'create']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    qa_audit_cli_check('CLI auditLog kaydı oluşturur', is_array($row));
    qa_audit_cli_check(
        'CLI auditLog kaydının user_agent alanı CLI olur',
        is_array($row) && ($row['user_agent'] ?? null) === 'CLI',
        'user_agent=' . var_export($row['user_agent'] ?? null, true)
    );
    qa_audit_cli_check(
        'CLI auditLog kaydında IP adresi boş kalır',
        is_array($row) && ($row['ip_address'] ?? null) === null,
        'ip_address=' . var_export($row['ip_address'] ?? null, true)
    );
    qa_audit_cli_check(
        'CLI auditLog kaydı yeni değerleri korur',
        is_array($row) && is_string($row['new_values'] ?? null) && str_contains($row['new_values'], $cliMarker)
    );
} catch (Throwable $e) {
    qa_audit_cli_check('CLI auditLog testi hatasız çalışır', false, $e->getMessage());
} finally {
    if ($ownTransaction && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// 2) HTTP bağlamı olmayan CLI dışı çağrı: user_agent = Sistem
$sysModule = 'qa.audit_system';
$sysTable = 'qa_audit_system_test';
$sysRecordId = 900000 + random_int(1, 99999);
$sysMarker = 'audit-system-' . $suffix;
$router = tempnam(sys_get_temp_dir(), 'qa_audit_router_');
$serverLog = tempnam(sys_get_temp_dir(), 'qa_audit_server_');
$serverProc = null;

try {
    $routerCode = "<?php\n"
        . 'require ' . var_export(__DIR__ . '/../config/app.php', true) . ";\n"
        . "require INCLUDES_PATH . 'audit.php';\n"
        . "unset(\$_SERVER['HTTP_USER_AGENT'], \$_SERVER['REMOTE_ADDR']);\n"
        . 'auditLog(' . var_export($sysModule, true) . ', ' . var_export($sysTable, true) . ', ' . $sysRecordId . ", 'create', ['marker' => " . var_export($sysMarker, true) . "]);\n"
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
            dirname(__DIR__, 2),
            getenv() ?: []
        );
        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }
    }

    $body = false;
    for ($i = 0; $i < 30 && $serverProc; $i++) {
        usleep(100000);
        $ctx = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, $ctx);
        if ($body === 'OK') {
            break;
        }
    }
    qa_audit_cli_check('Sistem işaretleyici test isteği çalışır', $body === 'OK', 'yanıt=' . var_export($body, true));

    $stmt = $pdo->prepare(
        'SELECT user_agent, ip_address, new_values FROM audit_log
         WHERE module_key = ? AND table_name = ? AND record_id = ? AND action = ?
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$sysModule, $sysTable, $sysRecordId, 'create']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    qa_audit_cli_check(
        'Bağlamı olmayan auditLog kaydının user_agent alanı Sistem olur',
        is_array($row) && ($row['user_agent'] ?? null) === 'Sistem',
        'user_agent=' . var_export($row['user_agent'] ?? null, true)
    );
    qa_audit_cli_check(
        'Sistem auditLog kaydında IP adresi boş kalır',
        is_array($row) && ($row['ip_address'] ?? null) === null,
        'ip_address=' . var_export($row['ip_address'] ?? null, true)
    );
} catch (Throwable $e) {
    qa_audit_cli_check('Sistem auditLog testi hatasız çalışır', false, $e->getMessage());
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

echo "\n=== CLI/SİSTEM AUDIT USER_AGENT ÖZETİ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
echo 'Toplam: ' . ($results['pass'] + $results['fail']) . "\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);
