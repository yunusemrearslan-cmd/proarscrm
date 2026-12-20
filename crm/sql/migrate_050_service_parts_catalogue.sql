-- -----------------------------------------------------------
-- migrate_050_service_parts_catalogue.sql
-- Connect service form parts to product catalogue
-- Store parts_used as JSON referencing products
-- -----------------------------------------------------------

-- parts_used now stores JSON: [{"product_id": 1, "quantity": 2, "stock_code": "ABC"}, ...]
-- parts_cost is always populated (default 0)
-- Application code must parse JSON and reference products table

-- Replace parts_used column default with empty JSON array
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

-- Ensure parts_cost is never NULL
UPDATE service_forms SET parts_cost = 0 WHERE parts_cost IS NULL;