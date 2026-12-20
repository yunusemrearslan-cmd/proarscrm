<?php
/**
 * Proars CRM - JSON REST API Routes (v1)
 *
 * Endpoints:
 *   GET /v1/quotes[?status=X][&customer_id=X][&user_id=X][&q=X][&date_from=YYYY-MM-DD][&date_to=YYYY-MM-DD][&limit=N][&offset=M]
 *   GET /v1/quotes/{id}
 *   GET /v1/orders[?status=X][&customer_id=X][&quote_id=X][&q=X][&date_from=YYYY-MM-DD][&date_to=YYYY-MM-DD][&limit=N][&offset=M]
 *   GET /v1/orders/{id}
 *   GET /v1/tickets[?status=X][&priority=X][&customer_id=X][&assigned_user_id=X][&ticket_type=X][&q=X][&limit=N][&offset=M]
 *   GET /v1/tickets/{id}
 *   GET /v1/customers[?active=1][&q=X][&limit=N][&offset=M]
 *   GET /v1/customers/{id}
 *
 * All list endpoints use limit/offset pagination and return a total in meta.
 */

require_once __DIR__ . '/config.php';

$req = apiRequest();

if (!apiValidateKey((string)$req['api_key'])) {
    apiJson(['error' => 'Invalid or missing API key'], 401);
}

if ($req['method'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    apiJson(['error' => 'Method not allowed'], 405);
}

$segments = $req['segments'] ?? [];
if (empty($segments)) {
    apiJson(['error' => 'Endpoint not found'], 404);
}

$version = array_shift($segments);
if ($version !== 'v1') {
    apiJson(['error' => 'API version not found'], 404);
}

$resource = array_shift($segments) ?? '';

try {
    switch ($resource) {
        case 'quotes':
            if ($segments) {
                sendQuote($req, routeId($segments, 'Quote'));
            }
            listQuotes($req);
            break;

        case 'orders':
            if ($segments) {
                sendOrder($req, routeId($segments, 'Order'));
            }
            listOrders($req);
            break;

        case 'tickets':
            if ($segments) {
                sendTicket($req, routeId($segments, 'Ticket'));
            }
            listTickets($req);
            break;

        case 'customers':
            if ($segments) {
                sendCustomer($req, routeId($segments, 'Customer'));
            }
            listCustomers($req);
            break;

        default:
            apiJson(['error' => 'Unknown resource: ' . $resource], 404);
    }
} catch (Throwable $e) {
    error_log('[api/v1] ' . $e->getMessage());
    apiJson(['error' => 'Internal server error'], 500);
}

// ---- Helpers ----

function routeId(array $segments, string $resourceLabel): int
{
    if (count($segments) !== 1 || !ctype_digit((string)$segments[0])) {
        apiJson(['error' => 'Endpoint not found'], 404);
    }

    $id = (int)$segments[0];
    if ($id <= 0) {
        apiJson(['error' => $resourceLabel . ' not found'], 404);
    }

    return $id;
}

function paginationMeta(array $req, int $total): array
{
    return [
        'total' => $total,
        'limit' => (int)$req['limit'],
        'offset' => (int)$req['offset'],
    ];
}

function validApiDate(?string $value): bool
{
    if ($value === null || $value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year);
}

function apiLike(string $value): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value) . '%';
}

function apiOrderStatuses(): array
{
    return ['pending', 'confirmed', 'shipped', 'delivered', 'cancelled'];
}

function apiTicketStatuses(): array
{
    return ['new', 'assigned', 'in_progress', 'waiting_customer', 'waiting_vendor', 'resolved', 'closed', 'cancelled'];
}

function apiTicketPriorities(): array
{
    return ['low', 'normal', 'high', 'critical'];
}

function apiTicketTypes(): array
{
    return ['incident', 'service_request'];
}

// ---- Quotes ----

function listQuotes(array $req): void
{
    $pdo = getDBConnection();
    $where = ['q.deleted_at IS NULL'];
    $params = [];

    $customerId = (int)($req['query']['customer_id'] ?? 0);
    if ($customerId > 0) {
        $where[] = 'q.customer_id = ?';
        $params[] = $customerId;
    }

    $status = apiFilter($req['query'], 'status');
    if ($status !== null && $status !== '') {
        $where[] = 'q.status = ?';
        $params[] = $status;
    }

    $userId = (int)($req['query']['user_id'] ?? 0);
    if ($userId > 0) {
        $where[] = 'q.user_id = ?';
        $params[] = $userId;
    }

    $search = apiFilter($req['query'], 'q') ?? apiFilter($req['query'], 'search');
    if ($search !== null && $search !== '') {
        $where[] = "(q.quote_no LIKE ? OR q.content LIKE ? OR q.notes LIKE ? OR c.company_name LIKE ? OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?)";
        $like = apiLike($search);
        array_push($params, $like, $like, $like, $like, $like);
    }

    $dateFrom = apiFilter($req['query'], 'date_from');
    if (validApiDate($dateFrom)) {
        $where[] = 'q.quote_date >= ?';
        $params[] = $dateFrom;
    }

    $dateTo = apiFilter($req['query'], 'date_to');
    if (validApiDate($dateTo)) {
        $where[] = 'q.quote_date <= ?';
        $params[] = $dateTo;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM quotes q LEFT JOIN customers c ON c.id = q.customer_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $limit = (int)$req['limit'];
    $offset = (int)$req['offset'];
    $sql = "SELECT q.id, q.quote_no, q.customer_id, c.company_name, c.first_name, c.last_name,
                   q.user_id, u.full_name AS user_name, q.quote_date, q.validity_date, q.status,
                   q.subtotal, q.total_discount, q.total_vat, q.grand_total, q.currency,
                   q.second_currency, q.exchange_rate, q.rate_date, q.rate_source, q.show_dual,
                   q.subtotal_second, q.total_vat_second, q.grand_total_second, q.notes, q.content,
                   q.revision_no, q.created_at, q.updated_at,
                   (SELECT COUNT(*) FROM quote_items qi WHERE qi.quote_id = q.id) AS item_count
            FROM quotes q
            LEFT JOIN customers c ON c.id = q.customer_id
            LEFT JOIN users u ON u.id = q.user_id
            $whereSql
            ORDER BY q.created_at DESC, q.id DESC
            LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    apiJson([
        'resource' => 'quotes',
        'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'meta' => paginationMeta($req, $total),
    ]);
}

function sendQuote(array $req, int $id): void
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare(
        "SELECT q.id, q.quote_no, q.customer_id, c.company_name, c.first_name, c.last_name,
                c.email AS customer_email, c.phone AS customer_phone,
                q.user_id, u.full_name AS user_name, q.quote_date, q.validity_date, q.status,
                q.subtotal, q.total_discount, q.total_vat, q.grand_total, q.currency,
                q.second_currency, q.exchange_rate, q.rate_date, q.rate_source, q.show_dual,
                q.subtotal_second, q.total_vat_second, q.grand_total_second, q.notes, q.content,
                q.frontpage_id, q.revision_no, q.created_at, q.updated_at
         FROM quotes q
         LEFT JOIN customers c ON c.id = q.customer_id
         LEFT JOIN users u ON u.id = q.user_id
         WHERE q.id = ? AND q.deleted_at IS NULL
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quote) {
        apiJson(['error' => 'Quote not found'], 404);
    }

    $itemStmt = $pdo->prepare(
        "SELECT id, quote_id, product_id, product_name, stock_code, product_description,
                currency, exchange_rate, unit_price, quantity, discount_rate, discount_amount,
                vat_rate, line_subtotal, line_vat, line_total, sort_order
         FROM quote_items
         WHERE quote_id = ?
         ORDER BY sort_order ASC, id ASC"
    );
    $itemStmt->execute([$id]);
    $quote['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    apiJson(['resource' => 'quote', 'data' => $quote]);
}

// ---- Orders ----

function listOrders(array $req): void
{
    $pdo = getDBConnection();
    $where = ['1=1'];
    $params = [];

    $status = apiFilter($req['query'], 'status');
    if ($status !== null && in_array($status, apiOrderStatuses(), true)) {
        $where[] = 'o.status = ?';
        $params[] = $status;
    }

    $customerId = (int)($req['query']['customer_id'] ?? 0);
    if ($customerId > 0) {
        $where[] = 'o.customer_id = ?';
        $params[] = $customerId;
    }

    $quoteId = (int)($req['query']['quote_id'] ?? 0);
    if ($quoteId > 0) {
        $where[] = 'o.quote_id = ?';
        $params[] = $quoteId;
    }

    $search = apiFilter($req['query'], 'q') ?? apiFilter($req['query'], 'search');
    if ($search !== null && $search !== '') {
        $where[] = "(o.order_no LIKE ? OR o.notes LIKE ? OR c.company_name LIKE ? OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE ? OR q.quote_no LIKE ?)";
        $like = apiLike($search);
        array_push($params, $like, $like, $like, $like, $like);
    }

    $dateFrom = apiFilter($req['query'], 'date_from');
    if (validApiDate($dateFrom)) {
        $where[] = 'o.order_date >= ?';
        $params[] = $dateFrom;
    }

    $dateTo = apiFilter($req['query'], 'date_to');
    if (validApiDate($dateTo)) {
        $where[] = 'o.order_date <= ?';
        $params[] = $dateTo;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM orders o
         LEFT JOIN customers c ON c.id = o.customer_id
         LEFT JOIN quotes q ON q.id = o.quote_id
         $whereSql"
    );
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $limit = (int)$req['limit'];
    $offset = (int)$req['offset'];
    $sql = "SELECT o.id, o.order_no, o.quote_id, q.quote_no, o.customer_id,
                   c.company_name, c.first_name, c.last_name, o.status,
                   o.total_amount, o.total_vat, o.grand_total, o.total_currency,
                   o.second_currency, o.exchange_rate, o.order_date, o.due_date,
                   o.notes, o.created_at, o.updated_at,
                   (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN quotes q ON q.id = o.quote_id
            $whereSql
            ORDER BY o.created_at DESC, o.id DESC
            LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    apiJson([
        'resource' => 'orders',
        'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'meta' => paginationMeta($req, $total),
    ]);
}

function sendOrder(array $req, int $id): void
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare(
        "SELECT o.id, o.order_no, o.quote_id, q.quote_no, o.customer_id,
                c.company_name, c.first_name, c.last_name, c.email AS customer_email,
                c.phone AS customer_phone, o.status, o.total_amount, o.total_vat,
                o.grand_total, o.total_currency, o.second_currency, o.exchange_rate,
                o.rate_date, o.rate_source, o.show_dual, o.subtotal_second,
                o.total_amount_second, o.total_vat_second, o.grand_total_second,
                o.order_date, o.due_date, o.notes, o.created_at, o.updated_at
         FROM orders o
         LEFT JOIN customers c ON c.id = o.customer_id
         LEFT JOIN quotes q ON q.id = o.quote_id
         WHERE o.id = ?
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        apiJson(['error' => 'Order not found'], 404);
    }

    $itemStmt = $pdo->prepare(
        "SELECT id, order_id, quote_item_id, product_id, product_name, product_code,
                quantity, delivered_quantity, unit_price, unit_currency, exchange_rate,
                discount_rate, discount_amount, vat_rate, line_total, sort_order
         FROM order_items
         WHERE order_id = ?
         ORDER BY sort_order ASC, id ASC"
    );
    $itemStmt->execute([$id]);
    $order['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    apiJson(['resource' => 'order', 'data' => $order]);
}

// ---- Tickets ----

function listTickets(array $req): void
{
    $pdo = getDBConnection();
    $where = ['1=1'];
    $params = [];

    $status = apiFilter($req['query'], 'status');
    if ($status !== null && $status !== '' && $status !== 'all') {
        if ($status === 'open') {
            $where[] = "t.status NOT IN ('resolved','closed','cancelled')";
        } elseif (in_array($status, apiTicketStatuses(), true)) {
            $where[] = 't.status = ?';
            $params[] = $status;
        }
    }

    $priority = apiFilter($req['query'], 'priority');
    if ($priority !== null && in_array($priority, apiTicketPriorities(), true)) {
        $where[] = 't.priority = ?';
        $params[] = $priority;
    }

    $customerId = (int)($req['query']['customer_id'] ?? 0);
    if ($customerId > 0) {
        $where[] = 't.customer_id = ?';
        $params[] = $customerId;
    }

    $assignedUserId = (int)($req['query']['assigned_user_id'] ?? 0);
    if ($assignedUserId > 0) {
        $where[] = 't.assigned_user_id = ?';
        $params[] = $assignedUserId;
    }

    $categoryId = (int)($req['query']['category_id'] ?? 0);
    if ($categoryId > 0) {
        $where[] = 't.category_id = ?';
        $params[] = $categoryId;
    }

    $ticketType = apiFilter($req['query'], 'ticket_type');
    if ($ticketType !== null && in_array($ticketType, apiTicketTypes(), true)) {
        $where[] = 't.ticket_type = ?';
        $params[] = $ticketType;
    }

    $search = apiFilter($req['query'], 'q') ?? apiFilter($req['query'], 'search');
    if ($search !== null && $search !== '') {
        $where[] = "(t.ticket_no LIKE ? OR t.subject LIKE ? OR t.description LIKE ? OR c.company_name LIKE ? OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE ?)";
        $like = apiLike($search);
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM tickets t LEFT JOIN customers c ON c.id = t.customer_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $limit = (int)$req['limit'];
    $offset = (int)$req['offset'];
    $sql = "SELECT t.id, t.ticket_no, t.customer_id, c.company_name, c.first_name, c.last_name,
                   t.subject, t.description, t.channel, t.ticket_type, t.category_id,
                   tc.name AS category_name, t.department, t.priority, t.impact, t.urgency,
                   t.status, t.assigned_user_id, u.full_name AS assignee_name, t.created_by,
                   t.first_response_at, t.resolved_at, t.closed_at, t.response_due_at,
                   t.resolve_due_at, t.sla_breached, t.resolution, t.billable,
                   t.created_at, t.updated_at
            FROM tickets t
            LEFT JOIN customers c ON c.id = t.customer_id
            LEFT JOIN ticket_categories tc ON tc.id = t.category_id
            LEFT JOIN users u ON u.id = t.assigned_user_id
            $whereSql
            ORDER BY t.created_at DESC, t.id DESC
            LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    apiJson([
        'resource' => 'tickets',
        'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'meta' => paginationMeta($req, $total),
    ]);
}

function sendTicket(array $req, int $id): void
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare(
        "SELECT t.id, t.ticket_no, t.customer_id, c.company_name, c.first_name, c.last_name,
                c.email AS customer_email, c.phone AS customer_phone, t.device_id, t.contact_id,
                t.subject, t.description, t.channel, t.ticket_type, t.category_id,
                tc.name AS category_name, t.department, t.priority, t.impact, t.urgency,
                t.priority_source, t.status, t.assigned_user_id, u.full_name AS assignee_name,
                t.created_by, t.first_response_at, t.resolved_at, t.closed_at,
                t.response_due_at, t.resolve_due_at, t.sla_breached, t.sla_response_breached,
                t.resolution, t.billable, t.labor_hours, t.labor_rate, t.created_at, t.updated_at
         FROM tickets t
         LEFT JOIN customers c ON c.id = t.customer_id
         LEFT JOIN ticket_categories tc ON tc.id = t.category_id
         LEFT JOIN users u ON u.id = t.assigned_user_id
         WHERE t.id = ?
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$ticket) {
        apiJson(['error' => 'Ticket not found'], 404);
    }

    $eventStmt = $pdo->prepare(
        "SELECT e.id, e.type, e.message, e.old_value, e.new_value, e.is_internal,
                e.user_id, u.full_name AS user_name, e.created_at
         FROM ticket_events e
         LEFT JOIN users u ON u.id = e.user_id
         WHERE e.ticket_id = ?
         ORDER BY e.created_at ASC, e.id ASC"
    );
    $eventStmt->execute([$id]);
    $ticket['events'] = $eventStmt->fetchAll(PDO::FETCH_ASSOC);

    apiJson(['resource' => 'ticket', 'data' => $ticket]);
}

// ---- Customers ----

function listCustomers(array $req): void
{
    $pdo = getDBConnection();
    $where = ['1=1'];
    $params = [];

    $active = apiFilter($req['query'], 'active');
    if ($active !== null && $active !== '') {
        $where[] = 'is_active = ?';
        $params[] = $active === '1' ? 1 : 0;
    }

    $search = apiFilter($req['query'], 'q') ?? apiFilter($req['query'], 'search');
    if ($search !== null && $search !== '') {
        $where[] = "(company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR phone LIKE ?)";
        $like = apiLike($search);
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM customers $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $limit = (int)$req['limit'];
    $offset = (int)$req['offset'];
    $sql = "SELECT id, customer_type, company_name, tax_no, first_name, last_name,
                   email, phone, is_active, created_at
            FROM customers
            $whereSql
            ORDER BY company_name, first_name, id
            LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    apiJson([
        'resource' => 'customers',
        'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'meta' => paginationMeta($req, $total),
    ]);
}

function sendCustomer(array $req, int $id): void
{
    $pdo = getDBConnection();
    $stmt = $pdo->prepare(
        "SELECT id, customer_type, company_name, tax_office, tax_no, first_name, last_name,
                tc_no, address, city, district, phone, email, contact_person, is_active,
                created_at, updated_at
         FROM customers
         WHERE id = ?
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        apiJson(['error' => 'Customer not found'], 404);
    }

    apiJson(['resource' => 'customer', 'data' => $customer]);
}
