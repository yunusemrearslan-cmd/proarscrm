-- proars_crm Database Schema Dump (without foreign key constraints for easy import)
-- Generated from live database: all tables and views
-- Use: mysql -u username -p proars_crm < crm/sql/proars_crm_schema_nokf.sql
-- Complete schema: 78 tables + 11 views (migrations 002-092)
-- The repo's proars_crm.sql + migrate_002-015 only produces 52 tables + 1 view
-- Foreign keys can be added after import if needed

-- --------------------------------------------------------
-- Table structure for `activities`
-- --------------------------------------------------------

CREATE TABLE IF NOT EXISTS `activities` (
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
  KEY `idx_activity_customer` (`customer_id`),
  KEY `idx_activity_project` (`project_id`),
  KEY `idx_activity_deleted` (`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=129 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------
-- Table structure for `app_modules`
-- --------------------------------------------------------

CREATE TABLE IF NOT EXISTS `app_modules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `module_name` varchar(50) NOT NULL,
  `menu_path` varchar(100) DEFAULT NULL,
  `icon` varchar(50) DEFAULT NULL,
  `permission_required` varchar(50) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `module_name` (`module_name`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------
-- Table structure for `audit_log`
-- --------------------------------------------------------

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `table_name` varchar(50) NOT NULL,
  `record_id` int(10) unsigned NOT NULL,
  `action` enum('INSERT','UPDATE','DELETE') NOT NULL,
  `old_values` text DEFAULT NULL,
  `new_values` text DEFAULT NULL,
  `changed_by` int(10) unsigned DEFAULT NULL,
  `changed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_table` (`table_name`,`record_id`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_user` (`changed_by`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;