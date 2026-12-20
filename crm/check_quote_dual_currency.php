<?php
/**
 * End-to-end check for the dual-currency quote save flow.
 *
 * Starts a temporary PHP server, posts four quotes through the real
 * modules/quotes/save.php handler, and checks the stored normalization:
 *   1. Valid second currency + rate: both are kept.
 *   2. Rate 0: second currency is kept and a positive rate is stored.
 *   3. Empty rate: second currency is kept and a positive rate is stored.
 *   4. Second currency equals the main currency: second currency is cleared,
 *      rate becomes 1 and show_dual becomes 0.
 *
 * Test quotes are removed at the end.
 *
 * Run: php crm/check_quote_dual_currency.php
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
$createdQuoteIds = [];
$server = null;
$serverPipes = [];
$prependFile = '';
$serverLog = '';

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-46s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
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

    $root = dirname(__DIR__, 2);
    $port = freePort(8123);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_qd_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_qd_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_dual';\n"
        . "\$_SESSION['full_name'] = 'QA Dual Currency';\n"
        . "\$_SESSION['csrf_token'] = 'qa-dual-csrf';\n");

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

    $saveUrl = 'http://127.0.0.1:' . $port . '/crm/modules/quotes/save.php';
    $suffix = date('His') . bin2hex(random_bytes(2));
    $cases = [
        'valid' => [
            'second' => 'USD',
            'rate' => '35.5',
            'rate_date' => '2026-12-14',
            'check' => static function (array $row): bool {
                return $row['second_currency'] === 'USD'
                    && abs((float)$row['exchange_rate'] - 35.5) < 0.000001
                    && (int)$row['show_dual'] === 1
                    && $row['rate_source'] === 'manual'
                    && $row['rate_date'] === '2026-12-14';
            },
        ],
        'zero' => [
            'second' => 'USD',
            'rate' => '0',
            'rate_date' => '2020-01-01',
            'check' => static function (array $row): bool {
                return $row['second_currency'] === 'USD'
                    && (float)$row['exchange_rate'] > 0
                    && (int)$row['show_dual'] === 1
                    && $row['rate_source'] === 'tcmb'
                    && $row['rate_date'] === date('Y-m-d');
            },
        ],
        'empty' => [
            'second' => 'USD',
            'rate' => '',
            'rate_date' => '2020-01-01',
            'check' => static function (array $row): bool {
                return $row['second_currency'] === 'USD'
                    && (float)$row['exchange_rate'] > 0
                    && (int)$row['show_dual'] === 1
                    && $row['rate_source'] === 'tcmb'
                    && $row['rate_date'] === date('Y-m-d');
            },
        ],
        'same' => [
            'second' => 'TRY',
            'rate' => '35.5',
            'rate_date' => '2026-12-14',
            'check' => static function (array $row): bool {
                return $row['second_currency'] === null
                    && abs((float)$row['exchange_rate'] - 1.0) < 0.000001
                    && (int)$row['show_dual'] === 0
                    && $row['rate_source'] === 'manual'
                    && $row['rate_date'] === null;
            },
        ],
    ];

    foreach ($cases as $name => $case) {
        $quoteNo = 'QA-DUAL-' . $suffix . '-' . $name;
        $post = [
            'id' => 0,
            'quote_no' => $quoteNo,
            'customer_id' => $customerId,
            'quote_date' => date('Y-m-d'),
            'validity_date' => date('Y-m-d', strtotime('+30 days')),
            'status' => 'pending',
            'currency' => 'TRY',
            'second_currency' => $case['second'],
            'exchange_rate' => $case['rate'],
            'rate_source' => 'manual',
            'rate_date' => $case['rate_date'],
            'content' => 'QA dual currency',
            'notes' => 'Temporary check',
            'items' => [[
                'product_id' => '',
                'product_name' => 'QA Dual Item',
                'stock_code' => 'QA-DUAL',
                'quantity' => 1,
                'unit_price' => 100,
                'currency' => 'TRY',
                'discount_rate' => 0,
                'vat_rate' => 20,
                'sort_order' => 0,
            ]],
            'footnotes' => [],
            'contact_ids' => [],
            'document_ids' => [],
            'frontpage_id' => '',
            'csrf_token' => 'qa-dual-csrf',
        ];

        [$status, $body] = httpPost($saveUrl, $post);
        $stmt = $pdo->prepare(
            'SELECT id, second_currency, exchange_rate, show_dual, rate_source, rate_date
               FROM quotes WHERE quote_no = ?'
        );
        $stmt->execute([$quoteNo]);
        $row = $stmt->fetch();

        if (!$row) {
            check($name . ' quote saved', false, 'HTTP ' . $status . ' ' . trim(substr(strip_tags($body), 0, 100)));
            continue;
        }

        $createdQuoteIds[] = (int)$row['id'];
        check($name . ' quote saved', $status === 302, 'HTTP ' . $status . ' id=' . $row['id']);
        check(
            $name . ' normalization',
            $case['check']($row),
            'second=' . var_export($row['second_currency'], true)
                . ' rate=' . $row['exchange_rate']
                . ' show_dual=' . $row['show_dual']
                . ' source=' . $row['rate_source']
                . ' date=' . var_export($row['rate_date'], true)
        );
    }
} catch (Throwable $e) {
    check('check setup', false, $e->getMessage());
} finally {
    if ($createdQuoteIds) {
        $in = implode(', ', array_fill(0, count($createdQuoteIds), '?'));
        foreach (['quote_items', 'quote_contacts', 'quote_footnotes', 'quote_documents', 'quote_revisions'] as $table) {
            try {
                $pdo->prepare("DELETE FROM $table WHERE quote_id IN ($in)")->execute($createdQuoteIds);
            } catch (Throwable $e) {
                // A table that does not exist in this installation is harmless.
            }
        }
        $pdo->prepare("DELETE FROM quotes WHERE id IN ($in)")->execute($createdQuoteIds);
        echo "Cleanup: temporary quote rows removed\n";
    }

    if (is_resource($server)) {
        proc_terminate($server);
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($server);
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
