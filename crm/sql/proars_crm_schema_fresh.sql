/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.19  Distrib 10.11.16-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: proars_crm
-- ------------------------------------------------------
-- Server version	10.11.16-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `activities`
--

DROP TABLE IF EXISTS `activities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `activities` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `activity_no` varchar(30) NOT NULL,
  `activity_type` enum('call','meeting','email','note','follow_up','reminder') NOT NULL DEFAULT 'call',
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `linked_type` enum('quote','order','customer','product','purchase_order','manual') NOT NULL DEFAULT 'manual',
  `linked_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `project_id` int(10) unsigned DEFAULT NULL,
  `billable` tinyint(1) NOT NULL DEFAULT 0,
  `rate` decimal(10,2) NOT NULL DEFAULT 0.00,
  `due_date` date DEFAULT NULL,
  `reminder_date` date DEFAULT NULL,
  `reminder_sent` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('pending','completed','cancelled') NOT NULL DEFAULT 'pending',
  `completed_at` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `activity_no` (`activity_no`),
  KEY `idx_activity_type` (`activity_type`),
  KEY `idx_activity_linked` (`linked_type`,`linked_id`),
  KEY `idx_activity_user` (`user_id`),
  KEY `idx_activity_due` (`due_date`),
  KEY `idx_activity_status` (`status`),
  KEY `idx_activity_no` (`activity_no`),
  KEY `fk_activity_customer` (`customer_id`),
  KEY `fk_activity_project` (`project_id`),
  KEY `idx_activity_deleted` (`deleted_at`),
  CONSTRAINT `fk_activity_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_activity_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_activity_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=129 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `app_modules`
--

DROP TABLE IF EXISTS `app_modules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `app_modules` (
  `module_key` varchar(50) NOT NULL,
  `label` varchar(100) NOT NULL,
  `scope` enum('crm','itsm') NOT NULL DEFAULT 'crm',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`module_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_log`
--

DROP TABLE IF EXISTS `audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `module_key` varchar(50) DEFAULT NULL,
  `table_name` varchar(100) NOT NULL,
  `record_id` int(11) NOT NULL,
  `action` varchar(50) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `new_values` text DEFAULT NULL,
  `old_values` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_module` (`module_key`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_record` (`table_name`,`record_id`)
) ENGINE=InnoDB AUTO_INCREMENT=322 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `backups`
--

DROP TABLE IF EXISTS `backups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `backups` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `filename` varchar(190) NOT NULL,
  `size_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `checksum_sha256` char(64) DEFAULT NULL,
  `status` enum('success','failed') NOT NULL DEFAULT 'success',
  `error_message` varchar(500) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_backups_filename` (`filename`),
  KEY `idx_backups_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bank_accounts`
--

DROP TABLE IF EXISTS `bank_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bank_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bank_name` varchar(255) NOT NULL DEFAULT '',
  `branch` varchar(255) DEFAULT NULL,
  `iban` varchar(50) DEFAULT NULL,
  `show_on_quote` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `calendar_subscriptions`
--

DROP TABLE IF EXISTS `calendar_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `calendar_subscriptions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token` varbinary(64) NOT NULL,
  `label` varchar(255) DEFAULT NULL,
  `allowed_type` enum('activities','pos','both') NOT NULL DEFAULT 'both',
  `last_used_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_token` (`user_id`,`token`),
  UNIQUE KEY `uq_calendar_subscriptions_user_token` (`user_id`,`token`),
  KEY `idx_token` (`token`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `contracts`
--

DROP TABLE IF EXISTS `contracts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `contracts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_no` varchar(40) NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `contract_type` enum('bakim','hosting','lisans','hizmet','diger') NOT NULL DEFAULT 'hizmet',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `renewal_months` tinyint(3) unsigned NOT NULL DEFAULT 12,
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'TRY',
  `auto_renew` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('active','cancelled') NOT NULL DEFAULT 'active',
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contract_no` (`contract_no`),
  KEY `idx_contracts_end` (`end_date`,`status`),
  KEY `idx_contracts_customer` (`customer_id`),
  CONSTRAINT `fk_contracts_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_contacts`
--

DROP TABLE IF EXISTS `customer_contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_contacts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `name_surname` varchar(150) NOT NULL,
  `title` varchar(100) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `fk_cc_customer` (`customer_id`),
  CONSTRAINT `fk_cc_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_devices`
--

DROP TABLE IF EXISTS `customer_devices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_devices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `device_type` enum('server','pc','laptop','printer','network','ups','other') NOT NULL DEFAULT 'other',
  `brand` varchar(80) DEFAULT NULL,
  `model` varchar(120) DEFAULT NULL,
  `serial_no` varchar(120) DEFAULT NULL,
  `asset_tag` varchar(80) DEFAULT NULL,
  `location` varchar(150) DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `warranty_start` date DEFAULT NULL,
  `warranty_end` date DEFAULT NULL,
  `warranty_type` enum('vendor','proars','none') NOT NULL DEFAULT 'none',
  `status` enum('active','in_service','retired','lost') NOT NULL DEFAULT 'active',
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dev_customer` (`customer_id`),
  KEY `idx_dev_serial` (`serial_no`),
  KEY `idx_dev_warranty` (`warranty_end`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customers`
--

DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_type` enum('individual','corporate') NOT NULL DEFAULT 'corporate',
  `company_name` varchar(255) DEFAULT NULL,
  `tax_office` varchar(100) DEFAULT NULL,
  `tax_no` varchar(20) DEFAULT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `tc_no` varchar(11) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `district` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_customer_type` (`customer_type`),
  KEY `idx_customer_active` (`is_active`),
  KEY `idx_customer_company` (`company_name`),
  KEY `idx_customer_name` (`first_name`,`last_name`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_vendor_info_after_update
AFTER UPDATE ON customers
FOR EACH ROW
INSERT INTO audit_log (table_name, record_id, action, new_values, created_at)
VALUES ('customers', OLD.id, 'update',
        CONCAT('company_name:', NEW.company_name, ',contact_person:', COALESCE(NEW.contact_person, '')), NOW()) */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `demo_tracking`
--

DROP TABLE IF EXISTS `demo_tracking`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `demo_tracking` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `demo_date` date NOT NULL,
  `demo_end_date` date NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'teslim_edildi',
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_demo_quote` (`quote_id`),
  CONSTRAINT `fk_demo_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `demo_tracking_item_serials`
--

DROP TABLE IF EXISTS `demo_tracking_item_serials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `demo_tracking_item_serials` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `demo_tracking_item_id` int(10) unsigned NOT NULL,
  `serial_no` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_dtis_item` (`demo_tracking_item_id`),
  CONSTRAINT `fk_dtis_item` FOREIGN KEY (`demo_tracking_item_id`) REFERENCES `demo_tracking_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `demo_tracking_items`
--

DROP TABLE IF EXISTS `demo_tracking_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `demo_tracking_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `demo_tracking_id` int(10) unsigned NOT NULL,
  `quote_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `quote_quantity_at_save` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_dti_demo` (`demo_tracking_id`),
  CONSTRAINT `fk_dti_demo` FOREIGN KEY (`demo_tracking_id`) REFERENCES `demo_tracking` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `departments`
--

DROP TABLE IF EXISTS `departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `departments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `code` varchar(40) NOT NULL DEFAULT '',
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_departments_name` (`name`),
  UNIQUE KEY `uq_departments_code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `document_sequences`
--

DROP TABLE IF EXISTS `document_sequences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `document_sequences` (
  `sequence_key` varchar(64) NOT NULL,
  `last_number` int(10) unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sequence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `documents`
--

DROP TABLE IF EXISTS `documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `documents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `file_name` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `field_jobs`
--

DROP TABLE IF EXISTS `field_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `field_jobs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `job_no` varchar(30) NOT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `device_id` int(10) unsigned DEFAULT NULL,
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `planned_start` datetime DEFAULT NULL,
  `planned_end` datetime DEFAULT NULL,
  `actual_start` datetime DEFAULT NULL,
  `actual_end` datetime DEFAULT NULL,
  `status` enum('planned','en_route','on_site','done','cancelled','no_show') NOT NULL DEFAULT 'planned',
  `address` varchar(255) DEFAULT NULL,
  `contact_name` varchar(120) DEFAULT NULL,
  `contact_phone` varchar(30) DEFAULT NULL,
  `checkin_lat` decimal(10,7) DEFAULT NULL,
  `checkin_lng` decimal(10,7) DEFAULT NULL,
  `checkout_lat` decimal(10,7) DEFAULT NULL,
  `checkout_lng` decimal(10,7) DEFAULT NULL,
  `work_minutes` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_no` (`job_no`),
  KEY `idx_fj_ticket` (`ticket_id`),
  KEY `idx_fj_customer` (`customer_id`),
  KEY `idx_fj_assigned` (`assigned_user_id`),
  KEY `idx_fj_planned` (`planned_start`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `footnotes`
--

DROP TABLE IF EXISTS `footnotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `footnotes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `content` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `frontpages`
--

DROP TABLE IF EXISTS `frontpages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `frontpages` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `content` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `integration_deliveries`
--

DROP TABLE IF EXISTS `integration_deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `integration_deliveries` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` int(10) unsigned NOT NULL,
  `event` varchar(60) NOT NULL,
  `payload` mediumtext DEFAULT NULL,
  `response_code` smallint(6) DEFAULT NULL,
  `response_body` varchar(1000) DEFAULT NULL,
  `status` enum('success','failed') NOT NULL,
  `duration_ms` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_delivery_integration` (`integration_id`,`id`),
  CONSTRAINT `fk_delivery_integration` FOREIGN KEY (`integration_id`) REFERENCES `integrations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `integrations`
--

DROP TABLE IF EXISTS `integrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `integrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `type` enum('webhook','slack','teams') NOT NULL DEFAULT 'webhook',
  `endpoint_url` varchar(500) NOT NULL,
  `secret` varchar(255) DEFAULT NULL,
  `events` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_run_at` datetime DEFAULT NULL,
  `last_status` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_integrations_active` (`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `invoice_duplicates`
--

DROP TABLE IF EXISTS `invoice_duplicates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_duplicates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `invoice_no` varchar(64) DEFAULT NULL,
  `invoice_date` date DEFAULT NULL,
  `invoice_amount` decimal(15,2) DEFAULT NULL,
  `currency` char(3) DEFAULT NULL,
  `pdf_hash` varchar(128) DEFAULT NULL,
  `duplicate_invoice_id` int(10) unsigned DEFAULT NULL,
  `duplicate_invoice_no` varchar(64) DEFAULT NULL,
  `duplicate_invoice_date` date DEFAULT NULL,
  `duplicate_invoice_amount` decimal(15,2) DEFAULT NULL,
  `duplicate_currency` char(3) DEFAULT NULL,
  `duplicate_pdf_hash` varchar(128) DEFAULT NULL,
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `match_type` enum('invoice_no','invoice_no_amount','invoice_no_amount_date','pdf_hash','amount_date','other') DEFAULT NULL,
  `match_status` enum('pending','confirmed','ignored') NOT NULL DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `checked_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_duplicate_pair` (`invoice_id`,`duplicate_invoice_id`),
  KEY `fk_invoice_duplicates_duplicate_invoice` (`duplicate_invoice_id`),
  KEY `idx_invoice_duplicates_created_at` (`created_at`),
  KEY `idx_invoice_duplicates_status` (`match_status`),
  KEY `idx_invoice_duplicates_vendor` (`vendor_id`),
  KEY `idx_invoice_duplicates_invoice` (`invoice_id`),
  CONSTRAINT `fk_invoice_duplicates_duplicate_invoice` FOREIGN KEY (`duplicate_invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_invoice_duplicates_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `invoice_items`
--

DROP TABLE IF EXISTS `invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `po_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `stock_code` varchar(50) DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `ordered_quantity` int(11) NOT NULL DEFAULT 1,
  `ordered_unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `ordered_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `ordered_line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `invoiced_quantity` int(11) NOT NULL DEFAULT 1,
  `invoiced_unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `invoiced_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `invoiced_line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `quantity_variance` int(11) NOT NULL DEFAULT 0,
  `amount_variance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `match_status` enum('matched','partial','unmatched','overpayment') NOT NULL DEFAULT 'unmatched',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_invoice_item_inv` (`invoice_id`),
  KEY `idx_invoice_item_po_item` (`po_item_id`),
  KEY `idx_invoice_item_match` (`match_status`),
  CONSTRAINT `fk_invoice_item_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_invoice_item_po_item` FOREIGN KEY (`po_item_id`) REFERENCES `purchase_order_items` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=222 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `invoices`
--

DROP TABLE IF EXISTS `invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_no` varchar(20) NOT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `po_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `status` enum('draft','sent','paid','partial','overdue','cancelled') DEFAULT 'draft',
  `match_status` varchar(32) DEFAULT NULL,
  `payment_status` varchar(16) NOT NULL DEFAULT 'pending',
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `second_currency` varchar(5) DEFAULT NULL,
  `currency_doc` varchar(5) NOT NULL DEFAULT 'TRY',
  `second_currency_doc` varchar(5) DEFAULT NULL,
  `exchange_rate_doc` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `issue_date` date NOT NULL,
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `paid_at` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `pdf_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_no` (`invoice_no`),
  KEY `customer_id` (`customer_id`),
  KEY `idx_payment_history` (`order_id`,`status`,`issue_date`),
  KEY `idx_po_id` (`po_id`),
  KEY `idx_invoice_date` (`invoice_date`),
  KEY `idx_grand_total` (`grand_total`),
  CONSTRAINT `invoices_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `invoices_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=9320 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `kvkk_consents`
--

DROP TABLE IF EXISTS `kvkk_consents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `kvkk_consents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `subject_name` varchar(150) NOT NULL,
  `subject_email` varchar(150) DEFAULT NULL,
  `purpose` varchar(200) NOT NULL,
  `legal_basis` enum('consent','contract','legal_obligation','legitimate_interest') NOT NULL DEFAULT 'consent',
  `channel` enum('email','phone','web','in_person','other') NOT NULL DEFAULT 'web',
  `granted_at` date NOT NULL,
  `withdrawn_at` date DEFAULT NULL,
  `status` enum('active','withdrawn') NOT NULL DEFAULT 'active',
  `document_no` varchar(100) DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kvkk_consents_status` (`status`),
  KEY `idx_kvkk_consents_customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `kvkk_requests`
--

DROP TABLE IF EXISTS `kvkk_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `kvkk_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `subject_name` varchar(150) NOT NULL,
  `subject_email` varchar(150) DEFAULT NULL,
  `request_type` enum('access','correction','deletion','objection','portability','other') NOT NULL DEFAULT 'access',
  `channel` enum('email','phone','web','in_person','other') NOT NULL DEFAULT 'email',
  `received_at` date NOT NULL,
  `due_at` date NOT NULL COMMENT 'received_at + 30 gün',
  `status` enum('open','in_progress','done','rejected') NOT NULL DEFAULT 'open',
  `resolution` text DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kvkk_requests_due` (`due_at`),
  KEY `idx_kvkk_requests_status` (`status`),
  KEY `idx_kvkk_requests_customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `login_attempts`
--

DROP TABLE IF EXISTS `login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `login_attempts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) DEFAULT NULL,
  `username` varchar(255) DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_login_ip_created` (`ip_address`,`created_at`),
  KEY `idx_login_created` (`created_at`),
  KEY `idx_login_username_created` (`username`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mail_accounts`
--

DROP TABLE IF EXISTS `mail_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `host` varchar(190) NOT NULL,
  `port` smallint(5) unsigned NOT NULL DEFAULT 993,
  `encryption` enum('ssl','tls','none') NOT NULL DEFAULT 'ssl',
  `username` varchar(190) NOT NULL,
  `password` varchar(255) NOT NULL,
  `folder` varchar(100) NOT NULL DEFAULT 'INBOX',
  `category_id` int(10) unsigned DEFAULT NULL,
  `default_priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_uid` int(10) unsigned NOT NULL DEFAULT 0,
  `uidvalidity` int(10) unsigned NOT NULL DEFAULT 0,
  `last_checked_at` datetime DEFAULT NULL,
  `last_status` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mail_outbox`
--

DROP TABLE IF EXISTS `mail_outbox`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `to_emails` varchar(1000) NOT NULL,
  `cc_emails` varchar(1000) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `body` mediumtext DEFAULT NULL,
  `status` enum('sent','failed','skipped','queued') NOT NULL DEFAULT 'queued',
  `error_message` text DEFAULT NULL,
  `context` varchar(50) DEFAULT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mail_outbox_created` (`created_at`),
  KEY `idx_mail_outbox_status` (`status`),
  KEY `idx_mail_outbox_related` (`related_type`,`related_id`)
) ENGINE=InnoDB AUTO_INCREMENT=69 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `migrations`
--

DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `filename` varchar(255) NOT NULL,
  `checksum` varchar(64) NOT NULL,
  `applied_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `order_items`
--

DROP TABLE IF EXISTS `order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(10) unsigned NOT NULL,
  `quote_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(200) NOT NULL,
  `product_code` varchar(50) DEFAULT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 1.00,
  `delivered_quantity` decimal(10,2) NOT NULL DEFAULT 0.00,
  `unit_price` decimal(14,2) NOT NULL DEFAULT 0.00,
  `unit_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `discount_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `vat_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total_base` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`),
  KEY `quote_item_id` (`quote_item_id`),
  KEY `product_id` (`product_id`),
  KEY `idx_order_items_delivered` (`order_id`,`delivered_quantity`),
  CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`quote_item_id`) REFERENCES `quote_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_items_ibfk_3` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=35 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `orders`
--

DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_no` varchar(20) NOT NULL,
  `quote_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `status` enum('pending','confirmed','shipped','delivered','cancelled') DEFAULT 'pending',
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `order_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_no` (`order_no`),
  KEY `quote_id` (`quote_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `orders_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=145 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `password_reset_requests`
--

DROP TABLE IF EXISTS `password_reset_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_reset_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_prr_user_created` (`user_id`,`created_at`),
  KEY `idx_prr_ip_created` (`ip_address`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `password_resets`
--

DROP TABLE IF EXISTS `password_resets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_resets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_resets_token` (`token_hash`),
  KEY `idx_resets_user` (`user_id`),
  KEY `idx_resets_expires` (`expires_at`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payments`
--

DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `amount_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `payment_date` date NOT NULL,
  `payment_method` varchar(50) DEFAULT NULL,
  `reference` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `invoice_id` (`invoice_id`),
  CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `portal_users`
--

DROP TABLE IF EXISTS `portal_users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `full_name` varchar(150) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_portal_email` (`email`),
  UNIQUE KEY `uq_portal_customer` (`customer_id`),
  CONSTRAINT `fk_portal_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `products`
--

DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `products` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `stock_code` varchar(50) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `image` varchar(255) DEFAULT NULL,
  `unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `vat_rate_id` int(10) unsigned DEFAULT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `cost_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `reorder_point` decimal(12,2) DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_code` (`stock_code`),
  KEY `idx_product_code` (`stock_code`),
  KEY `idx_product_active` (`is_active`),
  KEY `idx_product_name` (`name`),
  KEY `fk_product_vat` (`vat_rate_id`),
  CONSTRAINT `fk_product_vat` FOREIGN KEY (`vat_rate_id`) REFERENCES `vat_rates` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=41 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `projects`
--

DROP TABLE IF EXISTS `projects`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `projects` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `project_no` varchar(30) NOT NULL,
  `name` varchar(255) NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('active','completed','on_hold') NOT NULL DEFAULT 'active',
  `budget_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `project_no` (`project_no`),
  KEY `idx_project_no` (`project_no`),
  KEY `idx_project_customer` (`customer_id`),
  KEY `idx_project_status` (`status`),
  CONSTRAINT `fk_project_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order_items`
--

DROP TABLE IF EXISTS `purchase_order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `stock_code` varchar(50) DEFAULT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `received_quantity` int(11) NOT NULL DEFAULT 0,
  `unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `discount_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `vat_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `line_subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_po_item` (`po_id`),
  KEY `idx_po_item_product` (`product_id`),
  CONSTRAINT `fk_po_item_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_po_item_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9606 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order_receipts`
--

DROP TABLE IF EXISTS `purchase_order_receipts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_receipts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_id` int(10) unsigned NOT NULL,
  `received_at` datetime NOT NULL,
  `goods_receipt_no` varchar(64) DEFAULT NULL,
  `received_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `po_id` (`po_id`),
  CONSTRAINT `purchase_order_receipts_ibfk_1` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=30 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_orders`
--

DROP TABLE IF EXISTS `purchase_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_orders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_no` varchar(30) NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `supplier_name` varchar(255) NOT NULL,
  `supplier_contact` varchar(100) DEFAULT NULL,
  `supplier_phone` varchar(20) DEFAULT NULL,
  `supplier_email` varchar(150) DEFAULT NULL,
  `status` enum('pending','pending_approval','confirmed','received','cancelled') NOT NULL DEFAULT 'pending',
  `order_date` date NOT NULL,
  `expected_delivery` date DEFAULT NULL,
  `delivery_address` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `exchange_rate` decimal(10,6) DEFAULT NULL,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `approval_threshold` decimal(12,2) DEFAULT 0.00,
  `approval_status` enum('pending_approval','approved','received','cancelled') DEFAULT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `goods_receipt_no` varchar(64) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `received_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `po_no` (`po_no`),
  KEY `idx_po_no` (`po_no`),
  KEY `idx_po_status` (`status`),
  KEY `idx_po_customer` (`customer_id`),
  KEY `idx_po_created` (`created_at`),
  KEY `idx_po_deleted` (`deleted_at`),
  KEY `idx_vendor_performance` (`supplier_name`,`status`,`order_date`),
  KEY `idx_outstanding_pos` (`status`,`order_date`),
  KEY `idx_po_status_currency` (`status`,`currency`),
  KEY `idx_po_supplier_status` (`supplier_name`,`status`),
  KEY `idx_po_order_date` (`order_date`),
  KEY `idx_purchase_orders_received_at` (`received_at`),
  CONSTRAINT `fk_po_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=10061 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
        -- Stoku artır (mevcut davranış korunur)
        UPDATE products p
        INNER JOIN (
            SELECT poi.product_id, SUM(poi.quantity) AS total_qty
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id
              AND poi.product_id IS NOT NULL
            GROUP BY poi.product_id
        ) sums ON p.id = sums.product_id
        SET p.stock_quantity = p.stock_quantity + COALESCE(sums.total_qty, 0),
            p.updated_at = CURRENT_TIMESTAMP;

        -- Cost price güncelle (ağırlıklı ortalama, manuel ayar korumalı)
        -- Sadece cost_price = 0 veya NULL ise güncellenir (manuel ayar korunur)
        UPDATE products p
        INNER JOIN (
            SELECT poi.product_id,
                   SUM(poi.quantity * poi.unit_price) / SUM(poi.quantity) AS avg_price
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id
              AND poi.product_id IS NOT NULL
              AND poi.quantity > 0
            GROUP BY poi.product_id
        ) price_sums ON p.id = price_sums.product_id
        SET p.cost_price = CASE
                WHEN p.cost_price IS NULL OR p.cost_price = 0 THEN price_sums.avg_price
                ELSE p.cost_price
            END,
            p.updated_at = CURRENT_TIMESTAMP
        WHERE p.cost_price IS NULL OR p.cost_price = 0;

        -- Stock hareket kaydı (mevcut davranış korunur)
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        SELECT 'purchase', 'purchase_order', NEW.id, poi.product_id, poi.stock_code,
               poi.product_name, poi.quantity, poi.unit_price, poi.line_total, poi.currency,
               'Satınalma talebi alındaydı',
               CONCAT('PO #', NEW.po_no, ' - Ürün alımı')
        FROM purchase_order_items poi
        WHERE poi.po_id = NEW.id
          AND poi.product_id IS NOT NULL;
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_purchase_orders_after_receive
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
        UPDATE invoice_items ii
        JOIN purchase_order_items poi ON ii.po_item_id = poi.id
        SET ii.ordered_quantity = poi.quantity,
            ii.ordered_unit_price = poi.unit_price,
            ii.ordered_currency = poi.currency,
            ii.ordered_line_total = poi.line_total,
            ii.updated_at = CURRENT_TIMESTAMP
        WHERE poi.po_id = NEW.id;
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `purchase_orders_test`
--

DROP TABLE IF EXISTS `purchase_orders_test`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_orders_test` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_contacts`
--

DROP TABLE IF EXISTS `quote_contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_contacts` (
  `quote_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`quote_id`,`contact_id`),
  KEY `fk_qc_contact` (`contact_id`),
  CONSTRAINT `fk_qc_contact` FOREIGN KEY (`contact_id`) REFERENCES `customer_contacts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_qc_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_documents`
--

DROP TABLE IF EXISTS `quote_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_documents` (
  `quote_id` int(10) unsigned NOT NULL,
  `document_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`quote_id`,`document_id`),
  KEY `fk_qd_document` (`document_id`),
  CONSTRAINT `fk_qd_document` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_qd_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_email_logs`
--

DROP TABLE IF EXISTS `quote_email_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_email_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `to_emails` text NOT NULL,
  `cc_emails` text DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `status` varchar(20) DEFAULT 'success',
  `error_message` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_qel_quote` (`quote_id`),
  CONSTRAINT `fk_qel_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_footnotes`
--

DROP TABLE IF EXISTS `quote_footnotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_footnotes` (
  `quote_id` int(10) unsigned NOT NULL,
  `footnote_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`quote_id`,`footnote_id`),
  KEY `fk_qf_footnote` (`footnote_id`),
  CONSTRAINT `fk_qf_footnote` FOREIGN KEY (`footnote_id`) REFERENCES `footnotes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_qf_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_items`
--

DROP TABLE IF EXISTS `quote_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `product_image` varchar(255) DEFAULT NULL,
  `product_description` text DEFAULT NULL,
  `stock_code` varchar(50) DEFAULT NULL,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `unit_price_base` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `cost_price` decimal(12,2) DEFAULT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `vat_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `line_subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total_base` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `discount_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_item_quote` (`quote_id`),
  KEY `idx_item_product` (`product_id`),
  CONSTRAINT `fk_item_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_item_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=131 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_revisions`
--

DROP TABLE IF EXISTS `quote_revisions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_revisions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_id` int(10) unsigned NOT NULL,
  `revision_no` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `status` varchar(50) DEFAULT NULL,
  `currency` varchar(5) DEFAULT NULL,
  `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `item_count` int(11) NOT NULL DEFAULT 0,
  `snapshot` longtext NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_quote_revision` (`quote_id`,`revision_no`),
  KEY `idx_qr_quote` (`quote_id`),
  CONSTRAINT `fk_qr_quote` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=88 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quote_statuses`
--

DROP TABLE IF EXISTS `quote_statuses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quote_statuses` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(50) NOT NULL,
  `label` varchar(100) NOT NULL,
  `badge` varchar(20) NOT NULL DEFAULT 'secondary',
  `icon` varchar(50) NOT NULL DEFAULT 'bi-circle',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `quotes`
--

DROP TABLE IF EXISTS `quotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quotes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_no` varchar(30) NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `quote_date` date NOT NULL,
  `validity_date` date DEFAULT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `subtotal_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `second_currency` varchar(5) DEFAULT NULL,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `rate_date` date DEFAULT NULL,
  `rate_source` varchar(10) NOT NULL DEFAULT 'manual',
  `show_dual` tinyint(1) NOT NULL DEFAULT 1,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  `frontpage_id` int(10) unsigned DEFAULT NULL,
  `content` varchar(255) DEFAULT NULL,
  `total_discount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `reminder_sent_at` datetime DEFAULT NULL,
  `revision_no` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quote_no` (`quote_no`),
  KEY `idx_quote_no` (`quote_no`),
  KEY `idx_quote_status` (`status`),
  KEY `idx_quote_date` (`quote_date`),
  KEY `idx_quote_customer` (`customer_id`),
  KEY `fk_quote_user` (`user_id`),
  KEY `idx_quote_deleted` (`deleted_at`),
  CONSTRAINT `fk_quote_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_quote_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=138 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sales_targets`
--

DROP TABLE IF EXISTS `sales_targets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sales_targets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `period` char(7) NOT NULL COMMENT 'YYYY-MM',
  `target_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `commission_rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Gerçekleşen ciro üzerinden %',
  `bonus_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Hedef aşılınca ödenen sabit prim',
  `payout_status` enum('pending','paid') NOT NULL DEFAULT 'pending',
  `paid_at` datetime DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sales_targets_user_period` (`user_id`,`period`),
  KEY `idx_sales_targets_period` (`period`),
  CONSTRAINT `fk_sales_targets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `service_forms`
--

DROP TABLE IF EXISTS `service_forms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `service_forms` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `form_no` varchar(30) NOT NULL,
  `type` enum('onsite','remote','workshop') NOT NULL DEFAULT 'onsite',
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `field_job_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `device_id` int(10) unsigned DEFAULT NULL,
  `reported_issue` text DEFAULT NULL,
  `diagnosis` text DEFAULT NULL,
  `work_done` text DEFAULT NULL,
  `parts_used` text DEFAULT NULL,
  `parts_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `is_warranty` tinyint(1) NOT NULL DEFAULT 0,
  `labor_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
  `labor_rate` decimal(12,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `vat_rate` decimal(5,2) NOT NULL DEFAULT 20.00,
  `technician_id` int(10) unsigned DEFAULT NULL,
  `customer_signature` varchar(255) DEFAULT NULL,
  `signed_by_name` varchar(120) DEFAULT NULL,
  `signed_at` datetime DEFAULT NULL,
  `status` enum('draft','pending_approval','approved','invoiced') NOT NULL DEFAULT 'draft',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `form_no` (`form_no`),
  KEY `idx_sf_ticket` (`ticket_id`),
  KEY `idx_sf_job` (`field_job_id`),
  KEY `idx_sf_customer` (`customer_id`),
  KEY `idx_sf_device` (`device_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `settings`
--

DROP TABLE IF EXISTS `settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `settings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `setting_group` varchar(50) NOT NULL DEFAULT 'general',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`),
  KEY `idx_settings_group` (`setting_group`)
) ENGINE=InnoDB AUTO_INCREMENT=830 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shipments`
--

DROP TABLE IF EXISTS `shipments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `shipments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `shipment_no` varchar(20) NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `status` enum('planned','in_transit','delivered','returned','cancelled') DEFAULT 'planned',
  `tracking_number` varchar(100) DEFAULT NULL,
  `carrier` varchar(100) DEFAULT NULL,
  `planned_date` date DEFAULT NULL,
  `actual_date` date DEFAULT NULL,
  `delivered_at` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `shipment_no` (`shipment_no`),
  KEY `order_id` (`order_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `shipments_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shipments_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sla_policies`
--

DROP TABLE IF EXISTS `sla_policies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sla_policies` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `priority` enum('low','normal','high','critical') NOT NULL,
  `response_minutes` int(11) NOT NULL DEFAULT 240,
  `resolve_minutes` int(11) NOT NULL DEFAULT 1440,
  PRIMARY KEY (`id`),
  UNIQUE KEY `priority` (`priority`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_movements`
--

DROP TABLE IF EXISTS `stock_movements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_movements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `movement_type` enum('purchase','sale','adjustment','transfer','return') NOT NULL DEFAULT 'purchase',
  `reference_type` enum('purchase_order','order','adjustment','transfer','return') NOT NULL,
  `reference_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `stock_code` varchar(50) NOT NULL,
  `product_name` varchar(255) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0,
  `unit_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `total_cost` decimal(14,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `reason` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_movement_product` (`product_id`),
  KEY `idx_movement_type` (`movement_type`),
  KEY `idx_movement_reference` (`reference_type`,`reference_id`),
  KEY `idx_movement_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=145 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_settings`
--

DROP TABLE IF EXISTS `stock_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_settings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(100) DEFAULT NULL,
  `value` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(50) DEFAULT NULL,
  `min_stock_alert` int(11) NOT NULL DEFAULT 5,
  `notify_low_stock` tinyint(1) NOT NULL DEFAULT 1,
  `default_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = latin1 */ ;
/*!50003 SET character_set_results = latin1 */ ;
/*!50003 SET collation_connection  = latin1_swedish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_stock_settings_after_update
AFTER UPDATE ON stock_settings
FOR EACH ROW
INSERT INTO audit_log (table_name, record_id, action, new_values, created_at)
VALUES ('stock_settings', OLD.id, 'update',
        CONCAT('min_stock_alert:', NEW.min_stock_alert, ',notify_low_stock:', NEW.notify_low_stock), NOW()) */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `ticket_categories`
--

DROP TABLE IF EXISTS `ticket_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `ticket_categories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ticket_emails`
--

DROP TABLE IF EXISTS `ticket_emails`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `ticket_emails` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `account_id` int(10) unsigned DEFAULT NULL,
  `direction` enum('in','out') NOT NULL DEFAULT 'in',
  `message_id` varchar(255) NOT NULL,
  `in_reply_to` varchar(255) DEFAULT NULL,
  `from_email` varchar(190) DEFAULT NULL,
  `from_name` varchar(190) DEFAULT NULL,
  `subject` varchar(500) DEFAULT NULL,
  `body_text` mediumtext DEFAULT NULL,
  `attachment_count` smallint(5) unsigned NOT NULL DEFAULT 0,
  `received_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ticket_email_message` (`message_id`),
  KEY `idx_ticket_email_ticket` (`ticket_id`),
  KEY `idx_ticket_email_reply` (`in_reply_to`),
  KEY `fk_ticket_email_account` (`account_id`),
  CONSTRAINT `fk_ticket_email_account` FOREIGN KEY (`account_id`) REFERENCES `mail_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ticket_email_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ticket_escalations`
--

DROP TABLE IF EXISTS `ticket_escalations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `ticket_escalations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `level` tinyint(3) unsigned NOT NULL,
  `level_label` varchar(60) NOT NULL,
  `recipient_user_id` int(10) unsigned DEFAULT NULL,
  `recipient_email` varchar(190) NOT NULL DEFAULT '',
  `status` enum('sent','failed','skipped') NOT NULL DEFAULT 'sent',
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ticket_level` (`ticket_id`,`level`),
  KEY `idx_escalations_created` (`created_at`),
  KEY `fk_ticket_escalations_user` (`recipient_user_id`),
  CONSTRAINT `fk_ticket_escalations_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ticket_escalations_user` FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ticket_events`
--

DROP TABLE IF EXISTS `ticket_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `ticket_events` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `type` enum('create','note','status','assign','mail','time','resolve','field') NOT NULL DEFAULT 'note',
  `message` text DEFAULT NULL,
  `old_value` varchar(100) DEFAULT NULL,
  `new_value` varchar(100) DEFAULT NULL,
  `is_internal` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_te_ticket` (`ticket_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=89 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tickets`
--

DROP TABLE IF EXISTS `tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tickets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_no` varchar(30) NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `device_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `channel` enum('phone','email','portal','onsite','internal') NOT NULL DEFAULT 'phone',
  `category_id` int(10) unsigned DEFAULT NULL,
  `priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `status` enum('new','assigned','in_progress','waiting_customer','waiting_vendor','resolved','closed','cancelled') NOT NULL DEFAULT 'new',
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `first_response_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `response_due_at` datetime DEFAULT NULL,
  `resolve_due_at` datetime DEFAULT NULL,
  `sla_breached` tinyint(1) NOT NULL DEFAULT 0,
  `sla_paused_at` datetime DEFAULT NULL,
  `sla_paused_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `resolution` text DEFAULT NULL,
  `billable` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `ticket_no` (`ticket_no`),
  KEY `idx_t_customer` (`customer_id`),
  KEY `idx_t_status` (`status`),
  KEY `idx_t_assigned` (`assigned_user_id`),
  KEY `idx_t_due` (`resolve_due_at`),
  KEY `idx_t_priority` (`priority`),
  KEY `idx_t_device` (`device_id`)
) ENGINE=InnoDB AUTO_INCREMENT=51 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `time_entries`
--

DROP TABLE IF EXISTS `time_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `time_entries` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `project_id` int(10) unsigned DEFAULT NULL,
  `activity_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `date` date NOT NULL,
  `hours` decimal(5,2) NOT NULL DEFAULT 0.00,
  `rate` decimal(10,2) NOT NULL DEFAULT 0.00,
  `billable` tinyint(1) NOT NULL DEFAULT 1,
  `description` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_time_project` (`project_id`),
  KEY `idx_time_activity` (`activity_id`),
  KEY `idx_time_user` (`user_id`),
  KEY `idx_time_date` (`date`),
  CONSTRAINT `fk_time_activity` FOREIGN KEY (`activity_id`) REFERENCES `activities` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_time_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_time_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_module_permissions`
--

DROP TABLE IF EXISTS `user_module_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_module_permissions` (
  `user_id` int(10) unsigned NOT NULL,
  `module_key` varchar(50) NOT NULL,
  `access` enum('none','view','manage') NOT NULL DEFAULT 'view',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`,`module_key`),
  KEY `idx_ump_module` (`module_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `role` enum('admin','manager','user') NOT NULL DEFAULT 'user',
  `department_id` int(10) unsigned DEFAULT NULL,
  `manager_id` int(10) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_active` (`is_active`),
  KEY `idx_users_department` (`department_id`),
  KEY `idx_users_manager` (`manager_id`),
  CONSTRAINT `fk_users_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_users_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=74 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `vat_rates`
--

DROP TABLE IF EXISTS `vat_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vat_rates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_vat_active` (`is_active`),
  KEY `idx_vat_sort` (`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `vendor_bank_change_requests`
--

DROP TABLE IF EXISTS `vendor_bank_change_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendor_bank_change_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` int(10) unsigned NOT NULL,
  `old_bank_name` varchar(255) DEFAULT NULL,
  `old_iban` varchar(50) DEFAULT NULL,
  `old_account_no` varchar(34) DEFAULT NULL,
  `old_currency` char(3) DEFAULT NULL,
  `new_bank_name` varchar(255) DEFAULT NULL,
  `new_iban` varchar(50) DEFAULT NULL,
  `new_account_no` varchar(34) DEFAULT NULL,
  `new_currency` char(3) DEFAULT NULL,
  `requester_id` int(10) unsigned NOT NULL,
  `approver_id` int(10) unsigned DEFAULT NULL,
  `request_status` enum('pending','approved','rejected','expired','cancelled') NOT NULL DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `approved_at` datetime DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `cancelled_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_vendor_bank_change_vendor` (`vendor_id`),
  KEY `fk_vendor_bank_change_requester` (`requester_id`),
  KEY `fk_vendor_bank_change_approver` (`approver_id`),
  CONSTRAINT `fk_vendor_bank_change_approver` FOREIGN KEY (`approver_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_vendor_bank_change_requester` FOREIGN KEY (`requester_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_vendor_bank_change_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `customers` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Temporary table structure for view `vw_monthly_purchasing_analysis`
--

DROP TABLE IF EXISTS `vw_monthly_purchasing_analysis`;
/*!50001 DROP VIEW IF EXISTS `vw_monthly_purchasing_analysis`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_monthly_purchasing_analysis` AS SELECT
 1 AS `purchase_year`,
  1 AS `purchase_month`,
  1 AS `currency`,
  1 AS `orders_count`,
  1 AS `monthly_total` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_outstanding_pos`
--

DROP TABLE IF EXISTS `vw_outstanding_pos`;
/*!50001 DROP VIEW IF EXISTS `vw_outstanding_pos`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_outstanding_pos` AS SELECT
 1 AS `po_id`,
  1 AS `po_number`,
  1 AS `po_status`,
  1 AS `po_date`,
  1 AS `expected_delivery_date`,
  1 AS `currency`,
  1 AS `po_total`,
  1 AS `vendor_name`,
  1 AS `item_count`,
  1 AS `items_total`,
  1 AS `days_since_order`,
  1 AS `priority_status` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_purchase_on_time_delivery`
--

DROP TABLE IF EXISTS `vw_purchase_on_time_delivery`;
/*!50001 DROP VIEW IF EXISTS `vw_purchase_on_time_delivery`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_purchase_on_time_delivery` AS SELECT
 1 AS `po_id`,
  1 AS `po_no`,
  1 AS `supplier_name`,
  1 AS `expected_delivery`,
  1 AS `received_at`,
  1 AS `delivery_status` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_purchasing_by_product`
--

DROP TABLE IF EXISTS `vw_purchasing_by_product`;
/*!50001 DROP VIEW IF EXISTS `vw_purchasing_by_product`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_purchasing_by_product` AS SELECT
 1 AS `product_name`,
  1 AS `stock_code`,
  1 AS `total_quantity_ordered`,
  1 AS `total_spent`,
  1 AS `order_count`,
  1 AS `currency` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_purchasing_cost_savings`
--

DROP TABLE IF EXISTS `vw_purchasing_cost_savings`;
/*!50001 DROP VIEW IF EXISTS `vw_purchasing_cost_savings`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_purchasing_cost_savings` AS SELECT
 1 AS `supplier_name`,
  1 AS `currency`,
  1 AS `order_count`,
  1 AS `total_spent`,
  1 AS `avg_order_value`,
  1 AS `potential_savings_10pct`,
  1 AS `potential_savings_15pct`,
  1 AS `last_order_date` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_purchasing_summary`
--

DROP TABLE IF EXISTS `vw_purchasing_summary`;
/*!50001 DROP VIEW IF EXISTS `vw_purchasing_summary`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_purchasing_summary` AS SELECT
 1 AS `status`,
  1 AS `total_orders`,
  1 AS `total_spent`,
  1 AS `currency`,
  1 AS `unique_customers`,
  1 AS `unique_suppliers` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_recent_purchase_orders`
--

DROP TABLE IF EXISTS `vw_recent_purchase_orders`;
/*!50001 DROP VIEW IF EXISTS `vw_recent_purchase_orders`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_recent_purchase_orders` AS SELECT
 1 AS `id`,
  1 AS `po_no`,
  1 AS `supplier_name`,
  1 AS `status`,
  1 AS `order_date`,
  1 AS `expected_delivery`,
  1 AS `currency`,
  1 AS `grand_total`,
  1 AS `updated_at` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_vendor_payment_history`
--

DROP TABLE IF EXISTS `vw_vendor_payment_history`;
/*!50001 DROP VIEW IF EXISTS `vw_vendor_payment_history`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_vendor_payment_history` AS SELECT
 1 AS `po_id`,
  1 AS `po_number`,
  1 AS `po_status`,
  1 AS `po_date`,
  1 AS `vendor_name`,
  1 AS `invoice_id`,
  1 AS `invoice_number`,
  1 AS `invoice_amount`,
  1 AS `currency`,
  1 AS `payment_status`,
  1 AS `payment_date`,
  1 AS `days_to_invoice`,
  1 AS `days_to_payment`,
  1 AS `days_since_issue`,
  1 AS `payment_reminder_flag` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_vendor_performance`
--

DROP TABLE IF EXISTS `vw_vendor_performance`;
/*!50001 DROP VIEW IF EXISTS `vw_vendor_performance`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_vendor_performance` AS SELECT
 1 AS `vendor_name`,
  1 AS `currency`,
  1 AS `total_orders`,
  1 AS `completion_rate_pct`,
  1 AS `total_spent`,
  1 AS `avg_order_value`,
  1 AS `delay_rate_pct`,
  1 AS `last_order_date`,
  1 AS `recent_received_count`,
  1 AS `avg_cycle_time_days` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_vendor_risk`
--

DROP TABLE IF EXISTS `vw_vendor_risk`;
/*!50001 DROP VIEW IF EXISTS `vw_vendor_risk`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_vendor_risk` AS SELECT
 1 AS `vendor_name`,
  1 AS `currency`,
  1 AS `total_purchase_orders`,
  1 AS `total_spent`,
  1 AS `open_po_count`,
  1 AS `received_po_count`,
  1 AS `cancelled_po_count`,
  1 AS `po_status`,
  1 AS `financial_exposure_level`,
  1 AS `risk_score_10`,
  1 AS `overdue_invoice_count`,
  1 AS `payment_flag` */;
SET character_set_client = @saved_cs_client;

--
-- Temporary table structure for view `vw_vendor_summary`
--

DROP TABLE IF EXISTS `vw_vendor_summary`;
/*!50001 DROP VIEW IF EXISTS `vw_vendor_summary`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
/*!50001 CREATE VIEW `vw_vendor_summary` AS SELECT
 1 AS `vendor_name`,
  1 AS `currency`,
  1 AS `total_purchase_orders`,
  1 AS `open_po_count`,
  1 AS `received_po_count`,
  1 AS `cancelled_po_count`,
  1 AS `total_spent`,
  1 AS `avg_order_value`,
  1 AS `last_po_date` */;
SET character_set_client = @saved_cs_client;

--
-- Dumping routines for database 'proars_crm'
--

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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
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
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `vw_vendor_summary` AS select coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor') AS `vendor_name`,`po`.`currency` AS `currency`,count(`po`.`id`) AS `total_purchase_orders`,sum(case when `po`.`status` in ('pending','confirmed') then 1 else 0 end) AS `open_po_count`,sum(case when `po`.`status` = 'received' then 1 else 0 end) AS `received_po_count`,sum(case when `po`.`status` = 'cancelled' then 1 else 0 end) AS `cancelled_po_count`,sum(case when `po`.`status` = 'received' then `po`.`grand_total` else 0 end) AS `total_spent`,avg(case when `po`.`status` = 'received' then `po`.`grand_total` else NULL end) AS `avg_order_value`,max(`po`.`updated_at`) AS `last_po_date` from `purchase_orders` `po` where `po`.`deleted_at` is null group by coalesce(nullif(trim(regexp_replace(`po`.`supplier_name`,'[[:space:]]+',' ')),''),'Bilinmiyor'),`po`.`currency` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-15 10:25:09
