<?php
/**
 * End-to-end check for quote -> order conversion.
 *
 * Starts a temporary PHP server, posts a USD quote with a 10% discount
 * through modules/quotes/save.php, converts it through modules/orders/save.php,
 * and verifies the stored order, order items, and order PDF totals.
 *
 * Test rows are removed at the end.
 *
 * Run: php crm/check_quote_order_conversion.php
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
$createdQuoteId = 0;
$createdOrderId = 0;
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
        if (preg_match('#^HTTP/\\S+\\s+(\\d+)#', $header, $matches)) {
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
    $port = freePort(8160);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_qo_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_qo_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_order';\n"
        . "\$_SESSION['full_name'] = 'QA Order Conversion';\n"
        . "\$_SESSION['csrf_token'] = 'qa-order-csrf';\n");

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
    $quoteNotes = 'QA order conversion quote ' . $suffix;
    $orderNotes = 'QA order conversion order ' . $suffix;

    $quotePost = [
        'id' => 0,
        'customer_id' => $customerId,
        'quote_date' => date('Y-m-d'),
        'validity_date' => date('Y-m-d', strtotime('+30 days')),
        'status' => 'pending',
        'currency' => 'USD',
        'second_currency' => '',
        'exchange_rate' => '1',
        'rate_source' => 'manual',
        'rate_date' => '',
        'content' => 'QA USD discount order conversion',
        'notes' => $quoteNotes,
        'items' => [[
            'product_id' => '',
            'product_name' => 'QA USD Discount Item',
            'stock_code' => 'QA-USD',
            'quantity' => 2,
            'unit_price' => 100,
            'currency' => 'USD',
            'discount_rate' => 10,
            'vat_rate' => 20,
            'sort_order' => 3,
        ]],
        'footnotes' => [],
        'contact_ids' => [],
        'document_ids' => [],
        'frontpage_id' => '',
        'csrf_token' => 'qa-order-csrf',
    ];

    [$quoteStatus, $quoteBody] = httpPost('http://127.0.0.1:' . $port . '/crm/modules/quotes/save.php', $quotePost);
    $stmt = $pdo->prepare('SELECT * FROM quotes WHERE notes = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$quoteNotes]);
    $quote = $stmt->fetch();
    if (!$quote) {
        throw new RuntimeException('USD quote was not saved: HTTP ' . $quoteStatus . ' ' . trim(substr(strip_tags($quoteBody), 0, 160)));
    }
    $createdQuoteId = (int)$quote['id'];

    check('USD quote saved', $quoteStatus === 302, 'HTTP ' . $quoteStatus . ' id=' . $createdQuoteId);
    check(
        'USD quote discount totals',
        $quote['currency'] === 'USD'
            && abs((float)$quote['subtotal'] - 200.0) < 0.001
            && abs((float)$quote['total_discount'] - 20.0) < 0.001
            && abs((float)$quote['total_vat'] - 36.0) < 0.001
            && abs((float)$quote['grand_total'] - 216.0) < 0.001,
        'currency=' . $quote['currency']
            . ' subtotal=' . $quote['subtotal']
            . ' discount=' . $quote['total_discount']
            . ' vat=' . $quote['total_vat']
            . ' grand=' . $quote['grand_total']
    );

    [$quoteViewStatus, $quoteViewBody] = httpGet('http://127.0.0.1:' . $port . '/crm/modules/quotes/view.php?id=' . $createdQuoteId);
    check(
        'quote view has conversion button',
        $quoteViewStatus === 200 && str_contains($quoteViewBody, 'Siparişe Dönüştür'),
        'HTTP ' . $quoteViewStatus
    );

    $orderPost = [
        'module' => 'orders',
        'id' => 0,
        'quote_id' => $createdQuoteId,
        'order_date' => date('Y-m-d'),
        'due_date' => date('Y-m-d', strtotime('+7 days')),
        'notes' => $orderNotes,
        'csrf_token' => 'qa-order-csrf',
    ];

    [$orderStatus, $orderBody] = httpPost('http://127.0.0.1:' . $port . '/crm/modules/orders/save.php', $orderPost);
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE quote_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$createdQuoteId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Order was not created: HTTP ' . $orderStatus . ' ' . trim(substr(strip_tags($orderBody), 0, 160)));
    }
    $createdOrderId = (int)$order['id'];

    check('conversion response redirects', $orderStatus === 302, 'HTTP ' . $orderStatus . ' order_id=' . $createdOrderId);

    $stmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC');
    $stmt->execute([$createdOrderId]);
    $items = $stmt->fetchAll();

    check(
        'order header totals and currency',
        $order['total_currency'] === 'USD'
            && abs((float)$order['total_amount'] - 180.0) < 0.001
            && abs((float)$order['total_vat'] - 36.0) < 0.001
            && $order['status'] === 'pending'
            && (int)$order['customer_id'] === $customerId,
        'currency=' . $order['total_currency']
            . ' total_amount=' . $order['total_amount']
            . ' total_vat=' . $order['total_vat']
            . ' status=' . $order['status']
    );

    $item = $items[0] ?? null;
    check(
        'order item count',
        count($items) === 1,
        'count=' . count($items)
    );
    check(
        'order item currency and discount',
        $item !== null
            && $item['unit_currency'] === 'USD'
            && abs((float)$item['unit_price'] - 100.0) < 0.001
            && abs((float)$item['quantity'] - 2.0) < 0.001
            && abs((float)$item['discount_rate'] - 10.0) < 0.001
            && abs((float)$item['discount_amount'] - 20.0) < 0.001
            && abs((float)$item['vat_rate'] - 20.0) < 0.001,
        $item
            ? 'currency=' . $item['unit_currency']
                . ' price=' . $item['unit_price']
                . ' qty=' . $item['quantity']
                . ' discount=' . $item['discount_amount']
                . ' vat=' . $item['vat_rate']
            : 'missing item'
    );
    check(
        'order item line totals and sort',
        $item !== null
            && abs((float)$item['line_total'] - 216.0) < 0.001
            && abs((float)$item['line_total_base'] - 216.0) < 0.001
            && (int)$item['sort_order'] === 3
            && $item['product_code'] === 'QA-USD'
            && $item['product_id'] === null,
        $item
            ? 'line_total=' . $item['line_total']
                . ' line_total_base=' . $item['line_total_base']
                . ' sort_order=' . $item['sort_order']
                . ' product_code=' . var_export($item['product_code'], true)
                . ' product_id=' . var_export($item['product_id'], true)
            : 'missing item'
    );

    require_once INCLUDES_PATH . 'order_pdf.php';
    $pdfData = getOrderPdfData($pdo, $createdOrderId);
    $pdfHtml = $pdfData ? renderOrderPdfHtml($pdfData) : '';
    check(
        'order PDF shows USD and discounted total',
        $pdfHtml !== '' && str_contains($pdfHtml, 'USD') && str_contains($pdfHtml, '216,00'),
        $pdfHtml !== '' ? 'html_bytes=' . strlen($pdfHtml) : 'missing PDF data'
    );

    $stmt = $pdo->prepare('SELECT status FROM quotes WHERE id = ?');
    $stmt->execute([$createdQuoteId]);
    check('quote marked approved', $stmt->fetchColumn() === 'approved');

} catch (Throwable $e) {
    check('check setup', false, $e->getMessage());
} finally {
    if ($createdOrderId > 0) {
        $pdo->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$createdOrderId]);
        $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$createdOrderId]);
        echo "Cleanup: temporary order rows removed\n";
    }
    if ($createdQuoteId > 0) {
        foreach (['quote_items', 'quote_contacts', 'quote_footnotes', 'quote_documents', 'quote_revisions'] as $table) {
            try {
                $pdo->prepare("DELETE FROM $table WHERE quote_id = ?")->execute([$createdQuoteId]);
            } catch (Throwable $e) {
                // A table that does not exist in this installation is harmless.
            }
        }
        $pdo->prepare('DELETE FROM quotes WHERE id = ?')->execute([$createdQuoteId]);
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
