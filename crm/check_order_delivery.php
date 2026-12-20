<?php
/**
 * End-to-end check for per-line order delivery tracking.
 *
 * Starts a temporary PHP server, creates a USD quote for 5 units, converts it
 * to an order, then records a 3-of-5 shipment and the remaining 2 through
 * modules/orders/deliver.php. Verifies delivered_quantity and order status.
 *
 * Test rows are removed at the end.
 *
 * Run: php crm/check_order_delivery.php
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
$createdOrderId = 0;
$createdQuoteId = 0;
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
    $columnCheck = $pdo->query("SHOW COLUMNS FROM order_items LIKE 'delivered_quantity'")->fetch();
    if (!$columnCheck) {
        throw new RuntimeException('order_items.delivered_quantity is missing. Run migrate_085 first.');
    }

    $customerId = (int)$pdo->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
    if ($customerId <= 0 || $adminId <= 0) {
        throw new RuntimeException('A customer and an active admin user are required.');
    }

    $root = dirname(__DIR__, 2);
    $port = freePort(8170);
    $prependFile = tempnam(sys_get_temp_dir(), 'proars_delivery_prepend_');
    $serverLog = tempnam(sys_get_temp_dir(), 'proars_delivery_server_');

    file_put_contents($prependFile, "<?php\n"
        . "if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }\n"
        . "\$_SESSION['user_id'] = " . $adminId . ";\n"
        . "\$_SESSION['user_role'] = 'admin';\n"
        . "\$_SESSION['role'] = 'admin';\n"
        . "\$_SESSION['username'] = 'qa_delivery';\n"
        . "\$_SESSION['full_name'] = 'QA Order Delivery';\n"
        . "\$_SESSION['csrf_token'] = 'qa-delivery-csrf';\n");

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
    $quoteNotes = 'QA delivery quote ' . $suffix;
    $orderNotes = 'QA delivery order ' . $suffix;

    [$quoteStatus, $quoteBody] = httpPost('http://127.0.0.1:' . $port . '/crm/modules/quotes/save.php', [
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
        'content' => 'QA 3 of 5 delivery',
        'notes' => $quoteNotes,
        'items' => [[
            'product_id' => '',
            'product_name' => 'QA Delivery Item',
            'stock_code' => 'QA-DEL',
            'quantity' => 5,
            'unit_price' => 100,
            'currency' => 'USD',
            'discount_rate' => 0,
            'vat_rate' => 20,
            'sort_order' => 1,
        ]],
        'footnotes' => [],
        'contact_ids' => [],
        'document_ids' => [],
        'frontpage_id' => '',
        'csrf_token' => 'qa-delivery-csrf',
    ]);
    $stmt = $pdo->prepare('SELECT * FROM quotes WHERE notes = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$quoteNotes]);
    $quote = $stmt->fetch();
    if (!$quote) {
        throw new RuntimeException('Quote was not saved: HTTP ' . $quoteStatus . ' ' . trim(substr(strip_tags($quoteBody), 0, 160)));
    }
    $createdQuoteId = (int)$quote['id'];

    [$orderStatus, $orderBody] = httpPost('http://127.0.0.1:' . $port . '/crm/modules/orders/save.php', [
        'module' => 'orders',
        'id' => 0,
        'quote_id' => $createdQuoteId,
        'order_date' => date('Y-m-d'),
        'due_date' => date('Y-m-d', strtotime('+7 days')),
        'notes' => $orderNotes,
        'csrf_token' => 'qa-delivery-csrf',
    ]);
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE quote_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$createdQuoteId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Order was not created: HTTP ' . $orderStatus . ' ' . trim(substr(strip_tags($orderBody), 0, 160)));
    }
    $createdOrderId = (int)$order['id'];
    $itemId = (int)$pdo->query('SELECT id FROM order_items WHERE order_id = ' . $createdOrderId . ' ORDER BY id LIMIT 1')->fetchColumn();

    $deliverUrl = 'http://127.0.0.1:' . $port . '/crm/modules/orders/deliver.php';
    $deliverPost = function (float $qty) use ($deliverUrl, $createdOrderId, $itemId): array {
        return httpPost($deliverUrl, [
            'action' => 'deliver',
            'order_id' => $createdOrderId,
            'line_qty' => [$itemId => $qty],
            'csrf_token' => 'qa-delivery-csrf',
        ]);
    };

    $fetchState = function () use ($pdo, $createdOrderId, $itemId): array {
        $item = $pdo->query('SELECT quantity, delivered_quantity FROM order_items WHERE id = ' . $itemId)->fetch();
        $order = $pdo->query('SELECT status FROM orders WHERE id = ' . $createdOrderId)->fetch();
        return [$item, $order];
    };

    [$item, $order] = $fetchState();
    check(
        'converted order starts with zero delivered',
        $item && abs((float)$item['quantity'] - 5.0) < 0.001
            && abs((float)$item['delivered_quantity'] - 0.0) < 0.001
            && $order['status'] === 'pending',
        'qty=' . ($item['quantity'] ?? '?')
            . ' delivered=' . ($item['delivered_quantity'] ?? '?')
            . ' status=' . ($order['status'] ?? '?')
    );

    [$status, $body] = $deliverPost(3);
    [$item, $order] = $fetchState();
    check(
        '3-of-5 shipment recorded on item',
        $status === 302
            && $item && abs((float)$item['delivered_quantity'] - 3.0) < 0.001,
        'HTTP ' . $status . ' delivered=' . ($item['delivered_quantity'] ?? '?')
    );
    check(
        'partial shipment keeps order shipped, not delivered',
        $order['status'] === 'shipped',
        'status=' . ($order['status'] ?? '?')
    );

    [$status, $body] = $deliverPost(3);
    [$item, $order] = $fetchState();
    check(
        'over-delivery above remaining is refused',
        $status === 302
            && $item && abs((float)$item['delivered_quantity'] - 3.0) < 0.001
            && $order['status'] === 'shipped',
        'HTTP ' . $status . ' delivered=' . ($item['delivered_quantity'] ?? '?')
            . ' status=' . ($order['status'] ?? '?')
    );

    [$status, $body] = $deliverPost(2);
    [$item, $order] = $fetchState();
    check(
        'remaining 2 units complete delivered quantity',
        $status === 302
            && $item && abs((float)$item['delivered_quantity'] - 5.0) < 0.001,
        'HTTP ' . $status . ' delivered=' . ($item['delivered_quantity'] ?? '?')
    );
    check(
        'full delivery moves order to delivered',
        $order['status'] === 'delivered',
        'status=' . ($order['status'] ?? '?')
    );

    [$status, $body] = $deliverPost(1);
    [$item, $order] = $fetchState();
    check(
        'delivery after completion is refused',
        $status === 302
            && $item && abs((float)$item['delivered_quantity'] - 5.0) < 0.001
            && $order['status'] === 'delivered',
        'HTTP ' . $status . ' delivered=' . ($item['delivered_quantity'] ?? '?')
            . ' status=' . ($order['status'] ?? '?')
    );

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
