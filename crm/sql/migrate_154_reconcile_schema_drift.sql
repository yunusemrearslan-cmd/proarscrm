-- Reconcile proars_crm schema drift with the migration baseline.
-- Adds missing columns and indexes before refreshing dependent views.

ALTER TABLE `activities` ADD COLUMN `call_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `activities` ADD COLUMN `duration_minutes` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `activities` ADD COLUMN `start_time` time DEFAULT NULL;
ALTER TABLE `activities` ADD COLUMN `end_time` time DEFAULT NULL;
ALTER TABLE `activities` ADD KEY `idx_activity_duration` (`duration_minutes`);

ALTER TABLE `customer_devices` ADD KEY `idx_customer_devices_brand` (`brand`);
ALTER TABLE `customer_devices` ADD KEY `idx_customer_devices_model` (`model`);
ALTER TABLE `customer_devices` ADD KEY `idx_customer_devices_serial_no` (`serial_no`);

ALTER TABLE `customers` ADD KEY `idx_customers_company_name` (`company_name`);
ALTER TABLE `customers` ADD KEY `idx_customers_first_name` (`first_name`);
ALTER TABLE `customers` ADD KEY `idx_customers_last_name` (`last_name`);
ALTER TABLE `customers` ADD KEY `idx_customer_deleted` (`deleted_at`);

ALTER TABLE `field_jobs` ADD KEY `idx_field_jobs_job_no` (`job_no`);

ALTER TABLE `invoices` ADD COLUMN `payment_method` varchar(50) DEFAULT NULL;
ALTER TABLE `invoices` ADD COLUMN `released_by` int(10) unsigned DEFAULT NULL;
ALTER TABLE `invoices` ADD COLUMN `released_at` datetime DEFAULT NULL;
ALTER TABLE `invoices` ADD COLUMN `release_reason` varchar(100) DEFAULT NULL;

ALTER TABLE `mail_accounts` ADD COLUMN `user_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `sent_folder` varchar(100) NOT NULL DEFAULT 'Sent';
ALTER TABLE `mail_accounts` ADD COLUMN `sync_sent` tinyint(1) NOT NULL DEFAULT 1;
ALTER TABLE `mail_accounts` ADD COLUMN `last_sent_uid` bigint(20) unsigned NOT NULL DEFAULT 0;
ALTER TABLE `mail_accounts` ADD COLUMN `sent_uidvalidity` int(10) unsigned NOT NULL DEFAULT 0;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_host` varchar(190) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_port` smallint(5) unsigned DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_encryption` enum('ssl','tls','none') DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_username` varchar(190) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_password` varchar(255) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `smtp_from_email` varchar(190) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `signature_html` text DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `auth_type` enum('password','oauth') NOT NULL DEFAULT 'password';
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_provider` varchar(20) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_client_id` varchar(190) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_client_secret` varchar(255) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_refresh_token` varchar(512) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_access_token` varchar(512) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_expires_at` datetime DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `oauth_scope` varchar(255) DEFAULT NULL;
ALTER TABLE `mail_accounts` ADD COLUMN `is_default` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `mail_accounts` ADD COLUMN `sync_interval_minutes` smallint(5) unsigned NOT NULL DEFAULT 5;
ALTER TABLE `mail_accounts` ADD COLUMN `error_count` int(10) unsigned NOT NULL DEFAULT 0;

ALTER TABLE `mail_outbox` ADD COLUMN `resent_at` datetime DEFAULT NULL;

ALTER TABLE `order_items` ADD COLUMN `delivered_quantity` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `order_items` ADD COLUMN `unit_price_base` decimal(14,4) NOT NULL DEFAULT 0.0000;
ALTER TABLE `order_items` ADD COLUMN `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000;
ALTER TABLE `order_items` ADD KEY `idx_order_items_delivered` (`order_id`,`delivered_quantity`);

ALTER TABLE `orders` ADD COLUMN `second_currency` varchar(5) DEFAULT NULL;
ALTER TABLE `orders` ADD COLUMN `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000;
ALTER TABLE `orders` ADD COLUMN `rate_date` date DEFAULT NULL;
ALTER TABLE `orders` ADD COLUMN `rate_source` varchar(10) NOT NULL DEFAULT 'manual';
ALTER TABLE `orders` ADD COLUMN `show_dual` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `orders` ADD COLUMN `subtotal_second` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `orders` ADD COLUMN `total_amount_second` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `orders` ADD COLUMN `total_vat_second` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `orders` ADD COLUMN `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `orders` ADD COLUMN `grand_total_second` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `orders` ADD COLUMN `deleted_at` datetime DEFAULT NULL;
ALTER TABLE `orders` ADD KEY `idx_orders_order_no` (`order_no`);
ALTER TABLE `orders` ADD KEY `idx_order_deleted` (`deleted_at`);

ALTER TABLE `products` ADD COLUMN `reserved_quantity` int(10) unsigned NOT NULL DEFAULT 0;
ALTER TABLE `products` ADD COLUMN `warranty_start` date DEFAULT NULL;
ALTER TABLE `products` ADD COLUMN `warranty_end` date DEFAULT NULL;
ALTER TABLE `products` ADD COLUMN `preferred_vendor_name` varchar(100) DEFAULT NULL;
ALTER TABLE `products` ADD COLUMN `lead_time_days` int(10) unsigned DEFAULT 0;
ALTER TABLE `products` ADD COLUMN `last_purchase_price` decimal(12,2) DEFAULT 0.00;
ALTER TABLE `products` ADD KEY `idx_products_preferred_vendor` (`preferred_vendor_name`);
ALTER TABLE `products` ADD KEY `idx_product_reserved` (`reserved_quantity`);

ALTER TABLE `purchase_orders` ADD COLUMN `exchange_rate` decimal(10,6) DEFAULT NULL;
ALTER TABLE `purchase_orders` ADD COLUMN `rate_source` varchar(10) NOT NULL DEFAULT 'manual';
ALTER TABLE `purchase_orders` ADD COLUMN `rate_date` date DEFAULT NULL;
ALTER TABLE `purchase_orders` ADD COLUMN `grand_total_base` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `purchase_orders` ADD COLUMN `received_at` datetime DEFAULT NULL;
ALTER TABLE `purchase_orders` ADD KEY `idx_purchase_orders_grn` (`goods_receipt_no`);
ALTER TABLE `purchase_orders` ADD KEY `idx_purchase_orders_po_no` (`po_no`);
ALTER TABLE `purchase_orders` ADD KEY `idx_purchase_orders_received_at` (`received_at`);
ALTER TABLE `purchase_orders` ADD KEY `idx_purchase_orders_supplier_name` (`supplier_name`);

ALTER TABLE `quote_revisions` ADD COLUMN `second_currency` varchar(5) DEFAULT NULL;
ALTER TABLE `quote_revisions` ADD COLUMN `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000;

ALTER TABLE `quotes` ADD KEY `idx_quotes_quote_no` (`quote_no`);
ALTER TABLE `quotes` ADD KEY `idx_quote_deleted` (`deleted_at`);

ALTER TABLE `service_forms` ADD KEY `idx_service_forms_invoiced` (`status`,`customer_id`,`created_at`);

ALTER TABLE `tickets` ADD COLUMN `ticket_type` enum('incident','service_request') NOT NULL DEFAULT 'incident';
ALTER TABLE `tickets` ADD COLUMN `department` varchar(100) DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `impact` tinyint(3) unsigned NOT NULL DEFAULT 2;
ALTER TABLE `tickets` ADD COLUMN `urgency` tinyint(3) unsigned NOT NULL DEFAULT 2;
ALTER TABLE `tickets` ADD COLUMN `priority_source` enum('manual','matrix') NOT NULL DEFAULT 'matrix';
ALTER TABLE `tickets` ADD COLUMN `problem_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `change_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `cmdb_item_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `sla_response_breached` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `tickets` ADD COLUMN `sla_breached_at` datetime DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `sla_warned_at` datetime DEFAULT NULL;
ALTER TABLE `tickets` ADD COLUMN `labor_hours` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `tickets` ADD COLUMN `labor_rate` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `tickets` ADD KEY `idx_tickets_subject` (`subject`(100));
ALTER TABLE `tickets` ADD KEY `idx_tickets_ticket_no` (`ticket_no`);
ALTER TABLE `tickets` ADD KEY `idx_ticket_deleted` (`deleted_at`);
ALTER TABLE `tickets` ADD KEY `idx_ticket_labor` (`labor_hours`,`labor_rate`,`billable`);
ALTER TABLE `tickets` ADD KEY `idx_t_change` (`change_id`);
ALTER TABLE `tickets` ADD KEY `idx_t_cmdb` (`cmdb_item_id`);
ALTER TABLE `tickets` ADD KEY `idx_t_problem` (`problem_id`);
ALTER TABLE `tickets` ADD KEY `idx_t_type` (`ticket_type`);

ALTER TABLE `users` ADD COLUMN `department_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN `manager_id` int(10) unsigned DEFAULT NULL;
ALTER TABLE `users` ADD KEY `idx_users_department` (`department_id`);
ALTER TABLE `users` ADD KEY `idx_users_manager` (`manager_id`);

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_monthly_purchasing_analysis` AS select year(`po`.`order_date`) AS `purchase_year`,month(`po`.`order_date`) AS `purchase_month`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `orders_count`,sum(`po`.`grand_total`) AS `monthly_total` from `purchase_orders` `po` where `po`.`status` = 'received' and `po`.`deleted_at` is null group by year(`po`.`order_date`),month(`po`.`order_date`),`po`.`currency`;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_outstanding_pos` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_number`,`po`.`status` AS `po_status`,`po`.`order_date` AS `po_date`,`po`.`expected_delivery` AS `expected_delivery_date`,`po`.`currency` AS `currency`,`po`.`grand_total` AS `po_total`,`po`.`supplier_name` AS `vendor_name`,(select count(0) from `purchase_order_items` `poi` where `poi`.`po_id` = `po`.`id`) AS `item_count`,(select sum(`poi`.`line_total`) from `purchase_order_items` `poi` where `poi`.`po_id` = `po`.`id`) AS `items_total`,to_days(curdate()) - to_days(`po`.`order_date`) AS `days_since_order`,case when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 'Yüksek - 30+ gün' when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 14 then 'Orta - 15-30 gün' when `po`.`status` = 'confirmed' then 'Onay Bekliyor' when `po`.`status` = 'pending_approval' then 'Onay Bekliyor' else 'Açık' end AS `priority_status` from `purchase_orders` `po` where `po`.`status` in ('pending','pending_approval','confirmed') order by case when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 1 when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 14 then 2 when `po`.`status` = 'confirmed' then 3 else 4 end,`po`.`order_date`;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_purchase_on_time_delivery` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_no`,`po`.`supplier_name` AS `supplier_name`,`po`.`expected_delivery` AS `expected_delivery`,`por`.`received_at` AS `received_at`,case when `por`.`received_at` <= `po`.`expected_delivery` then 'on_time' else 'late' end AS `delivery_status` from (`purchase_orders` `po` join `purchase_order_receipts` `por` on(`por`.`po_id` = `po`.`id`)) where `po`.`status` = 'received';

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_purchasing_by_product` AS select `poi`.`product_name` AS `product_name`,`poi`.`stock_code` AS `stock_code`,sum(`poi`.`quantity`) AS `total_quantity_ordered`,sum(`poi`.`line_total`) AS `total_spent`,count(distinct `po`.`id`) AS `order_count`,`po`.`currency` AS `currency` from (`purchase_order_items` `poi` join `purchase_orders` `po` on(`poi`.`po_id` = `po`.`id`)) where `po`.`deleted_at` is null group by `poi`.`product_name`,`poi`.`stock_code`,`po`.`currency`;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_purchasing_cost_savings` AS select `po`.`supplier_name` AS `supplier_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `order_count`,sum(`po`.`grand_total`) AS `total_spent`,avg(`po`.`grand_total`) AS `avg_order_value`,round(sum(`po`.`grand_total`) * 0.10,2) AS `potential_savings_10pct`,round(sum(`po`.`grand_total`) * 0.15,2) AS `potential_savings_15pct`,max(`po`.`updated_at`) AS `last_order_date` from `purchase_orders` `po` where `po`.`status` = 'received' and `po`.`deleted_at` is null group by `po`.`supplier_name`,`po`.`currency`;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_purchasing_summary` AS select `po`.`status` AS `status`,count(`po`.`id`) AS `total_orders`,sum(`po`.`grand_total`) AS `total_spent`,`po`.`currency` AS `currency`,count(distinct `po`.`customer_id`) AS `unique_customers`,count(distinct `po`.`supplier_name`) AS `unique_suppliers` from `purchase_orders` `po` where `po`.`deleted_at` is null group by `po`.`status`,`po`.`currency`;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_recent_purchase_orders` AS select `po`.`id` AS `id`,`po`.`po_no` AS `po_no`,`po`.`supplier_name` AS `supplier_name`,`po`.`status` AS `status`,`po`.`order_date` AS `order_date`,`po`.`expected_delivery` AS `expected_delivery`,`po`.`currency` AS `currency`,`po`.`grand_total` AS `grand_total`,`po`.`updated_at` AS `updated_at` from `purchase_orders` `po` where `po`.`deleted_at` is null;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_vendor_payment_history` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_number`,`po`.`status` AS `po_status`,`po`.`order_date` AS `po_date`,coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`inv`.`id` AS `invoice_id`,`inv`.`invoice_no` AS `invoice_number`,`inv`.`total_amount` AS `invoice_amount`,`inv`.`total_currency` AS `currency`,case when `inv`.`payment_status` is not null then `inv`.`payment_status` else `inv`.`status` end AS `payment_status`,`inv`.`paid_at` AS `payment_date`,to_days(`inv`.`issue_date`) - to_days(`po`.`order_date`) AS `days_to_invoice`,to_days(coalesce(`inv`.`paid_at`,curdate())) - to_days(`inv`.`issue_date`) AS `days_to_payment`,case when `inv`.`paid_at` is null then to_days(curdate()) - to_days(`inv`.`issue_date`) else NULL end AS `days_since_issue`,case when `inv`.`status` = 'paid' then 'paid' when `inv`.`status` = 'overdue' then '30_days_overdue' when `inv`.`status` = 'cancelled' then 'cancelled' when `inv`.`status` in ('draft','sent','partial') and `inv`.`due_date` < curdate() - interval 30 day then '30_days_overdue' when `inv`.`status` in ('draft','sent','partial') and `inv`.`due_date` < curdate() then 'overdue' else 'pending' end AS `payment_reminder_flag` from (((`purchase_orders` `po` join `purchase_order_items` `poi` on(`poi`.`po_id` = `po`.`id`)) join `invoice_items` `ii` on(`ii`.`po_item_id` = `poi`.`id`)) join `invoices` `inv` on(`inv`.`id` = `ii`.`invoice_id`)) where `po`.`deleted_at` is null group by `po`.`id`,`po`.`po_no`,`po`.`status`,`po`.`order_date`,coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`inv`.`id`,`inv`.`invoice_no`,`inv`.`total_amount`,`inv`.`total_currency`,`inv`.`status`,`inv`.`paid_at`,`inv`.`issue_date`,`inv`.`due_date` order by case when `inv`.`status` in ('overdue','draft','sent','partial') and `inv`.`due_date` < curdate() - interval 30 day then 1 when `inv`.`status` in ('draft','sent','partial') then 2 else 3 end,`po`.`order_date` desc;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_vendor_performance` AS select coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `total_orders`,round(count(case when `po`.`status` = 'received' then 1 end) / nullif(count(`po`.`id`),0) * 100,2) AS `completion_rate_pct`,sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) AS `total_spent`,avg(case when `po`.`status` = 'received' then `po`.`grand_total` else NULL end) AS `avg_order_value`,round(count(case when `po`.`status` in ('pending','confirmed') and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 1 end) / nullif(count(`po`.`id`),0) * 100,2) AS `delay_rate_pct`,max(`po`.`order_date`) AS `last_order_date`,count(case when `po`.`status` = 'received' and `po`.`order_date` >= curdate() - interval 90 day then 1 end) AS `recent_received_count`,round(avg(case when `po`.`status` = 'received' then to_days(`po`.`updated_at`) - to_days(`po`.`order_date`) else NULL end),2) AS `avg_cycle_time_days` from `purchase_orders` `po` where `po`.`deleted_at` is null group by coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`po`.`currency` order by sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) desc;

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_vendor_risk` AS select trim(regexp_replace(`v`.`vendor_name`,'[[:space:]]+',' ')) AS `vendor_name`,`v`.`currency` AS `currency`,`v`.`total_purchase_orders` AS `total_purchase_orders`,`v`.`total_spent` AS `total_spent`,`v`.`open_po_count` AS `open_po_count`,`v`.`received_po_count` AS `received_po_count`,`v`.`cancelled_po_count` AS `cancelled_po_count`,case when `v`.`open_po_count` > 0 then 'Açık (pending/confirmed)' when `v`.`received_po_count` > 0 and `v`.`open_po_count` = 0 then 'Teslim Alındı' when `v`.`cancelled_po_count` > 0 and `v`.`open_po_count` = 0 and `v`.`received_po_count` = 0 then 'İptal' else 'Bilinmiyor' end AS `po_status`,case when `v`.`total_spent` > 100000 then 3 when `v`.`total_spent` > 50000 then 2 when `v`.`total_spent` > 0 then 1 else 0 end AS `financial_exposure_level`,round(least(10,case when `v`.`total_spent` > 100000 then 7 when `v`.`total_spent` > 50000 then 5 when `v`.`total_spent` > 10000 then 3 when `v`.`total_spent` > 0 then 1.5 else 0 end + least(`v`.`open_po_count` * 1.0,3) + case when coalesce(`pay`.`overdue_30`,0) > 0 then 3 when coalesce(`pay`.`overdue_any`,0) > 0 then 1.5 else 0 end),1) AS `risk_score_10`,coalesce(`pay`.`overdue_invoice_count`,0) AS `overdue_invoice_count`,case when coalesce(`pay`.`overdue_30`,0) > 0 then '30_days_overdue' when coalesce(`pay`.`overdue_any`,0) > 0 then 'overdue' else '' end AS `payment_flag` from (`vw_vendor_summary` `v` left join (select `vw_vendor_payment_history`.`vendor_name` AS `vendor_name`,`vw_vendor_payment_history`.`currency` AS `currency`,sum(`vw_vendor_payment_history`.`payment_reminder_flag` = '30_days_overdue') AS `overdue_30`,sum(`vw_vendor_payment_history`.`payment_reminder_flag` = 'overdue') AS `overdue_any`,count(distinct case when `vw_vendor_payment_history`.`payment_reminder_flag` in ('overdue','30_days_overdue') then `vw_vendor_payment_history`.`invoice_id` end) AS `overdue_invoice_count` from `vw_vendor_payment_history` group by `vw_vendor_payment_history`.`vendor_name`,`vw_vendor_payment_history`.`currency`) `pay` on(`pay`.`vendor_name` = `v`.`vendor_name` and `pay`.`currency` = `v`.`currency`));

CREATE OR REPLACE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_vendor_summary` AS select coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `total_purchase_orders`,sum(case when `po`.`status` in ('pending','confirmed') then 1 else 0 end) AS `open_po_count`,sum(case when `po`.`status` = 'received' then 1 else 0 end) AS `received_po_count`,sum(case when `po`.`status` = 'cancelled' then 1 else 0 end) AS `cancelled_po_count`,sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) AS `total_spent`,avg(case when `po`.`status` = 'received' then `po`.`grand_total` else NULL end) AS `avg_order_value`,max(`po`.`updated_at`) AS `last_po_date` from `purchase_orders` `po` where `po`.`deleted_at` is null group by coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`po`.`currency`;

