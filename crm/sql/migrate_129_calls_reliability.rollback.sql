-- ============================================================
-- Rollback for migrate_129_calls_reliability.sql
-- Drops all columns and indexes added by this migration
-- ============================================================

-- Drop added columns from calls table
ALTER TABLE `calls` DROP COLUMN IF EXISTS `provider_uniqueid`;
ALTER TABLE `calls` DROP COLUMN IF EXISTS `agent_channel_id`;
ALTER TABLE `calls` DROP COLUMN IF EXISTS `originate_action_id`;

-- Drop added indexes from calls table
ALTER TABLE `calls` DROP INDEX IF EXISTS `idx_calls_provider_uniqueid`;
ALTER TABLE `calls` DROP INDEX IF EXISTS `idx_calls_originate_action`;

-- Drop added column from call_participants table
ALTER TABLE `call_participants` DROP COLUMN IF EXISTS `bridge_id`;

-- Drop unique key from user_telephony table
ALTER TABLE `user_telephony` DROP INDEX IF EXISTS `uq_user_telephony_extension`;
