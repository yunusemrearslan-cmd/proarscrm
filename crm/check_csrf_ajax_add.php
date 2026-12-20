<?php
/**
 * Check CSRF protection on the legacy AJAX product endpoint.
 *
 * Starts a temporary PHP server and verifies:
 *   1. A POST without a CSRF token is rejected with HTTP 403.
 *   2. A POST with the session token creates the product.
 *
 * The temporary product is removed at the end.
 *
 * Run: php crm/check_csrf_ajax_add.php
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
$productId = 0;
$productId2 = 0;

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
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId <= 0) {
        throw new RuntimeException('An active admin user is required.');
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8220);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_csrf_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_csrf_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_csrf';\n"
        . "\$_SESSION['full_name'] = 'QA CSRF';\n"
        . "\$_SESSION['csrf_token'] = 'qa-csrf-token';\n");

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

    $suffix = date('His') . bin2hex(random_bytes(2));
    $stockCode = 'QA-CSRF-' . $suffix;
    $url = 'http://127.0.0.1:' . $port . '/crm/ajax_add.php';

    [$status, $body] = httpPost($url, [
        'stock_code' => $stockCode,
        'name' => 'QA CSRF product',
        'unit_price' => 10,
        'currency' => 'TRY',
    ]);
    check('missing token rejected', $status === 403, 'HTTP ' . $status . ' bytes=' . strlen($body));

    $stmt = $pdo->prepare('SELECT id FROM products WHERE stock_code = ?');
    $stmt->execute([$stockCode]);
    check('missing token created no product', !$stmt->fetchColumn());

    [$status, $body] = httpPost($url, [
        'stock_code' => $stockCode,
        'name' => 'QA CSRF product',
        'unit_price' => 10,
        'currency' => 'TRY',
        'csrf_token' => 'qa-csrf-token',
    ]);
    $stmt->execute([$stockCode]);
    $productId = (int)$stmt->fetchColumn();

    check(
        'valid token creates product',
        $status === 200 && $productId > 0,
        'HTTP ' . $status . ' product_id=' . $productId
    );

    $stockCode2 = 'QA-CSRF-2-' . $suffix;
    [$status, $body] = httpPost($url, [
        'stock_code' => $stockCode2,
        'name' => 'QA CSRF product 2',
        'unit_price' => 10,
        'currency' => 'TRY',
        'csrf_token' => 'qa-csrf-token',
    ]);
    $stmt->execute([$stockCode2]);
    $productId2 = (int)$stmt->fetchColumn();

    check(
        'same token works for second AJAX add',
        $status === 200 && $productId2 > 0,
        'HTTP ' . $status . ' product_id=' . $productId2
    );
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
    if ($productId > 0 || $productId2 > 0) {
        $pdo->prepare('DELETE FROM products WHERE id IN (?, ?)')->execute([$productId, $productId2]);
        echo "Cleanup: temporary product rows removed\n";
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
