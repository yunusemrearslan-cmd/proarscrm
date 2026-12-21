/*
 * Remove legacy schema_version table — one source of truth is schema_migrations only.
 * This table was the old migration ledger before schema_migrations was introduced.
 * Dropping it does not affect any running migrations; all entries were migrated
 * to schema_migrations during the upgrade (see run_migration.php crm_ensure_schema_migrations).
 */

DROP TABLE IF EXISTS `schema_version`;