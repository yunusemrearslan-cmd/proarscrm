-- ============================================================
-- Rollback for migrate_128_calls_module.sql
-- Drops all tables created and reverses changes
-- ============================================================

-- Drop tables created in migration
DROP TABLE IF EXISTS `call_participants`;
DROP TABLE IF EXISTS `call_events`;
DROP TABLE IF EXISTS `call_notes`;
DROP TABLE IF EXISTS `calls`;
DROP TABLE IF EXISTS `call_outcomes`;

-- Remove added column from activities table
ALTER TABLE `activities` DROP COLUMN IF EXISTS `call_id`;

-- Remove module entries created in migration
DELETE FROM `app_modules` WHERE `module_key` IN ('crm.calls', 'itsm.calls');

-- Drop unique indexes from calls table if they exist
ALTER TABLE `calls` DROP INDEX IF EXISTS `uq_calls_no`;
ALTER TABLE `calls` DROP INDEX IF EXISTS `uq_calls_provider_call`;

-- Remove temporary columns added by migration
ALTER TABLE `activities` DROP COLUMN IF EXISTS `linked_type`;
