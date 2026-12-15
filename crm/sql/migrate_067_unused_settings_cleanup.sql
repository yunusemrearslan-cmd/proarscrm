-- migrate_067: Remove unused settings that were seeded but never consumed
-- high_risk_delay_pct and auto_archive_old_pos are no longer referenced in the codebase
DELETE FROM settings WHERE setting_key IN ('high_risk_delay_pct', 'auto_archive_old_pos');

-- Idempotent: DELETE safe to run multiple times