<?php
/**
 * End-to-end check for the activity form create and edit paths.
 *
 * Starts a temporary PHP server, posts a new activity to save.php, then edits
 * it and verifies the stored values. Temporary rows are removed at the end.
 *
 * Run: php crm/check_activity_form.php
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
$activityId = 0;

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
    $port = freePort(8210);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_activity_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_activity_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_activity';\n"
        . "\$_SESSION['full_name'] = 'QA Activity';\n"
        . "\$_SESSION['csrf_token'] = 'qa-activity-csrf';\n");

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
    $title = 'QA activity create ' . $suffix;
    $editedTitle = 'QA activity edited ' . $suffix;
    $url = 'http://127.0.0.1:' . $port . '/crm/modules/activities/save.php';

    [$status, $body] = httpPost($url, [
        'module' => 'activities',
        'action' => 'create',
        'id' => 0,
        'activity_type' => 'call',
        'title' => $title,
        'description' => 'QA create description',
        'status' => 'pending',
        'due_date' => date('Y-m-d'),
        'notes' => 'QA create notes',
        'csrf_token' => 'qa-activity-csrf',
    ]);

    $stmt = $pdo->prepare('SELECT * FROM activities WHERE title = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$title]);
    $activity = $stmt->fetch();
    if (!$activity) {
        throw new RuntimeException('Activity was not created: HTTP ' . $status . ' ' . trim(substr(strip_tags($body), 0, 160)));
    }
    $activityId = (int)$activity['id'];

    check('create response redirects', $status === 302, 'HTTP ' . $status);
    check(
        'activity created with number and fields',
        $activity['activity_no'] !== ''
            && $activity['title'] === $title
            && $activity['status'] === 'pending'
            && $activity['description'] === 'QA create description',
        'id=' . $activityId . ' no=' . $activity['activity_no']
    );

    [$status, $body] = httpPost($url, [
        'module' => 'activities',
        'action' => 'edit',
        'id' => $activityId,
        'activity_type' => 'meeting',
        'title' => $editedTitle,
        'description' => 'QA edited description',
        'status' => 'completed',
        'due_date' => date('Y-m-d', strtotime('+1 day')),
        'notes' => 'QA edited notes',
        'csrf_token' => 'qa-activity-csrf',
    ]);

    $stmt = $pdo->prepare('SELECT * FROM activities WHERE id = ?');
    $stmt->execute([$activityId]);
    $edited = $stmt->fetch();

    check('edit response redirects', $status === 302, 'HTTP ' . $status);
    check(
        'activity edited',
        $edited
            && $edited['title'] === $editedTitle
            && $edited['activity_type'] === 'meeting'
            && $edited['status'] === 'completed'
            && $edited['description'] === 'QA edited description',
        $edited ? 'title=' . $edited['title'] . ' status=' . $edited['status'] : 'missing'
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
    if ($activityId > 0) {
        $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$activityId]);
        echo "Cleanup: temporary activity row removed\n";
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
