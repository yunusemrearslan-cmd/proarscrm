-- ============================================================
-- Proars CRM - Migration 051: SatınAlım PO exchange_rate snapshot
-- ============================================================
-- Exchange rate snapshot for multi-currency purchase orders.
-- Filled at PO save time the same way quotes already do it.
-- Idempotent: ADD COLUMN IF NOT EXISTS.
-- Run with:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_051_purchase_exchange_rate.sql
--   or: php crm/sql/run_migration.php crm/sql/migrate_051_purchase_exchange_rate.sql
-- -----------------------------------------------------------
ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS exchange_rate decimal(10,6) NULL DEFAULT NULL AFTER currency;