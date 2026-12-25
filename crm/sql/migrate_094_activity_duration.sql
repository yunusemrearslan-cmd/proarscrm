-- -----------------------------------------------------------
-- 094 – Add duration field to activities and auto-time-entry
-- -----------------------------------------------------------
-- Run:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_094_activity_duration.sql
-- -----------------------------------------------------------

-- 1️⃣ Add duration_minutes column to activities
ALTER TABLE activities
    ADD COLUMN IF NOT EXISTS duration_minutes INT(11) NOT NULL DEFAULT 0 AFTER rate;

-- 2️⃣ Index for quick lookup
CREATE INDEX IF NOT EXISTS idx_activity_duration ON activities (duration_minutes);
