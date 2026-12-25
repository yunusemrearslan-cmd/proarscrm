<?php
/**
 * Proars CRM - auditLog CLI/Sistem ve normal HTTP işaretleyici regresyon testi
 *
 * CLI çağrısında user_agent alanına "CLI", HTTP bağlamı olmayan CLI dışı
 * çağrıda "Sistem" yazıldığını; normal HTTP çağrısında ise kullanıcı ajanı
 * ve IP adresinin değişmeden kaydedildiğini doğrular. Test verilerini temizler.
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

function qa_audit_cli_row(PDO $pdo, string $module, string $table, int $recordId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT user_agent, ip_address, new_values FROM audit_log
         WHERE module_key = ? AND table_name = ? AND record_id = ? AND action = ?
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$module, $table, $recordId, 'create']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$cliModule = 'qa.audit_cli';
$cliTable = 'qa_audit_cli_test';
$cliRecordId = 900000 + random_int(1, 99999);
$cliMarker = 'audit-cli-' . $suffix;
$sysModule = 'qa.audit_system';
$sysTable = 'qa_audit_system_test';
$sysRecordId = 900000 + random_int(1, 99999);
$sysMarker = 'audit-system-' . $suffix;
$httpModule = 'qa.audit_http';
$httpTable = 'qa_audit_http_test';
$httpRecordId = 900000 + random_int(1, 99999);
$httpMarker = 'audit-http-' . $suffix;
$httpAgent = 'QaAuditBrowser/1.0';
$router = tempnam(sys_get_temp_dir(), 'qa_audit_router_');
$serverLog = tempnam(sys_get_temp_dir(), 'qa_audit_server_');
$serverProc = null;

try {
    // 1) CLI çağrısı: user_agent = CLI
    auditLog($cliModule, $cliTable, $cliRecordId, 'create', ['marker' => $cliMarker], null, null);
    $row = qa_audit_cli_row($pdo, $cliModule, $cliTable, $cliRecordId);
    qa_audit_cli_check('CLI auditLog kaydı oluşturur', $row !== null);
    qa_audit_cli_check(
        'CLI auditLog kaydının user_agent alanı CLI olur',
        ($row['user_agent'] ?? null) === 'CLI',
        'user_agent=' . var_export($row['user_agent'] ?? null, true)
    );
    qa_audit_cli_check(
        'CLI auditLog kaydında IP adresi boş kalır',
        array_key_exists('ip_address', $row ?? []) && $row['ip_address'] === null,
        'ip_address=' . var_export($row['ip_address'] ?? null, true)
    );
    qa_audit_cli_check(
        'CLI auditLog kaydı yeni değerleri korur',
        is_string($row['new_values'] ?? null) && str_contains($row['new_values'], $cliMarker)
    );

    // 2) HTTP bağlamı olmayan CLI dışı çağrı: Sistem; aynı istekte normal HTTP kaydı da yazılır.
    $routerCode = sprintf(
        <<<'PHP'
<?php
require %s;
require INCLUDES_PATH . 'audit.php';
$ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REMOTE_ADDR']);
auditLog(%s, %s, %d, 'create', ['marker' => %s]);
if ($ua !== null) { $_SERVER['HTTP_USER_AGENT'] = $ua; }
if ($ip !== null) { $_SERVER['REMOTE_ADDR'] = $ip; }
auditLog(%s, %s, %d, 'create', ['marker' => %s]);
echo 'OK';
PHP,
        var_export(__DIR__ . '/../config/app.php', true),
        var_export($sysModule, true),
        var_export($sysTable, true),
        $sysRecordId,
        var_export($sysMarker, true),
        var_export($httpModule, true),
        var_export($httpTable, true),
        $httpRecordId,
        var_export($httpMarker, true)
    );
    file_put_contents($router, $routerCode);

    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = $sock ? (int)substr((string)strrchr((string)stream_socket_get_name($sock, false), ':'), 1) : 0;
    if ($sock) {
        fclose($sock);
    }

    $body = false;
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
        for ($i = 0; $i < 30 && is_resource($serverProc); $i++) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(100000);
        }
        if ($i < 30 && is_resource($serverProc)) {
            $ctx = stream_context_create(['http' => [
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => "User-Agent: {$httpAgent}\r\n",
            ]]);
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, $ctx);
        }
    }
    qa_audit_cli_check('Sistem işaretleyici test isteği çalışır', $body === 'OK', 'yanıt=' . var_export($body, true));

    $row = qa_audit_cli_row($pdo, $sysModule, $sysTable, $sysRecordId);
    qa_audit_cli_check(
        'Bağlamı olmayan auditLog kaydının user_agent alanı Sistem olur',
        ($row['user_agent'] ?? null) === 'Sistem',
        'user_agent=' . var_export($row['user_agent'] ?? null, true)
    );
    qa_audit_cli_check(
        'Sistem auditLog kaydında IP adresi boş kalır',
        array_key_exists('ip_address', $row ?? []) && $row['ip_address'] === null,
        'ip_address=' . var_export($row['ip_address'] ?? null, true)
    );

    $httpRow = qa_audit_cli_row($pdo, $httpModule, $httpTable, $httpRecordId);
    qa_audit_cli_check(
        'Normal HTTP auditLog kaydı kullanıcı ajanını korur',
        ($httpRow['user_agent'] ?? null) === $httpAgent,
        'user_agent=' . var_export($httpRow['user_agent'] ?? null, true)
    );
    qa_audit_cli_check(
        'Normal HTTP auditLog kaydı istemci IP adresini korur',
        ($httpRow['ip_address'] ?? null) === '127.0.0.1',
        'ip_address=' . var_export($httpRow['ip_address'] ?? null, true)
    );
    qa_audit_cli_check(
        'Normal HTTP auditLog kaydı yeni değerleri korur',
        is_string($httpRow['new_values'] ?? null) && str_contains($httpRow['new_values'], $httpMarker)
    );
} catch (Throwable $e) {
    qa_audit_cli_check('Audit işaretleyici testi hatasız çalışır', false, $e->getMessage());
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    @unlink($router);
    @unlink($serverLog);
    try {
        $delete = $pdo->prepare('DELETE FROM audit_log WHERE module_key = ? AND table_name = ? AND record_id = ?');
        foreach ([[$cliModule, $cliTable, $cliRecordId], [$sysModule, $sysTable, $sysRecordId], [$httpModule, $httpTable, $httpRecordId]] as [$module, $table, $recordId]) {
            $delete->execute([$module, $table, $recordId]);
        }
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
