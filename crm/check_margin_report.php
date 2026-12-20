<?php
/**
 * End-to-end check for the product/customer margin report.
 *
 * Creates a temporary product, customer, and two approved quotes:
 *   - one line with a historical cost_price snapshot (10.00 while product cost is 30.00)
 *   - one line with cost_price NULL (must fall back to products.cost_price = 30.00)
 * Then checks buildMarginReportData(), reports.php, and reports_export.php CSV.
 *
 * Test rows are removed at the end.
 *
 * Run: php crm/check_margin_report.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'report_data.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$passed = 0;
$failed = 0;
$customerId = 0;
$productId = 0;
$quoteIds = [];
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
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId <= 0) {
        throw new RuntimeException('An active admin user is required.');
    }

    $suffix = date('His') . bin2hex(random_bytes(2));
    $customerName = 'QA Margin Customer ' . $suffix;
    $productName = 'QA Margin Product ' . $suffix;
    $stockCode = 'QA-M-' . $suffix;
    $today = date('Y-m-d');

    $pdo->prepare("INSERT INTO customers (customer_type, company_name, is_active) VALUES ('corporate', ?, 1)")
        ->execute([$customerName]);
    $customerId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO products (stock_code, name, unit_price, currency, stock_quantity, is_active, cost_price)
                   VALUES (?, ?, 100.00, 'TRY', 0, 1, 30.00)")
        ->execute([$stockCode, $productName]);
    $productId = (int)$pdo->lastInsertId();

    $insertQuote = $pdo->prepare("INSERT INTO quotes
        (quote_no, customer_id, user_id, quote_date, validity_date, status, currency, notes,
         subtotal, total_discount, total_vat, grand_total)
        VALUES (?, ?, ?, ?, ?, 'approved', 'TRY', ?, ?, ?, ?, ?)");
    $insertItem = $pdo->prepare("INSERT INTO quote_items
        (quote_id, product_id, product_name, stock_code, currency, exchange_rate,
         unit_price, unit_price_base, cost_price, quantity, discount_rate, discount_amount,
         vat_rate, line_subtotal, line_vat, line_total, line_total_base, sort_order)
        VALUES (?, ?, ?, ?, 'TRY', 1, ?, ?, ?, ?, ?, ?, 20, ?, ?, ?, ?, 1)");

    // Quote 1: snapshot cost 10.00, product current cost is 30.00.
    $q1No = 'QA-M1-' . $suffix;
    $insertQuote->execute([$q1No, $customerId, $adminId, $today, $today, 'QA margin snapshot', 500.00, 50.00, 90.00, 590.00]);
    $quoteIds[] = $q1 = (int)$pdo->lastInsertId();
    $insertItem->execute([$q1, $productId, $productName, $stockCode, 100.00, 100.00, 10.00, 5, 10.00, 50.00, 500.00, 90.00, 590.00, 590.00]);

    // Quote 2: no snapshot cost, so products.cost_price (30.00) must be used.
    $q2No = 'QA-M2-' . $suffix;
    $insertQuote->execute([$q2No, $customerId, $adminId, $today, $today, 'QA margin fallback', 100.00, 0.00, 20.00, 120.00]);
    $quoteIds[] = $q2 = (int)$pdo->lastInsertId();
    $insertItem->execute([$q2, $productId, $productName, $stockCode, 100.00, 100.00, null, 1, 0.00, 0.00, 100.00, 20.00, 120.00, 120.00]);

    $filters = reportFilters(['from' => $today, 'to' => $today, 'customer' => $customerId]);
    $margin = buildMarginReportData($pdo, $filters);

    $productRow = $margin['products'][0] ?? null;
    check(
        'product row uses snapshot and fallback costs',
        $productRow !== null
            && $productRow['product_name'] === $productName
            && $productRow['stock_code'] === $stockCode
            && $productRow['currency'] === 'TRY'
            && abs((float)$productRow['quantity'] - 6.0) < 0.001
            && abs((float)$productRow['net_revenue'] - 550.0) < 0.001
            && abs((float)$productRow['cost'] - 80.0) < 0.001
            && abs((float)$productRow['gross_profit'] - 470.0) < 0.001
            && abs((float)$productRow['margin_pct'] - 85.5) < 0.001
            && (int)$productRow['fallback_lines'] === 1,
        $productRow
            ? 'revenue=' . $productRow['net_revenue']
                . ' cost=' . $productRow['cost']
                . ' profit=' . $productRow['gross_profit']
                . ' margin=' . $productRow['margin_pct']
                . ' fallback=' . $productRow['fallback_lines']
            : 'missing product row'
    );

    $customerRow = $margin['customers'][0] ?? null;
    check(
        'customer row totals match product margin',
        $customerRow !== null
            && $customerRow['customer_id'] === $customerId
            && reportCustomerLabel($customerRow['customer']) === $customerName
            && $customerRow['currency'] === 'TRY'
            && (int)$customerRow['quote_count'] === 2
            && abs((float)$customerRow['net_revenue'] - 550.0) < 0.001
            && abs((float)$customerRow['cost'] - 80.0) < 0.001
            && abs((float)$customerRow['gross_profit'] - 470.0) < 0.001
            && abs((float)$customerRow['margin_pct'] - 85.5) < 0.001,
        $customerRow
            ? 'name=' . reportCustomerLabel($customerRow['customer'])
                . ' revenue=' . $customerRow['net_revenue']
                . ' cost=' . $customerRow['cost']
                . ' profit=' . $customerRow['gross_profit']
                . ' margin=' . $customerRow['margin_pct']
            : 'missing customer row'
    );

    $root = dirname(__DIR__, 2);
    $port = freePort(8180);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_margin_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_margin_server_');
    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_margin';\n"
        . "\$_SESSION['full_name'] = 'QA Margin';\n"
        . "\$_SESSION['csrf_token'] = 'qa-margin-csrf';\n");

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
        throw new RuntimeException('Temporary PHP server did not start.');
    }

    $query = http_build_query(['from' => $today, 'to' => $today, 'customer' => $customerId]);
    [$pageStatus, $pageBody] = httpGet('http://127.0.0.1:' . $port . '/crm/reports.php?' . $query);
    check(
        'reports.php shows product and customer margin',
        $pageStatus === 200
            && strpos($pageBody, $productName) !== false
            && strpos($pageBody, $customerName) !== false
            && strpos($pageBody, 'Ürün bazlı kâr marjı') !== false
            && strpos($pageBody, 'Müşteri bazlı kâr marjı') !== false
            && strpos($pageBody, 'quote_items.cost_price') !== false,
        'HTTP ' . $pageStatus . ' bytes=' . strlen($pageBody)
    );

    [$csvStatus, $csvBody] = httpGet('http://127.0.0.1:' . $port . '/crm/reports_export.php?format=csv&' . $query);
    check(
        'reports_export.php includes margin sections and note',
        $csvStatus === 200
            && strpos($csvBody, $productName) !== false
            && strpos($csvBody, $customerName) !== false
            && strpos($csvBody, 'Ürün bazlı kâr marjı') !== false
            && strpos($csvBody, 'Müşteri bazlı kâr marjı') !== false
            && strpos($csvBody, 'Maliyet notu') !== false
            && strpos($csvBody, '85,5%') !== false,
        'HTTP ' . $csvStatus . ' bytes=' . strlen($csvBody)
    );
} catch (Throwable $e) {
    check('check setup', false, $e->getMessage());
} finally {
    if ($quoteIds) {
        foreach ($quoteIds as $quoteId) {
            foreach (['quote_items', 'quote_contacts', 'quote_footnotes', 'quote_documents', 'quote_revisions'] as $table) {
                try {
                    $pdo->prepare("DELETE FROM $table WHERE quote_id = ?")->execute([$quoteId]);
                } catch (Throwable $e) {
                    // Table not present in this installation is harmless.
                }
            }
            $pdo->prepare('DELETE FROM quotes WHERE id = ?')->execute([$quoteId]);
        }
    }
    if ($productId > 0) {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    }
    if ($customerId > 0) {
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
    }
    if ($quoteIds) {
        echo "Cleanup: temporary quote, product, and customer rows removed\n";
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
