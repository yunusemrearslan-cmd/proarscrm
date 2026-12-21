-- ============================================================
-- 027 — Revert FULLTEXT search indexes (restore LIKE-only)
-- ============================================================
-- This migration drops the FULLTEXT/ search indexes that were
-- added by the original migration 027. The search.php codebase
-- has been reverted to LIKE-only (see search.php), so these
-- indexes are no longer needed.
--
-- Running: php crm/sql/run_migration.php migrate_027_revert_fulltext_search.sql
-- Rollback: see run_migration.php down command for rollback support.
-- ------------------------------------------------------------

-- Drop search indexes from customers table
ALTER TABLE customers DROP INDEX idx_customers_search;

-- Drop search indexes from quotes table
ALTER TABLE quotes DROP INDEX idx_quotes_search;

-- Drop search indexes from purchase_orders table
ALTER TABLE purchase_orders DROP INDEX idx_pos_search;

-- Drop search indexes from tickets table
ALTER TABLE tickets DROP INDEX idx_tickets_search;

-- Drop search indexes from calls table
ALTER TABLE calls DROP INDEX idx_calls_search;

-- Drop search indexes from orders table
ALTER TABLE orders DROP INDEX idx_orders_search;

-- Drop search indexes from field_jobs table
ALTER TABLE field_jobs DROP INDEX idx_field_jobs_search;

-- Drop search indexes from customer_devices table
ALTER TABLE customer_devices DROP INDEX idx_devices_search;

-- Note: Regular B-tree indexes (exact-match) from migrate_130
-- remain in place and are unaffected by this migration.