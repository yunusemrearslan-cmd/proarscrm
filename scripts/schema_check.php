<?php
/**
 * Proars CRM - read-only schema check for core tables and columns.
 *
 * Covers the tables that core sales, purchasing, ITSM and access flows need.
 * Optional module tables (mail, AI logs) are not part of this check.
 * It only reads information_schema and never writes to the database.
 *
 * Usage: php scripts/schema_check.php
 * Exit code 0 = all checks passed, 1 = one or more mismatches found.
 * Uses the app connection settings (crm/config/local.php or CRM_DB_* variables).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php scripts/schema_check.php\n";
        exit(0);
    }
    fwrite(STDERR, "Unknown option: {$arg}\n");
    exit(2);
}

$dbReady = false;
register_shutdown_function(static function () use (&$dbReady): void {
    if (!$dbReady) {
        fwrite(STDERR, "Schema check failed: database connection is not configured or unavailable.\n");
        exit(1);
    }
});

require_once dirname(__DIR__) . '/crm/config/database.php';
$pdo = getDBConnection();
$dbReady = true;

/**
 * columns: required columns used by core flows.
 * enums: required enum values per column. Extra database values are allowed.
 */
$schema = [
    // Sales, purchase and invoices
    'invoices' => [
        'columns' => [
            'id', 'invoice_no', 'order_id', 'po_id', 'customer_id', 'status', 'match_status',
            'payment_status', 'total_amount', 'total_vat', 'grand_total', 'total_currency',
            'issue_date', 'invoice_date', 'due_date', 'paid_at', 'released_by', 'released_at',
            'release_reason', 'created_at', 'updated_at',
        ],
        'enums' => ['status' => ['draft', 'sent', 'paid', 'partial', 'overdue', 'cancelled']],
    ],
    'invoice_items' => [
        'columns' => [
            'id', 'invoice_id', 'po_item_id', 'product_id', 'product_name',
            'ordered_quantity', 'ordered_unit_price', 'ordered_currency', 'ordered_line_total',
            'invoiced_quantity', 'invoiced_unit_price', 'invoiced_currency', 'invoiced_line_total',
            'match_status',
        ],
        'enums' => ['match_status' => ['matched', 'partial', 'unmatched', 'overpayment']],
    ],
    'purchase_orders' => [
        'columns' => [
            'id', 'po_no', 'customer_id', 'supplier_name', 'status', 'order_date', 'currency',
            'exchange_rate', 'total_amount', 'total_vat', 'grand_total', 'approval_status',
            'approved_by', 'approved_at', 'goods_receipt_no', 'received_at', 'deleted_at',
            'created_at', 'updated_at',
        ],
        'enums' => [
            'status' => ['pending', 'pending_approval', 'confirmed', 'received', 'cancelled'],
            'approval_status' => ['pending_approval', 'approved', 'received', 'cancelled'],
        ],
    ],
    'purchase_order_items' => [
        'columns' => [
            'id', 'po_id', 'product_id', 'product_name', 'quantity', 'received_quantity',
            'unit_price', 'currency', 'vat_rate', 'line_total', 'sort_order',
        ],
    ],
    'orders' => [
        'columns' => [
            'id', 'order_no', 'customer_id', 'status', 'total_amount', 'total_vat', 'grand_total',
            'total_currency', 'order_date', 'due_date', 'created_at', 'updated_at',
        ],
    ],
    'customers' => [
        'columns' => [
            'id', 'customer_type', 'company_name', 'first_name', 'last_name', 'email',
            'is_active', 'created_at', 'updated_at',
        ],
    ],

    // IT SM
    'tickets' => [
        'columns' => [
            'id', 'ticket_no', 'customer_id', 'subject', 'description', 'channel', 'ticket_type',
            'category_id', 'department', 'priority', 'impact', 'urgency', 'priority_source', 'status',
            'assigned_user_id', 'problem_id', 'change_id', 'cmdb_item_id', 'first_response_at',
            'resolved_at', 'closed_at', 'response_due_at', 'resolve_due_at', 'sla_breached',
            'sla_response_breached', 'sla_breached_at', 'sla_warned_at', 'sla_paused_at',
            'sla_paused_seconds', 'created_at', 'updated_at',
        ],
        'enums' => [
            'status' => ['new', 'assigned', 'in_progress', 'waiting_customer', 'waiting_vendor', 'resolved', 'closed', 'cancelled'],
            'priority' => ['low', 'normal', 'high', 'critical'],
            'priority_source' => ['manual', 'matrix'],
            'channel' => ['phone', 'email', 'portal', 'onsite', 'internal'],
        ],
    ],
    'sla_policies' => ['columns' => ['id', 'priority', 'response_minutes', 'resolve_minutes']],
    'sla_events' => [
        'columns' => ['id', 'ticket_id', 'event_type', 'detail', 'created_at'],
        'enums' => ['event_type' => ['calculated', 'paused', 'resumed', 'warning', 'response_breach', 'resolve_breach', 'escalated', 'notified']],
    ],
    'itsm_priority_matrix' => ['columns' => ['id', 'impact', 'urgency', 'priority']],
    'ticket_events' => [
        'columns' => ['id', 'ticket_id', 'user_id', 'type', 'message', 'old_value', 'new_value', 'is_internal', 'created_at'],
        'enums' => ['type' => ['create', 'note', 'status', 'assign', 'mail', 'time', 'resolve', 'field', 'escalation', 'relation', 'ai', 'sla']],
    ],
    'ticket_escalations' => [
        'columns' => ['id', 'ticket_id', 'level', 'level_label', 'recipient_user_id', 'recipient_email', 'status', 'note', 'created_at'],
    ],
    'problems' => [
        'columns' => [
            'id', 'problem_no', 'title', 'status', 'priority', 'impact', 'urgency',
            'is_known_error', 'root_cause', 'workaround', 'resolution', 'customer_id',
            'cmdb_item_id', 'assigned_user_id', 'created_by', 'resolved_at', 'created_at', 'updated_at',
        ],
        'enums' => ['status' => ['open', 'investigating', 'known_error', 'resolved', 'closed']],
    ],
    'problem_tickets' => ['columns' => ['problem_id', 'ticket_id', 'link_type', 'created_at']],
    'changes' => [
        'columns' => [
            'id', 'change_no', 'title', 'status', 'change_type', 'risk', 'impact', 'urgency',
            'priority', 'problem_id', 'ticket_id', 'assigned_user_id', 'scheduled_start',
            'scheduled_end', 'implemented_at', 'created_by', 'created_at', 'updated_at',
        ],
        'enums' => ['status' => ['draft', 'assessment', 'approval', 'implementing', 'review', 'done', 'cancelled']],
    ],
    'kb_articles' => [
        'columns' => [
            'id', 'article_no', 'title', 'summary', 'content', 'category', 'tags', 'status',
            'visibility', 'module_scope', 'author_id', 'view_count', 'created_at', 'updated_at', 'published_at',
        ],
        'enums' => ['status' => ['draft', 'review', 'published', 'archived']],
    ],
    'kb_links' => [
        'columns' => ['id', 'article_id', 'entity_type', 'entity_id', 'link_type', 'created_by', 'created_at'],
        'enums' => ['entity_type' => ['ticket', 'problem', 'change', 'cmdb']],
    ],
    'cmdb_items' => [
        'columns' => [
            'id', 'ci_no', 'name', 'ci_type', 'status', 'environment', 'criticality',
            'customer_id', 'device_id', 'location', 'notes', 'created_by', 'created_at', 'updated_at',
        ],
    ],
    'departments' => ['columns' => ['id', 'name', 'code', 'is_active']],
    'ticket_categories' => ['columns' => ['id', 'name', 'sort_order', 'is_active']],

    // Shared access and settings
    'users' => [
        'columns' => [
            'id', 'username', 'email', 'password', 'full_name', 'role', 'department_id',
            'manager_id', 'is_active', 'last_login', 'created_at', 'updated_at',
        ],
        'enums' => ['role' => ['admin', 'manager', 'user']],
    ],
    'settings' => ['columns' => ['id', 'setting_key', 'setting_value', 'setting_group', 'updated_at']],
    'app_modules' => ['columns' => ['module_key', 'label', 'scope', 'sort_order', 'is_enabled']],
    'user_module_permissions' => [
        'columns' => ['user_id', 'module_key', 'access', 'updated_at'],
        'enums' => ['access' => ['none', 'view', 'manage']],
    ],
];

function enumValues(string $columnType): ?array
{
    if (!preg_match('/^enum\((.*)\)$/is', trim($columnType), $m)) {
        return null;
    }
    if (!preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $values)) {
        return [];
    }
    return array_map(static fn(string $v): string => stripslashes($v), $values[1]);
}

echo "=== Proars CRM schema check (read-only) ===\n";

$tableNames = array_keys($schema);
$placeholders = implode(',', array_fill(0, count($tableNames), '?'));

try {
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
    );
    $stmt->execute($tableNames);
    $columns = [];
    foreach ($stmt->fetchAll() as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = (string)$row['COLUMN_TYPE'];
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Schema check failed: database query error: " . $e->getMessage() . "\n");
    exit(1);
}

echo "Database: {$dbName}\n\n";

$passed = 0;
$failed = 0;

function result(bool $ok, string $label, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-48s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

foreach ($schema as $table => $definition) {
    $actualColumns = array_keys($columns[$table] ?? []);
    if ($actualColumns === []) {
        result(false, "table {$table}", 'missing table');
        continue;
    }

    $requiredColumns = $definition['columns'] ?? [];
    $missing = array_values(array_diff($requiredColumns, $actualColumns));
    result(
        $missing === [],
        "table {$table}",
        $missing === [] ? count($requiredColumns) . ' core column(s)' : 'missing column(s): ' . implode(', ', $missing)
    );

    foreach ($definition['enums'] ?? [] as $column => $requiredValues) {
        $label = "enum {$table}.{$column}";
        $columnType = $columns[$table][$column] ?? null;
        if ($columnType === null) {
            result(false, $label, 'column missing');
            continue;
        }
        $actualValues = enumValues($columnType);
        if ($actualValues === null) {
            result(false, $label, 'column is not an enum: ' . $columnType);
            continue;
        }
        $missingValues = array_values(array_diff($requiredValues, $actualValues));
        result(
            $missingValues === [],
            $label,
            $missingValues === [] ? count($requiredValues) . ' required value(s)' : 'missing value(s): ' . implode(', ', $missingValues)
        );
    }
}

echo "\n=== Summary ===\n";
echo "PASS: {$passed}, FAIL: {$failed}\n";
exit($failed === 0 ? 0 : 1);
