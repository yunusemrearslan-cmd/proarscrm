<?php
/**
 * End-to-end check for purchase order list pagination.
 *
 * Starts a temporary PHP server, loads the purchase list with and without
 * filters, and verifies the page size, total count, page links, and rows.
 *
 * Run: php crm/check_purchase_pagination.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

require_once __DIR__ . '/../config/app.php';

$passed = 0;
$failed = 0;
$server = null;
$serverPipes = [];
$prependFile = '';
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

function cleanText(?string $text): string
{
    return trim((string)preg_replace('/\s+/u', ' ', (string)$text));
}

function htmlXPath(string $html): DOMXPath
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    return new DOMXPath($dom);
}

function parsePurchasePage(string $html): array
{
    $xpath = htmlXPath($html);
    $rows = [];
    foreach ($xpath->query('//table/tbody/tr') as $tr) {
        $cells = $xpath->query('./td', $tr);
        if ($cells->length < 6) {
            continue;
        }
        $rows[] = [
            'po_no' => cleanText($cells->item(0)->textContent),
            'date' => cleanText($cells->item(1)->textContent),
            'status' => cleanText($cells->item(2)->textContent),
            'supplier' => cleanText($cells->item(3)->textContent),
            'customer' => cleanText($cells->item(4)->textContent),
            'total' => cleanText($cells->item(5)->textContent),
        ];
    }

    $total = -1;
    $subtitle = $xpath->query('//div[contains(@class,"page-subtitle")]')->item(0);
    if ($subtitle && preg_match('/·\s*(\d+)\s*kayıt/u', cleanText($subtitle->textContent), $matches)) {
        $total = (int)$matches[1];
    }

    $pages = [];
    foreach ($xpath->query('//ul[contains(@class,"pagination")]/li/a') as $link) {
        $pages[] = [
            'label' => cleanText($link->textContent),
            'href' => $link->getAttribute('href'),
            'active' => $link->parentNode->getAttribute('class') !== ''
                && strpos($link->parentNode->getAttribute('class'), 'active') !== false,
        ];
    }

    return ['rows' => $rows, 'total' => $total, 'pages' => $pages];
}

try {
    $pdo = getDBConnection();
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId <= 0) {
        throw new RuntimeException('An active admin user is required.');
    }

    $expectedAll = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE status <> 'cancelled'")->fetchColumn();
    $expectedReceived = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE status <> 'cancelled' AND status = 'received'")->fetchColumn();
    $supplier = (string)$pdo->query("SELECT supplier_name FROM purchase_orders WHERE status <> 'cancelled' AND supplier_name IS NOT NULL GROUP BY supplier_name ORDER BY COUNT(*) DESC, supplier_name LIMIT 1")->fetchColumn();
    $expectedSupplier = 0;
    if ($supplier !== '') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE status <> 'cancelled' AND supplier_name = ?");
        $stmt->execute([$supplier]);
        $expectedSupplier = (int)$stmt->fetchColumn();
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8180);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_po_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_po_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_po';\n"
        . "\$_SESSION['full_name'] = 'QA Purchase Pagination';\n");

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

    $base = 'http://127.0.0.1:' . $port . '/crm/modules/purchase/index.php';

    [$status, $html] = httpGet($base);
    $page1 = parsePurchasePage($html);
    check('purchase page renders', $status === 200 && $page1['total'] === $expectedAll, 'HTTP ' . $status . ' total=' . $page1['total']);
    check('first page has 10 rows', count($page1['rows']) === 10, 'rows=' . count($page1['rows']));
    check('pagination has 2 pages', count($page1['pages']) === 2 && $page1['pages'][0]['active'], 'pages=' . count($page1['pages']));
    check(
        'cancelled orders are hidden',
        !array_filter($page1['rows'], static fn($row) => strtolower($row['status']) === 'cancelled'),
        'rows=' . count($page1['rows'])
    );

    [$status2, $html2] = httpGet($base . '?page=2');
    $page2 = parsePurchasePage($html2);
    $page1Nos = array_column($page1['rows'], 'po_no');
    $page2Nos = array_column($page2['rows'], 'po_no');
    check(
        'second page has remaining rows',
        $status2 === 200
            && count($page2['rows']) === $expectedAll - 10
            && count(array_intersect($page1Nos, $page2Nos)) === 0
            && $page2['pages'][1]['active'],
        'rows=' . count($page2['rows']) . ' overlap=' . count(array_intersect($page1Nos, $page2Nos))
    );

    [$statusReceived, $receivedHtml] = httpGet($base . '?status=received');
    $receivedPage = parsePurchasePage($receivedHtml);
    $receivedStatuses = array_unique(array_map(static fn($row) => strtolower($row['status']), $receivedPage['rows']));
    $receivedPage2Href = $receivedPage['pages'][1]['href'] ?? '';
    check(
        'status filter keeps total and rows',
        $statusReceived === 200
            && $receivedPage['total'] === $expectedReceived
            && count($receivedPage['rows']) === min(10, $expectedReceived)
            && $receivedStatuses === ['received'],
        'total=' . $receivedPage['total'] . ' rows=' . count($receivedPage['rows'])
    );
    check(
        'status filter stays in page links',
        $receivedPage2Href !== '' && strpos($receivedPage2Href, 'status=received') !== false,
        $receivedPage2Href
    );

    [$statusReceived2, $received2Html] = httpGet($base . '?status=received&page=2');
    $received2Page = parsePurchasePage($received2Html);
    $received2Statuses = array_unique(array_map(static fn($row) => strtolower($row['status']), $received2Page['rows']));
    check(
        'status filter page 2 keeps filter',
        $statusReceived2 === 200
            && count($received2Page['rows']) === $expectedReceived - 10
            && $received2Statuses === ['received']
            && ($received2Page['pages'][1]['active'] ?? false),
        'rows=' . count($received2Page['rows'])
    );

    [$statusSupplier, $supplierHtml] = httpGet($base . '?supplier=' . rawurlencode($supplier));
    $supplierPage = parsePurchasePage($supplierHtml);
    $supplierNames = array_unique(array_map(static fn($row) => $row['supplier'], $supplierPage['rows']));
    check(
        'supplier filter keeps total and rows',
        $statusSupplier === 200
            && $supplier !== ''
            && $supplierPage['total'] === $expectedSupplier
            && count($supplierPage['rows']) === min(10, $expectedSupplier)
            && $supplierNames === [$supplier],
        'supplier=' . $supplier . ' total=' . $supplierPage['total'] . ' rows=' . count($supplierPage['rows'])
    );

    $searchPo = (string)($page1['rows'][0]['po_no'] ?? '');
    [$statusSearch, $searchHtml] = httpGet($base . '?q=' . rawurlencode($searchPo));
    $searchPage = parsePurchasePage($searchHtml);
    check(
        'search filter returns the matching row',
        $statusSearch === 200
            && $searchPo !== ''
            && $searchPage['total'] === 1
            && count($searchPage['rows']) === 1
            && $searchPage['rows'][0]['po_no'] === $searchPo,
        'po=' . $searchPo . ' total=' . $searchPage['total'] . ' rows=' . count($searchPage['rows'])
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
    foreach ([$prependFile, $serverLog] as $tmp) {
        if ($tmp !== '' && is_file($tmp)) {
            @unlink($tmp);
        }
    }
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
