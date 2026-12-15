<?php
/**
 * Compatibility entry point.
 *
 * All migration and ledger logic lives in crm/sql/run_migration.php so both
 * commands use the same checksums and the same `migrations` table.
 *
 * Usage:
 *   php run_migration.php crm/sql/migrate_016_stock_audit_triggers.sql
 */

require __DIR__ . '/crm/sql/run_migration.php';
