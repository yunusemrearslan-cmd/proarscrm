<?php
/**
 * Check that maintenance scripts refuse web requests.
 *
 * Starts a temporary PHP web server without a session and requests every
 * maintenance script. Each request must return HTTP 403 and must not run the
 * script. The .htaccess deny rules are verified separately with Apache.
 *
 * Run: php crm/check_maintenance_cli_only.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

$passed = 0;
$failed = 0;
$server = null;
$serverPipes = [];
$serverLog = '';

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-48s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function httpGet(string $url): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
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
    $root = dirname(__DIR__, 2);
    $port = freePort(8190);
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_cli_server_');

    $command = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if ($ini !== false && $ini !== '') {
        $command[] = '-c';
        $command[] = $ini;
    }
    $command = array_merge($command, [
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

    foreach (['tools', 'sql', 'tmp', 'vendor'] as $dir) {
        $htaccess = $root . '/crm/' . $dir . '/.htaccess';
        $rules = is_file($htaccess) ? (string)file_get_contents($htaccess) : '';
        check(
            'htaccess denies /crm/' . $dir,
            str_contains($rules, 'Require all denied') || str_contains($rules, 'Deny from all'),
            is_file($htaccess) ? 'file present' : 'missing'
        );
    }

    $scripts = [];
    foreach (['tools', 'sql'] as $dir) {
        foreach (glob($root . '/crm/' . $dir . '/*.php') ?: [] as $file) {
            $scripts[] = '/crm/' . $dir . '/' . basename($file);
        }
    }
    $scripts = array_merge($scripts, [
        '/crm/tmp/',
        '/crm/vendor/',
        '/crm/vendor/autoload.php',
        '/crm/vendor/phpmailer/phpmailer/get_oauth_token.php',
    ]);
    sort($scripts);
    if (empty($scripts)) {
        throw new RuntimeException('No maintenance scripts found.');
    }

    foreach ($scripts as $script) {
        [$status, $body] = httpGet('http://127.0.0.1:' . $port . $script);
        $isVendor = str_starts_with($script, '/crm/vendor/');
        check(
            'web request refused: ' . $script,
            $status === 403 && ($isVendor || strpos($body, 'command line') !== false),
            'HTTP ' . $status . ' bytes=' . strlen($body)
        );
    }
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
    if ($serverLog !== '' && is_file($serverLog)) {
        @unlink($serverLog);
    }
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
