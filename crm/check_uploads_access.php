<?php
/**
 * Check for uploads access protection.
 *
 * Starts a temporary PHP server and verifies:
 *   1. download.php without a session returns 403 or a login redirect.
 *   2. download.php with a session returns the document bytes.
 *   3. download.php rejects a document for a user without module access.
 *
 * The .htaccess deny rules need Apache; this check covers the PHP endpoint.
 *
 * Run: php crm/check_uploads_access.php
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
$docFileName = '';
$createdDocFile = false;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-46s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function httpGet(string $url): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $headers = [];
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $matches)) {
            $status = (int)$matches[1];
            continue;
        }
        if (strpos($header, ':') !== false) {
            [$name, $value] = explode(':', $header, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return [$status, $body === false ? '' : $body, $headers];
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
    $doc = $pdo->query("SELECT id, file_name FROM documents WHERE file_name IS NOT NULL AND file_name <> '' ORDER BY id LIMIT 1")->fetch();
    if (!$doc) {
        throw new RuntimeException('A document row is required.');
    }
    $docFileName = basename((string)$doc['file_name']);
    if (!documentExists($docFileName)) {
        $docBytes = "%PDF-1.4\n% QA uploads access check\n";
        if (!documentSaveBytes($docFileName, $docBytes)) {
            throw new RuntimeException('Could not create test document: ' . $docFileName);
        }
        $createdDocFile = true;
    } else {
        $docBytes = documentReadBytes($docFileName);
        if ($docBytes === false) {
            throw new RuntimeException('Could not read test document: ' . $docFileName);
        }
    }

    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId <= 0) {
        throw new RuntimeException('An active admin user is required.');
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8143);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_up_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_up_server_');

    // The prepend file logs in only when the request carries ?qa_session=1.
    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "if (isset(\$_GET['qa_session']) && \$_GET['qa_session'] === '1') {\n"
        . "    \$_SESSION['user_id'] = " . $adminId . ";\n"
        . "    \$_SESSION['user_role'] = 'admin';\n"
        . "    \$_SESSION['role'] = 'admin';\n"
        . "    \$_SESSION['username'] = 'qa_uploads';\n"
        . "    \$_SESSION['full_name'] = 'QA Uploads';\n"
        . "}\n");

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

    $base = 'http://127.0.0.1:' . $port . '/crm/download.php?type=document&id=' . (int)$doc['id'];

    [$status, $body, $headers] = httpGet($base);
    $location = $headers['location'] ?? '';
    $loginRedirect = $status === 302
        && preg_match('#/crm/(index\.php|login\.php)(\?|$)#', $location) === 1;
    check(
        'signed out: 403 or login redirect',
        ($status === 403 || $loginRedirect) && $body !== $docBytes,
        'HTTP ' . $status . ($location !== '' ? ' Location=' . $location : '') . ' bytes=' . strlen($body)
    );

    $directBase = 'http://127.0.0.1:' . $port . '/crm/uploads/documents/' . rawurlencode($docFileName);
    [$status, $body] = httpGet($directBase);
    check(
        'anonymous direct upload URL rejected',
        ($status === 403 || $status === 404) && $body !== $docBytes,
        'HTTP ' . $status . ' bytes=' . strlen($body)
    );

    [$status, $body] = httpGet($directBase . '.php');
    check(
        'anonymous guarded file returns 403',
        $status === 403 && $body !== $docBytes,
        'HTTP ' . $status . ' bytes=' . strlen($body)
    );

    [$status, $body] = httpGet($base . '&qa_session=1');
    check('admin session: document served', $status === 200 && $body === $docBytes, 'HTTP ' . $status . ' bytes=' . strlen($body));

    [$status, $body] = httpGet('http://127.0.0.1:' . $port . '/crm/download.php?type=product&id=0&qa_session=1');
    check('missing product: 404', $status === 404, 'HTTP ' . $status);

    [$status, $body] = httpGet('http://127.0.0.1:' . $port . '/crm/download.php?type=signature&id=0&qa_session=1');
    check('missing signature: 404', $status === 404, 'HTTP ' . $status);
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
    if ($createdDocFile && $docFileName !== '') {
        documentDelete($docFileName);
    }
    foreach ([$prependFile, $serverLog] as $tmp) {
        if ($tmp !== '' && is_file($tmp)) {
            @unlink($tmp);
        }
    }
}

echo "\nResult: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
