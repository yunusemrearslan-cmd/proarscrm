<?php
/**
 * End-to-end check for contract deletion audit retention.
 *
 * Starts a temporary PHP server, creates a temporary contract and audit rows,
 * posts a delete through modules/contracts/save.php, and verifies the contract
 * is gone while the audit rows remain. Temporary rows are removed at the end.
 *
 * Run: php crm/check_contract_delete_audit.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$passed = 0;
$failed = 0;
$server = null;
$serverPipes = [];
$prependFile = '';
$serverLog = '';
$contractId = 0;
$auditIds = [];

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-48s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function httpPost(string $url, array $data): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($data),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $matches)) {
            $status = (int)$matches[1];
        }
    }

    return [$status, $body === false ? '' : $body];
}

function freePort(int $start): int
{
    for ($port = $start; $port < $start + 20; $port++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket === false) {
            return $port;
        }
        fclose($socket);
    }
    throw new RuntimeException('No free local port found.');
}

try {
    $customerId = (int)$pdo->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($customerId <= 0 || $adminId <= 0) {
        throw new RuntimeException('A customer and an active admin user are required.');
    }

    $suffix = date('His') . bin2hex(random_bytes(3));
    $contractNo = 'QA-SZL-' . $suffix;
    $pdo->prepare(
        "INSERT INTO contracts (contract_no, customer_id, title, contract_type, start_date, end_date, renewal_months, amount, currency, auto_renew, status, notes, created_by)
         VALUES (?, ?, 'QA delete audit contract', 'hizmet', ?, ?, 12, 100.00, 'TRY', 0, 'cancelled', 'qa delete audit', ?)"
    )->execute([$contractNo, $customerId, date('Y-m-d'), date('Y-m-d', strtotime('+1 year')), $adminId]);
    $contractId = (int)$pdo->lastInsertId();

    $auditStmt = $pdo->prepare(
        "INSERT INTO audit_log (user_id, module_key, table_name, record_id, action, new_values)
         VALUES (?, 'contracts', 'contracts', ?, ?, ?)"
    );
    foreach ([
        ['contract_renew', json_encode(['qa' => $suffix, 'step' => 'renew'])],
        ['contract_create', json_encode(['qa' => $suffix, 'step' => 'create'])],
    ] as [$action, $values]) {
        $auditStmt->execute([$adminId, $contractId, $action, $values]);
        $auditIds[] = (int)$pdo->lastInsertId();
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8200);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_contract_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_contract_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_contract';\n"
        . "\$_SESSION['full_name'] = 'QA Contract Delete';\n"
        . "\$_SESSION['csrf_token'] = 'qa-contract-csrf';\n");

    $command = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if ($ini !== false && $ini !== '') {
        $command[] = '-c';
        $command[] = $ini;
    }
    $command = array_merge($command, [
        '-d', 'auto_prepend_file=' . $prependFile,
        '-S', '127.0.0.1:' . $port,
        '-t', $root,
    ]);

    $server = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $serverLog, 'a'],
        2 => ['file', $serverLog, 'a'],
    ], $serverPipes);

    if (!is_resource($server)) {
        throw new RuntimeException('Temporary PHP server could not start.');
    }
    fclose($serverPipes[0]);

    $ready = false;
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('Temporary PHP server did not start: ' . trim((string)@file_get_contents($serverLog)));
    }

    [$status, $body] = httpPost(
        'http://127.0.0.1:' . $port . '/crm/modules/contracts/save.php',
        [
            'action' => 'delete',
            'id' => $contractId,
            'csrf_token' => 'qa-contract-csrf',
        ]
    );

    check('delete response redirects', $status === 302, 'HTTP ' . $status . ' bytes=' . strlen($body));

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM contracts WHERE id = ?');
    $stmt->execute([$contractId]);
    check('contract row deleted', (int)$stmt->fetchColumn() === 0);

    $placeholders = implode(',', array_fill(0, count($auditIds), '?'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE id IN ($placeholders) AND table_name = 'contracts' AND record_id = ?");
    $stmt->execute(array_merge($auditIds, [$contractId]));
    check('contract audit rows preserved', (int)$stmt->fetchColumn() === count($auditIds), 'expected=' . count($auditIds));
} catch (Throwable $e) {
    check('check setup', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($server);
    }
    if ($auditIds) {
        $placeholders = implode(',', array_fill(0, count($auditIds), '?'));
        $pdo->prepare("DELETE FROM audit_log WHERE id IN ($placeholders)")->execute($auditIds);
        echo "Cleanup: temporary audit rows removed\n";
    }
    if ($contractId > 0) {
        $pdo->prepare('DELETE FROM contracts WHERE id = ?')->execute([$contractId]);
        echo "Cleanup: temporary contract row removed\n";
    }
    if ($prependFile !== '') {
        @unlink($prependFile);
    }
    if ($serverLog !== '') {
        @unlink($serverLog);
    }
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
