-- Teklif durum kodları dinamik (quote_statuses) olduğu için status alanını
-- varchar(50) yapar; kâr eşiği altındaki teklifler için pending_approval
-- durumunu ekler.
SET @quotes_status_col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'quotes'
      AND COLUMN_NAME = 'status'
);
SET @sql_quotes_status_modify := IF(
    @quotes_status_col_exists > 0,
    "ALTER TABLE `quotes` MODIFY COLUMN `status` VARCHAR(50) NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE stmt_quotes_status_modify FROM @sql_quotes_status_modify;
EXECUTE stmt_quotes_status_modify;
DEALLOCATE PREPARE stmt_quotes_status_modify;

INSERT INTO `quote_statuses` (`code`, `label`, `badge`, `icon`, `sort_order`)
SELECT 'pending_approval', 'Kâr Kontrolü için Onay Bekliyor', 'warning', 'bi-hourglass-half', 6
WHERE NOT EXISTS (SELECT 1 FROM `quote_statuses` WHERE `code` = 'pending_approval');
