<?php
/**
 * End-to-end check for the quote and order list CSV exports.
 *
 * Starts a temporary PHP server, loads filtered list pages, downloads the
 * matching CSV files, and compares the visible rows and totals.
 *
 * Run: php crm/check_list_csv_export.php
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

function parseExportHref(string $html, string $xpathQuery): string
{
    $xpath = htmlXPath($html);
    $node = $xpath->query($xpathQuery)->item(0);
    return $node ? trim($node->getAttribute('href')) : '';
}

function parseListCount(string $html): int
{
    $xpath = htmlXPath($html);
    $node = $xpath->query('//div[contains(@class,"page-subtitle")]')->item(0);
    if ($node && preg_match('/(\d+)\s*kayıt/u', cleanText($node->textContent), $matches)) {
        return (int)$matches[1];
    }
    return -1;
}

function parseQuoteList(string $html): array
{
    $xpath = htmlXPath($html);
    $nodes = $xpath->query('//ul[contains(@class,"list-clean")]//li[contains(@class,"list-row")]');
    $rows = [];
    foreach ($nodes as $node) {
        $title = cleanText($xpath->query('.//div[contains(@class,"list-title")]', $node)->item(0)?->textContent);
        $quoteNo = cleanText($xpath->query('.//div[contains(@class,"list-title")]/strong', $node)->item(0)?->textContent);
        $parts = explode('·', $title, 2);
        $customer = cleanText($parts[1] ?? '');
        $status = cleanText($xpath->query('.//div[contains(@class,"list-meta")]//span[contains(@class,"badge")]', $node)->item(0)?->textContent);
        $total = cleanText($xpath->query('.//div[contains(@class,"list-value")]', $node)->item(0)?->textContent);
        $rows[] = [
            'quote_no' => $quoteNo,
            'customer' => $customer,
            'status' => $status,
            'total' => $total,
        ];
    }
    return $rows;
}

function parseOrderList(string $html): array
{
    $xpath = htmlXPath($html);
    $nodes = $xpath->query('//table[@id="orders-table"]/tbody/tr');
    $rows = [];
    foreach ($nodes as $node) {
        $cells = $xpath->query('./td', $node);
        if ($cells->length < 7) {
            continue;
        }
        $customerCell = $cells->item(1);
        $rows[] = [
            'order_no' => cleanText($cells->item(0)->textContent),
            'customer' => cleanText($xpath->query('./div', $customerCell)->item(0)?->textContent),
            'city' => cleanText($xpath->query('./small', $customerCell)->item(0)?->textContent),
            'date' => cleanText($cells->item(2)->textContent),
            'quote_no' => cleanText($cells->item(3)->textContent),
            'status' => cleanText($cells->item(4)->textContent),
            'item_count' => cleanText($cells->item(5)->textContent),
            'total' => cleanText($cells->item(6)->textContent),
        ];
    }
    return $rows;
}

function parseCsvReport(string $csv, string $firstHeader): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $csv);
    rewind($fh);

    $headers = [];
    $rows = [];
    while (($row = fgetcsv($fh, 0, ';', '"', '\\')) !== false) {
        if (!$headers) {
            if (isset($row[0]) && trim((string)$row[0]) === $firstHeader) {
                $headers = array_map(static fn($v) => trim((string)$v), $row);
            }
            continue;
        }
        if (count($row) === 1 && trim((string)$row[0]) === '') {
            break;
        }
        $rows[] = array_map(static fn($v) => trim((string)$v), $row);
    }
    fclose($fh);

    return [$headers, $rows];
}

function parseMoney(string $text): ?float
{
    $text = str_replace(['₺', '$', '€', '£', ' '], '', $text);
    $text = str_replace('.', '', $text);
    $text = str_replace(',', '.', $text);
    return is_numeric($text) ? (float)$text : null;
}

function currencyFromText(string $text): string
{
    foreach (['₺' => 'TRY', '$' => 'USD', '€' => 'EUR', '£' => 'GBP'] as $symbol => $code) {
        if (strpos($text, $symbol) !== false) {
            return $code;
        }
    }
    return '';
}

function quoteRowsMatch(array $listRows, array $csvRows): bool
{
    if (count($listRows) !== count($csvRows)) {
        return false;
    }
    foreach ($listRows as $i => $listRow) {
        $csvRow = $csvRows[$i] ?? [];
        $listTotal = parseMoney($listRow['total']);
        $csvTotal = parseMoney((string)($csvRow[7] ?? ''));
        $listCurrency = currencyFromText($listRow['total']);
        if (($csvRow[0] ?? '') !== $listRow['quote_no']
            || ($csvRow[1] ?? '') !== $listRow['customer']
            || ($csvRow[2] ?? '') !== $listRow['status']
            || ($listCurrency !== '' && ($csvRow[6] ?? '') !== $listCurrency)
            || $listTotal === null
            || $csvTotal === null
            || abs($listTotal - $csvTotal) > 0.01) {
            return false;
        }
    }
    return true;
}

function orderRowsMatch(array $listRows, array $csvRows): bool
{
    if (count($listRows) !== count($csvRows)) {
        return false;
    }
    foreach ($listRows as $i => $listRow) {
        $csvRow = $csvRows[$i] ?? [];
        $listTotal = parseMoney($listRow['total']);
        $csvTotal = parseMoney((string)($csvRow[7] ?? ''));
        $listCurrency = currencyFromText($listRow['total']);
        if (($csvRow[0] ?? '') !== $listRow['order_no']
            || ($csvRow[1] ?? '') !== $listRow['customer']
            || ($csvRow[2] ?? '') !== $listRow['city']
            || ($csvRow[3] ?? '') !== $listRow['date']
            || ($csvRow[4] ?? '') !== $listRow['quote_no']
            || ($csvRow[5] ?? '') !== $listRow['status']
            || ($csvRow[6] ?? '') !== $listRow['item_count']
            || ($listCurrency !== '' && ($csvRow[8] ?? '') !== $listCurrency)
            || $listTotal === null
            || $csvTotal === null
            || abs($listTotal - $csvTotal) > 0.01) {
            return false;
        }
    }
    return true;
}

try {
    $adminId = (int)getDBConnection()->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId <= 0) {
        throw new RuntimeException('An active admin user is required.');
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8170);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_csv_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_csv_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_csv';\n"
        . "\$_SESSION['full_name'] = 'QA CSV Export';\n");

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

    $base = 'http://127.0.0.1:' . $port . '/crm/modules';

    // 1. Quote list: status filter with 12 rows, split over two pages.
    [$listStatus, $listHtml] = httpGet($base . '/quotes/index.php?status=approved&per_page=10');
    $listTotal = parseListCount($listHtml);
    $listPage1 = parseQuoteList($listHtml);

    $quoteExportHref = parseExportHref($listHtml, '//a[starts-with(@href,"export.php")]');
    check(
        'quote list CSV button includes status filter',
        $quoteExportHref !== '' && strpos($quoteExportHref, 'status=approved') !== false,
        $quoteExportHref
    );
    [$csvStatus, $csvBody, $csvHeaders] = httpGet($base . '/quotes/' . ($quoteExportHref !== '' ? $quoteExportHref : 'export.php?status=approved'));
    [$quoteCsvHeaders, $quoteCsvRows] = parseCsvReport($csvBody, 'Teklif No');
    check(
        'quote CSV download headers',
        $csvStatus === 200
            && stripos($csvHeaders['content-type'] ?? '', 'text/csv') !== false
            && stripos($csvHeaders['content-disposition'] ?? '', 'attachment') !== false,
        'HTTP ' . $csvStatus
    );
    check(
        'quote CSV row count matches filtered total',
        $listStatus === 200 && $listTotal > 0 && count($quoteCsvRows) === $listTotal,
        'list=' . $listTotal . ' csv=' . count($quoteCsvRows)
    );
    check(
        'quote list page 1 matches CSV rows',
        count($listPage1) === 10 && quoteRowsMatch($listPage1, array_slice($quoteCsvRows, 0, count($listPage1))),
        'rows=' . count($listPage1)
    );

    [$page2Status, $page2Html] = httpGet($base . '/quotes/index.php?status=approved&per_page=10&page=2');
    $listPage2 = parseQuoteList($page2Html);
    check(
        'quote list page 2 matches remaining CSV rows',
        $page2Status === 200
            && count($listPage2) === count($quoteCsvRows) - count($listPage1)
            && quoteRowsMatch($listPage2, array_slice($quoteCsvRows, count($listPage1))),
        'page2=' . count($listPage2) . ' remaining=' . (count($quoteCsvRows) - count($listPage1))
    );

    // 2. Quote list: search + status filter.
    $quoteNo = (string)($listPage1[0]['quote_no'] ?? '');
    $quoteQuery = 'q=' . rawurlencode($quoteNo) . '&status=approved';
    [, $searchListHtml] = httpGet($base . '/quotes/index.php?' . $quoteQuery . '&per_page=10');
    $searchListRows = parseQuoteList($searchListHtml);
    $searchExportHref = parseExportHref($searchListHtml, '//a[starts-with(@href,"export.php")]');
    check(
        'quote search CSV button includes search filter',
        $searchExportHref !== '' && strpos($searchExportHref, 'q=') !== false && strpos($searchExportHref, 'status=approved') !== false,
        $searchExportHref
    );
    [, $searchCsvBody] = httpGet($base . '/quotes/' . ($searchExportHref !== '' ? $searchExportHref : 'export.php?' . $quoteQuery));
    [, $searchCsvRows] = parseCsvReport($searchCsvBody, 'Teklif No');
    check(
        'quote search + status matches CSV',
        count($searchListRows) === 1
            && count($searchCsvRows) === 1
            && $searchListRows[0]['quote_no'] === $searchCsvRows[0][0]
            && quoteRowsMatch($searchListRows, $searchCsvRows),
        'quote=' . $quoteNo . ' list=' . count($searchListRows) . ' csv=' . count($searchCsvRows)
    );

    // 3. Order list: status filter.
    [$orderListStatus, $orderListHtml] = httpGet($base . '/orders/index.php?status=pending');
    $orderListRows = parseOrderList($orderListHtml);
    $orderExportHref = parseExportHref($orderListHtml, '//a[@id="orders-export-link"]');
    check(
        'order list CSV button includes status filter',
        $orderExportHref !== '' && strpos($orderExportHref, 'status=pending') !== false,
        $orderExportHref
    );
    [$orderCsvStatus, $orderCsvBody, $orderCsvHeaders] = httpGet($base . '/orders/' . ($orderExportHref !== '' ? $orderExportHref : 'export.php?status=pending'));
    [$orderCsvHeaderRow, $orderCsvRows] = parseCsvReport($orderCsvBody, 'Sipariş No');
    check(
        'order CSV download headers',
        $orderCsvStatus === 200
            && stripos($orderCsvHeaders['content-type'] ?? '', 'text/csv') !== false
            && stripos($orderCsvHeaders['content-disposition'] ?? '', 'attachment') !== false,
        'HTTP ' . $orderCsvStatus
    );
    check(
        'order status filter matches CSV',
        $orderListStatus === 200
            && count($orderListRows) > 0
            && orderRowsMatch($orderListRows, $orderCsvRows),
        'list=' . count($orderListRows) . ' csv=' . count($orderCsvRows)
    );

    // 4. Order list: customer filter.
    [, $customerListHtml] = httpGet($base . '/orders/index.php?customer=1');
    $customerListRows = parseOrderList($customerListHtml);
    $customerExportHref = parseExportHref($customerListHtml, '//a[@id="orders-export-link"]');
    check(
        'order customer CSV button includes customer filter',
        $customerExportHref !== '' && strpos($customerExportHref, 'customer=1') !== false,
        $customerExportHref
    );
    [, $customerCsvBody] = httpGet($base . '/orders/' . ($customerExportHref !== '' ? $customerExportHref : 'export.php?customer=1'));
    [, $customerCsvRows] = parseCsvReport($customerCsvBody, 'Sipariş No');
    check(
        'order customer filter matches CSV',
        count($customerListRows) > 0
            && orderRowsMatch($customerListRows, $customerCsvRows),
        'list=' . count($customerListRows) . ' csv=' . count($customerCsvRows)
    );

    // 5. Order list: search filter.
    $orderNo = (string)($orderListRows[0]['order_no'] ?? '');
    [, $orderSearchHtml] = httpGet($base . '/orders/index.php?q=' . rawurlencode($orderNo));
    $orderSearchRows = parseOrderList($orderSearchHtml);
    $orderSearchExportHref = parseExportHref($orderSearchHtml, '//a[@id="orders-export-link"]');
    check(
        'order search CSV button includes search filter',
        $orderSearchExportHref !== '' && strpos($orderSearchExportHref, 'q=') !== false,
        $orderSearchExportHref
    );
    [, $orderSearchCsvBody] = httpGet($base . '/orders/' . ($orderSearchExportHref !== '' ? $orderSearchExportHref : 'export.php?q=' . rawurlencode($orderNo)));
    [, $orderSearchCsvRows] = parseCsvReport($orderSearchCsvBody, 'Sipariş No');
    check(
        'order search filter matches CSV',
        count($orderSearchRows) === 1
            && count($orderSearchCsvRows) === 1
            && orderRowsMatch($orderSearchRows, $orderSearchCsvRows),
        'order=' . $orderNo . ' list=' . count($orderSearchRows) . ' csv=' . count($orderSearchCsvRows)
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
