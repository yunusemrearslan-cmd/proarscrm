-- CRM database views, applied after tables and migrations.
-- Imported by the QA baseline builder.

--
-- Final view structure for view `vw_monthly_purchasing_analysis`
--

/*!50001 DROP VIEW IF EXISTS `vw_monthly_purchasing_analysis`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = latin1 */;
/*!50001 SET character_set_results     = latin1 */;
/*!50001 SET collation_connection      = latin1_swedish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_monthly_purchasing_analysis` AS select year(`po`.`order_date`) AS `purchase_year`,month(`po`.`order_date`) AS `purchase_month`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `orders_count`,sum(`po`.`grand_total`) AS `monthly_total` from `purchase_orders` `po` where `po`.`status` = 'received' and `po`.`deleted_at` is null group by year(`po`.`order_date`),month(`po`.`order_date`),`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_outstanding_pos`
--

/*!50001 DROP VIEW IF EXISTS `vw_outstanding_pos`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_outstanding_pos` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_number`,`po`.`status` AS `po_status`,`po`.`order_date` AS `po_date`,`po`.`expected_delivery` AS `expected_delivery_date`,`po`.`currency` AS `currency`,`po`.`grand_total` AS `po_total`,`po`.`supplier_name` AS `vendor_name`,(select count(0) from `purchase_order_items` `poi` where `poi`.`po_id` = `po`.`id`) AS `item_count`,(select sum(`poi`.`line_total`) from `purchase_order_items` `poi` where `poi`.`po_id` = `po`.`id`) AS `items_total`,to_days(curdate()) - to_days(`po`.`order_date`) AS `days_since_order`,case when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 'Yüksek - 30+ gün' when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 14 then 'Orta - 15-30 gün' when `po`.`status` = 'confirmed' then 'Onay Bekliyor' when `po`.`status` = 'pending_approval' then 'Onay Bekliyor' else 'Açık' end AS `priority_status` from `purchase_orders` `po` where `po`.`status` in ('pending','pending_approval','confirmed') order by case when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 1 when `po`.`status` = 'pending' and to_days(curdate()) - to_days(`po`.`order_date`) > 14 then 2 when `po`.`status` = 'confirmed' then 3 else 4 end,`po`.`order_date` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_purchase_on_time_delivery`
--

/*!50001 DROP VIEW IF EXISTS `vw_purchase_on_time_delivery`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_purchase_on_time_delivery` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_no`,`po`.`supplier_name` AS `supplier_name`,`po`.`expected_delivery` AS `expected_delivery`,`por`.`received_at` AS `received_at`,case when `por`.`received_at` <= `po`.`expected_delivery` then 'on_time' else 'late' end AS `delivery_status` from (`purchase_orders` `po` join `purchase_order_receipts` `por` on(`por`.`po_id` = `po`.`id`)) where `po`.`status` = 'received' */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_purchasing_by_product`
--

/*!50001 DROP VIEW IF EXISTS `vw_purchasing_by_product`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = latin1 */;
/*!50001 SET character_set_results     = latin1 */;
/*!50001 SET collation_connection      = latin1_swedish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_purchasing_by_product` AS select `poi`.`product_name` AS `product_name`,`poi`.`stock_code` AS `stock_code`,sum(`poi`.`quantity`) AS `total_quantity_ordered`,sum(`poi`.`line_total`) AS `total_spent`,count(distinct `po`.`id`) AS `order_count`,`po`.`currency` AS `currency` from (`purchase_order_items` `poi` join `purchase_orders` `po` on(`poi`.`po_id` = `po`.`id`)) where `po`.`deleted_at` is null group by `poi`.`product_name`,`poi`.`stock_code`,`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_purchasing_cost_savings`
--

/*!50001 DROP VIEW IF EXISTS `vw_purchasing_cost_savings`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = latin1 */;
/*!50001 SET character_set_results     = latin1 */;
/*!50001 SET collation_connection      = latin1_swedish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_purchasing_cost_savings` AS select `po`.`supplier_name` AS `supplier_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `order_count`,sum(`po`.`grand_total`) AS `total_spent`,avg(`po`.`grand_total`) AS `avg_order_value`,round(sum(`po`.`grand_total`) * 0.10,2) AS `potential_savings_10pct`,round(sum(`po`.`grand_total`) * 0.15,2) AS `potential_savings_15pct`,max(`po`.`updated_at`) AS `last_order_date` from `purchase_orders` `po` where `po`.`status` = 'received' and `po`.`deleted_at` is null group by `po`.`supplier_name`,`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_purchasing_summary`
--

/*!50001 DROP VIEW IF EXISTS `vw_purchasing_summary`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = latin1 */;
/*!50001 SET character_set_results     = latin1 */;
/*!50001 SET collation_connection      = latin1_swedish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_purchasing_summary` AS select `po`.`status` AS `status`,count(`po`.`id`) AS `total_orders`,sum(`po`.`grand_total`) AS `total_spent`,`po`.`currency` AS `currency`,count(distinct `po`.`customer_id`) AS `unique_customers`,count(distinct `po`.`supplier_name`) AS `unique_suppliers` from `purchase_orders` `po` where `po`.`deleted_at` is null group by `po`.`status`,`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_recent_purchase_orders`
--

/*!50001 DROP VIEW IF EXISTS `vw_recent_purchase_orders`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_recent_purchase_orders` AS select `po`.`id` AS `id`,`po`.`po_no` AS `po_no`,`po`.`supplier_name` AS `supplier_name`,`po`.`status` AS `status`,`po`.`order_date` AS `order_date`,`po`.`expected_delivery` AS `expected_delivery`,`po`.`currency` AS `currency`,`po`.`grand_total` AS `grand_total`,`po`.`updated_at` AS `updated_at` from `purchase_orders` `po` where `po`.`deleted_at` is null */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_vendor_payment_history`
--

/*!50001 DROP VIEW IF EXISTS `vw_vendor_payment_history`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_vendor_payment_history` AS select `po`.`id` AS `po_id`,`po`.`po_no` AS `po_number`,`po`.`status` AS `po_status`,`po`.`order_date` AS `po_date`,coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`inv`.`id` AS `invoice_id`,`inv`.`invoice_no` AS `invoice_number`,`inv`.`total_amount` AS `invoice_amount`,`inv`.`total_currency` AS `currency`,case when `inv`.`payment_status` is not null then `inv`.`payment_status` else `inv`.`status` end AS `payment_status`,`inv`.`paid_at` AS `payment_date`,to_days(`inv`.`issue_date`) - to_days(`po`.`order_date`) AS `days_to_invoice`,to_days(coalesce(`inv`.`paid_at`,curdate())) - to_days(`inv`.`issue_date`) AS `days_to_payment`,case when `inv`.`paid_at` is null then to_days(curdate()) - to_days(`inv`.`issue_date`) else NULL end AS `days_since_issue`,case when `inv`.`status` = 'paid' then 'paid' when `inv`.`status` = 'overdue' then '30_days_overdue' when `inv`.`status` = 'cancelled' then 'cancelled' when `inv`.`status` in ('draft','sent','partial') and `inv`.`due_date` < curdate() - interval 30 day then '30_days_overdue' when `inv`.`status` in ('draft','sent','partial') and `inv`.`due_date` < curdate() then 'overdue' else 'pending' end AS `payment_reminder_flag` from (((`purchase_orders` `po` join `purchase_order_items` `poi` on(`poi`.`po_id` = `po`.`id`)) join `invoice_items` `ii` on(`ii`.`po_item_id` = `poi`.`id`)) join `invoices` `inv` on(`inv`.`id` = `ii`.`invoice_id`)) where `po`.`deleted_at` is null group by `po`.`id`,`po`.`po_no`,`po`.`status`,`po`.`order_date`,coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`inv`.`id`,`inv`.`invoice_no`,`inv`.`total_amount`,`inv`.`total_currency`,`inv`.`status`,`inv`.`paid_at`,`inv`.`issue_date`,`inv`.`due_date` order by case when `inv`.`status` in ('overdue','draft','sent','partial') and `inv`.`due_date` < curdate() - interval 30 day then 1 when `inv`.`status` in ('draft','sent','partial') then 2 else 3 end,`po`.`order_date` desc */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_vendor_performance`
--

/*!50001 DROP VIEW IF EXISTS `vw_vendor_performance`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_vendor_performance` AS select coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `total_orders`,round(count(case when `po`.`status` = 'received' then 1 end) / nullif(count(`po`.`id`),0) * 100,2) AS `completion_rate_pct`,sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) AS `total_spent`,avg(case when `po`.`status` = 'received' then `po`.`grand_total` else NULL end) AS `avg_order_value`,round(count(case when `po`.`status` in ('pending','confirmed') and to_days(curdate()) - to_days(`po`.`order_date`) > 30 then 1 end) / nullif(count(`po`.`id`),0) * 100,2) AS `delay_rate_pct`,max(`po`.`order_date`) AS `last_order_date`,count(case when `po`.`status` = 'received' and `po`.`order_date` >= curdate() - interval 90 day then 1 end) AS `recent_received_count`,round(avg(case when `po`.`status` = 'received' then to_days(`po`.`updated_at`) - to_days(`po`.`order_date`) else NULL end),2) AS `avg_cycle_time_days` from `purchase_orders` `po` where `po`.`deleted_at` is null group by coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`po`.`currency` order by sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) desc */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_vendor_risk`
--

/*!50001 DROP VIEW IF EXISTS `vw_vendor_risk`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_vendor_risk` AS select trim(regexp_replace(`v`.`vendor_name`,'[[:space:]]+',' ')) AS `vendor_name`,`v`.`currency` AS `currency`,`v`.`total_purchase_orders` AS `total_purchase_orders`,`v`.`total_spent` AS `total_spent`,`v`.`open_po_count` AS `open_po_count`,`v`.`received_po_count` AS `received_po_count`,`v`.`cancelled_po_count` AS `cancelled_po_count`,case when `v`.`open_po_count` > 0 then 'Açık (pending/confirmed)' when `v`.`received_po_count` > 0 and `v`.`open_po_count` = 0 then 'Teslim Alındı' when `v`.`cancelled_po_count` > 0 and `v`.`open_po_count` = 0 and `v`.`received_po_count` = 0 then 'İptal' else 'Bilinmiyor' end AS `po_status`,case when `v`.`total_spent` > 100000 then 3 when `v`.`total_spent` > 50000 then 2 when `v`.`total_spent` > 0 then 1 else 0 end AS `financial_exposure_level`,round(least(10,case when `v`.`total_spent` > 100000 then 7 when `v`.`total_spent` > 50000 then 5 when `v`.`total_spent` > 10000 then 3 when `v`.`total_spent` > 0 then 1.5 else 0 end + least(`v`.`open_po_count` * 1.0,3) + case when coalesce(`pay`.`overdue_30`,0) > 0 then 3 when coalesce(`pay`.`overdue_any`,0) > 0 then 1.5 else 0 end),1) AS `risk_score_10`,coalesce(`pay`.`overdue_invoice_count`,0) AS `overdue_invoice_count`,case when coalesce(`pay`.`overdue_30`,0) > 0 then '30_days_overdue' when coalesce(`pay`.`overdue_any`,0) > 0 then 'overdue' else '' end AS `payment_flag` from (`vw_vendor_summary` `v` left join (select `vw_vendor_payment_history`.`vendor_name` AS `vendor_name`,`vw_vendor_payment_history`.`currency` AS `currency`,sum(`vw_vendor_payment_history`.`payment_reminder_flag` = '30_days_overdue') AS `overdue_30`,sum(`vw_vendor_payment_history`.`payment_reminder_flag` = 'overdue') AS `overdue_any`,count(distinct case when `vw_vendor_payment_history`.`payment_reminder_flag` in ('overdue','30_days_overdue') then `vw_vendor_payment_history`.`invoice_id` end) AS `overdue_invoice_count` from `vw_vendor_payment_history` group by `vw_vendor_payment_history`.`vendor_name`,`vw_vendor_payment_history`.`currency`) `pay` on(`pay`.`vendor_name` = `v`.`vendor_name` and `pay`.`currency` = `v`.`currency`)) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

--
-- Final view structure for view `vw_vendor_summary`
--

/*!50001 DROP VIEW IF EXISTS `vw_vendor_summary`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50001 VIEW `vw_vendor_summary` AS select coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `total_purchase_orders`,sum(case when `po`.`status` in ('pending','confirmed') then 1 else 0 end) AS `open_po_count`,sum(case when `po`.`status` = 'received' then 1 else 0 end) AS `received_po_count`,sum(case when `po`.`status` = 'cancelled' then 1 else 0 end) AS `cancelled_po_count`,sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) AS `total_spent`,avg(case when `po`.`status` = 'received' then `po`.`grand_total` else NULL end) AS `avg_order_value`,max(`po`.`updated_at`) AS `last_po_date` from `purchase_orders` `po` where `po`.`deleted_at` is null group by coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;

