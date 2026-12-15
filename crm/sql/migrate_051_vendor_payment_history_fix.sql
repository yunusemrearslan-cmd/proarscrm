-- migration_051: Fix vw_vendor_payment_history join path
-- The view previously joined purchase_orders.id to invoices.order_id (unrelated id spaces),
-- causing incorrect matches. This migration rewrites the view to use the proper path:
-- purchase_orders  → purchase_order_items (po_item_id)  → invoice_items (invoice_id)  → invoices.
--
DROP VIEW IF EXISTS `vw_vendor_payment_history`;
CREATE OR REPLACE
VIEW `vw_vendor_payment_history` AS
SELECT
    `po`.`id` AS `po_id`,
    `po`.`po_no` AS `po_number`,
    `po`.`status` AS `po_status`,
    `po`.`order_date` AS `po_date`,
    `po`.`supplier_name` AS `vendor_name`,
    `inv`.`id` AS `invoice_id`,
    `inv`.`invoice_no` AS `invoice_number`,
    `inv`.`total_amount` AS `invoice_amount`,
    `inv`.`total_currency` AS `currency`,
    `inv`.`status` AS `payment_status`,
    `inv`.`paid_at` AS `payment_date`,
    TO_DAYS(`inv`.`issue_date`) - TO_DAYS(`po`.`order_date`) AS `days_to_invoice`,
    TO_DAYS(COALESCE(`inv`.`paid_at`, CURDATE())) - TO_DAYS(`inv`.`issue_date`) AS `days_to_payment`,
    CASE
        WHEN `inv`.`status` = 'paid' THEN 'paid'
        WHEN `inv`.`status` = 'overdue' THEN '30_days_overdue'
        WHEN `inv`.`status` IN ('draft','sent','partial')
            AND `inv`.`due_date` < CURDATE() - INTERVAL 30 DAY THEN '30_days_overdue'
        WHEN `inv`.`status` IN ('draft','sent','partial')
            AND `inv`.`due_date` < CURDATE() THEN 'overdue'
        ELSE 'pending'
    END AS `payment_reminder_flag`
FROM
    (`purchase_orders` `po`
    JOIN `purchase_order_items` `poi` ON `poi`.`po_id` = `po`.`id`)
    JOIN `invoice_items` `ii` ON `ii`.`po_item_id` = `poi`.`id`
    JOIN `invoices` `inv` ON `inv`.`id` = `ii`.`invoice_id`
WHERE
    `po`.`deleted_at` IS NULL
GROUP BY
    `po`.`id`,
    `po`.`po_no`,
    `po`.`status`,
    `po`.`order_date`,
    `po`.`supplier_name`,
    `inv`.`id`,
    `inv`.`invoice_no`,
    `inv`.`total_amount`,
    `inv`.`total_currency`,
    `inv`.`status`,
    `inv`.`paid_at`,
    `inv`.`issue_date`,
    `inv`.`due_date`
ORDER BY
    CASE
        WHEN `inv`.`status` IN ('overdue','draft','sent','partial')
            AND `inv`.`due_date` < CURDATE() - INTERVAL 30 DAY THEN 1
        WHEN `inv`.`status` IN ('draft','sent','partial') THEN 2
        ELSE 3
    END,
    `po`.`order_date` DESC;