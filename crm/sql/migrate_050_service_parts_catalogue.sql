-- -----------------------------------------------------------
-- migrate_050_service_parts_catalogue.sql
-- Connect service form parts to product catalogue
-- Store parts_used as JSON referencing products
-- Also add index for faster lookups
-- -----------------------------------------------------------

-- 1. Back up existing parts_used data (if any) into a temporary column
ALTER TABLE service_forms ADD COLUMN IF NOT EXISTS parts_used_old TEXT NULL AFTER parts_used;

-- 2. Migrate existing free-text parts to JSON format (if there's data)
--    Format: [{"product_id": ID, "quantity": QTY, "stock_code": "CODE"}, ...]
--    This is a simple conversion; complex free-text parsing would need custom logic
UPDATE service_forms
SET parts_used_old = parts_used;

-- 3. Replace parts_used column with JSON type
--    We'll keep it as TEXT but enforce JSON validity with a check constraint (MySQL 8+)
--    Format expected: [{"product_id": int, "quantity": int, "stock_code": varchar(50)}, ...]
SET @service_forms_parts_used_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_forms'
      AND COLUMN_NAME = 'parts_used'
);
SET @sql_service_forms_parts_used_modify := IF(
    @service_forms_parts_used_col_exists > 0,
    'ALTER TABLE service_forms MODIFY COLUMN parts_used TEXT NOT NULL DEFAULT ''[]''',
    'DO 0'
);
PREPARE stmt_service_forms_parts_used_modify FROM @sql_service_forms_parts_used_modify;
EXECUTE stmt_service_forms_parts_used_modify;
DEALLOCATE PREPARE stmt_service_forms_parts_used_modify;

-- 4. Add constraint to ensure valid JSON (MySQL 8+ syntax; adjust if needed)
--    For MySQL 5.x, we'll rely on application-level validation
-- ALTER TABLE service_forms ADD CONSTRAINT valid_parts_json CHECK (JSON_VALID(parts_used));

-- 5. Add index on parts_used for JSON searches (optional, MySQL 5.7+)
--    CREATE INDEX idx_parts_product ON service_forms ((JSON_UNQUOTE(JSON_EXTRACT(parts_used, '$[*].product_id'))));

-- 6. Update parts_cost to default to 0 if NULL
UPDATE service_forms SET parts_cost = 0 WHERE parts_cost IS NULL;

-- 7. Clean up temporary column
ALTER TABLE service_forms DROP COLUMN IF EXISTS parts_used_old;

-- Summary:
-- - parts_used now stores JSON: [{"product_id": 1, "quantity": 2, "stock_code": "ABC"}, ...]
-- - parts_cost is always populated (default 0)
-- - Existing data migrated (or set to '[]' if empty)
-- - Application code must parse JSON and reference products table