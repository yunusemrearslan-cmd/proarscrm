/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.19  Distrib 10.11.16-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: proars_crm_qa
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
  `linked_type` enum('quote','order','customer','product','purchase_order','manual','ticket') NOT NULL DEFAULT 'manual',
  `linked_id` int(10) unsigned DEFAULT NULL,
  `call_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `project_id` int(10) unsigned DEFAULT NULL,
  `billable` tinyint(1) NOT NULL DEFAULT 0,
  `rate` decimal(10,2) NOT NULL DEFAULT 0.00,
  `duration_minutes` int(11) NOT NULL DEFAULT 0,
  `due_date` date DEFAULT NULL,
  `start_time` time DEFAULT NULL,
  `end_time` time DEFAULT NULL,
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
  KEY `idx_activity_duration` (`duration_minutes`),
  CONSTRAINT `fk_activity_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_activity_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_activity_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=175 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `activities`
--

LOCK TABLES `activities` WRITE;
/*!40000 ALTER TABLE `activities` DISABLE KEYS */;
('migrate_183_drop_digest.sql','8ac79fd3f9b727a94bc64ca08f644e8f','2027-01-01 00:00:00');
/*!40000 ALTER TABLE `activities` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `app_modules`
--

LOCK TABLES `app_modules` WRITE;
/*!40000 ALTER TABLE `app_modules` DISABLE KEYS */;
INSERT INTO `app_modules` VALUES
('crm.activities','CRM · Aktiviteler','crm',55,1),
('crm.audit','CRM · Yetki & Denetim','crm',95,1),
('crm.calendar','CRM · Takvim','crm',76,1),
('crm.calls','CRM · Çağrı Merkezi','crm',56,1),
('crm.commission','CRM · Hedef & Prim','crm',65,1),
('crm.contracts','CRM · Sözleşmeler','crm',45,1),
('crm.customers','CRM · Müşteriler','crm',30,1),
('crm.dashboard','CRM · Panel','crm',10,1),
('crm.demo','CRM · Demo Takibi','crm',50,1),
('crm.documents','CRM · Belgelerim','crm',60,1),
('crm.email','CRM · E-posta','crm',48,1),
('crm.integrations','CRM · Entegrasyonlar','crm',96,1),
('crm.kvkk','CRM · KVKK & Yedekleme','crm',97,1),
('crm.orders','CRM · Siparişler','crm',75,1),
('crm.products','CRM · Ürünler','crm',40,1),
('crm.purchase','Satın Alım','crm',100,1),
('crm.quotes','CRM · Teklifler','crm',20,1),
('crm.reports','CRM · Raporlar','crm',70,1),
('crm.settings','CRM · Ayarlar','crm',90,1),
('crm.softphone','CRM · WebRTC Telefon','crm',57,1),
('crm.users','CRM · Kullanıcılar','crm',80,1),
('email_module','E-posta Modülü','crm',50,1),
('itsm.calls','IT SM · Çağrı Merkezi','itsm',122,1),
('itsm.changes','IT SM · Değişiklik Yönetimi','itsm',150,1),
('itsm.cmdb','IT SM · CMDB','itsm',160,1),
('itsm.dashboard','IT SM · Servis Paneli','itsm',110,1),
('itsm.devices','IT SM · Cihaz Envanteri','itsm',124,1),
('itsm.field','IT SM · Saha Servisi','itsm',126,1),
('itsm.knowledge','IT SM · Bilgi Bankası','itsm',170,1),
('itsm.problems','IT SM · Sorun Yönetimi','itsm',140,1),
('itsm.reports','IT SM · Servis Raporları','itsm',130,1),
('itsm.settings','IT SM · SLA & AI Ayarları','itsm',180,1),
('itsm.tickets','IT SM · Çağrılar','itsm',120,1);
/*!40000 ALTER TABLE `app_modules` ENABLE KEYS */;
UNLOCK TABLES;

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
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_module` (`module_key`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_record` (`table_name`,`record_id`)
) ENGINE=InnoDB AUTO_INCREMENT=364 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `audit_log`
--

LOCK TABLES `audit_log` WRITE;
/*!40000 ALTER TABLE `audit_log` DISABLE KEYS */;
INSERT INTO `audit_log` VALUES
(322,NULL,'crm.auth','users',0,'login_failed','127.0.0.1','ProarsCRM-QA-HttpRegression/1.0','{\"username\":\"qa_healthseeddash_d535c0f0\"}',NULL,'2026-12-23 19:59:49'),
(323,82,'crm.auth','users',82,'login','127.0.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Freebuff/0.0.212 Chrome/156.0.8078.109 Electron/45.5.0 Safari/537.36','{\"username\":\"qa_ui_view_browser\",\"role\":\"user\"}',NULL,'2026-12-23 20:36:18'),
(324,82,'crm.auth','users',82,'logout','127.0.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Freebuff/0.0.212 Chrome/156.0.8078.109 Electron/45.5.0 Safari/537.36','{\"username\":\"qa_ui_view_browser\"}',NULL,'2026-12-23 20:37:18'),
(325,81,'crm.auth','users',81,'login','127.0.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Freebuff/0.0.212 Chrome/156.0.8078.109 Electron/45.5.0 Safari/537.36','{\"username\":\"qa_ui_manage_browser\",\"role\":\"user\"}',NULL,'2026-12-23 20:37:30'),
(326,0,'crm.calls','calls',1,'create',NULL,NULL,'{\"direction\":\"inbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"qa-pjsip-4bbeff\",\"provider_uniqueid\":null,\"agent_channel_id\":null,\"from_number\":\"05322389107\",\"to_number\":\"101\",\"extension\":\"101\",\"agent_user_id\":null,\"customer_id\":47,\"contact_id\":null,\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:09'),
(327,0,'crm.calls','calls',2,'create',NULL,NULL,'{\"direction\":\"inbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"PJSIP/trunk-qa-4bbeff\",\"provider_uniqueid\":\"qa-link-4bbeff.1\",\"agent_channel_id\":\"PJSIP/101-qa-4bbeff\",\"from_number\":\"05321234567\",\"to_number\":\"101\",\"extension\":\"101\",\"agent_user_id\":null,\"customer_id\":null,\"contact_id\":null,\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(328,0,'crm.calls','calls',3,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_uniqueid\":\"qa-ambiguous-4bbeff\",\"agent_user_id\":null,\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(329,0,'crm.calls','calls',4,'create',NULL,NULL,'{\"direction\":\"inbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"PJSIP/trunk-ambiguous-4bbeff\",\"provider_uniqueid\":\"qa-ambiguous-4bbeff.1\",\"agent_channel_id\":\"PJSIP/101-ambiguous-4bbeff\",\"from_number\":\"00000000000\",\"to_number\":\"101\",\"extension\":\"101\",\"agent_user_id\":null,\"customer_id\":null,\"contact_id\":null,\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(330,0,'crm.calls','calls',5,'create',NULL,NULL,'{\"direction\":\"inbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"PJSIP/trunk-dedup-a-4bbeff\",\"provider_uniqueid\":\"qa-inbound-dedup-4bbeff.1\",\"agent_channel_id\":\"PJSIP/101-dedup-4bbeff\",\"from_number\":\"00000000001\",\"to_number\":\"101\",\"extension\":\"101\",\"agent_user_id\":null,\"customer_id\":null,\"contact_id\":null,\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(331,0,'crm.calls','calls',6,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"to_number\":\"05327770001\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(332,0,'crm.calls','calls',7,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"to_number\":\"05327770002\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(333,0,'crm.calls','calls',8,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"to_number\":\"05327770003\",\"provider_call_id\":\"PJSIP/trunk-race-4bbeff\",\"agent_channel_id\":\"PJSIP/101-race-4bbeff\",\"provider_uniqueid\":\"race-uid-4bbeff\",\"originate_action_id\":\"race-action-4bbeff\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:11'),
(334,0,'crm.calls','calls',9,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"to_number\":\"05328880001\",\"agent_channel_id\":\"cust-ari-4bbeff\",\"provider_call_id\":\"cust-ari-4bbeff\",\"provider_uniqueid\":\"ari-4bbeff\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:11'),
(335,0,'crm.calls','calls',10,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"missing-ch-4bbeff\",\"to_number\":\"05329990001\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(336,0,'crm.calls','calls',11,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"active-ch-4bbeff\",\"to_number\":\"05329990002\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(337,0,'crm.calls','calls',12,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"recent-ch-4bbeff\",\"to_number\":\"05329990003\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(338,0,'crm.calls','calls',13,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"agent_channel_id\":\"active-agent-4bbeff\",\"provider_call_id\":null,\"to_number\":\"05329990004\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(339,0,'crm.calls','calls',14,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"mock-recovery-ch-4bbeff\",\"to_number\":\"05329990005\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(340,0,'crm.calls','calls',15,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":\"mock-noworker-4bbeff\",\"to_number\":\"05329990010\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(341,0,'crm.calls','calls',16,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":\"mock-orphan-4bbeff\",\"to_number\":\"05329990015\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(342,0,'crm.calls','calls',17,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"fail-ch-4bbeff\",\"to_number\":\"05329990011\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(343,0,'crm.calls','calls',18,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"asterisk\",\"provider_call_id\":\"throw-ch-4bbeff\",\"to_number\":\"05329990012\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(344,0,'crm.calls','calls',19,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":null,\"to_number\":\"05329990013\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(345,0,'crm.calls','calls',20,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":null,\"to_number\":\"05329990013\",\"status\":\"answered\"}',NULL,'2026-12-24 05:27:12'),
(346,0,'crm.calls','calls',21,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":null,\"to_number\":\"05329990013\",\"status\":\"held\"}',NULL,'2026-12-24 05:27:12'),
(347,0,'crm.calls','calls',22,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"provider_call_id\":null,\"to_number\":\"05329990014\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(348,0,'crm.calls','calls',23,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(349,0,'crm.calls','calls',25,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(350,0,'crm.calls','calls',26,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(351,0,'crm.calls','calls',27,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(352,0,'crm.calls','calls',31,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(353,0,'crm.calls','calls',32,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(354,0,'crm.calls','calls',33,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(355,0,'crm.calls','calls',29,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(356,0,'crm.calls','calls',34,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(357,0,'crm.calls','calls',35,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(358,0,'crm.calls','calls',36,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(359,0,'crm.calls','calls',37,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(360,0,'crm.calls','calls',38,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(361,0,'crm.calls','calls',30,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(362,0,'crm.calls','calls',39,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12'),
(363,0,'crm.calls','calls',40,'create',NULL,NULL,'{\"direction\":\"outbound\",\"provider\":\"mock\",\"to_number\":\"05320000000\",\"status\":\"ringing\"}',NULL,'2026-12-24 05:27:12');
/*!40000 ALTER TABLE `audit_log` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `backups`
--

LOCK TABLES `backups` WRITE;
/*!40000 ALTER TABLE `backups` DISABLE KEYS */;
/*!40000 ALTER TABLE `backups` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `bank_accounts`
--

LOCK TABLES `bank_accounts` WRITE;
/*!40000 ALTER TABLE `bank_accounts` DISABLE KEYS */;
/*!40000 ALTER TABLE `bank_accounts` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `calendar_subscriptions`
--

LOCK TABLES `calendar_subscriptions` WRITE;
/*!40000 ALTER TABLE `calendar_subscriptions` DISABLE KEYS */;
/*!40000 ALTER TABLE `calendar_subscriptions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `call_events`
--

DROP TABLE IF EXISTS `call_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `call_events` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `call_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `event_type` varchar(40) NOT NULL,
  `message` varchar(500) DEFAULT NULL,
  `payload_json` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_call_events_call` (`call_id`)
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `call_events`
--

LOCK TABLES `call_events` WRITE;
/*!40000 ALTER TABLE `call_events` DISABLE KEYS */;
/*!40000 ALTER TABLE `call_events` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `call_notes`
--

DROP TABLE IF EXISTS `call_notes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `call_notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `call_id` int(10) unsigned NOT NULL,
  `author_user_id` int(10) unsigned NOT NULL,
  `body` mediumtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_call_notes_call_author` (`call_id`,`author_user_id`),
  KEY `idx_call_notes_call` (`call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `call_notes`
--

LOCK TABLES `call_notes` WRITE;
/*!40000 ALTER TABLE `call_notes` DISABLE KEYS */;
/*!40000 ALTER TABLE `call_notes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `call_outcomes`
--

DROP TABLE IF EXISTS `call_outcomes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `call_outcomes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(50) NOT NULL,
  `label` varchar(150) NOT NULL,
  `badge` varchar(30) NOT NULL DEFAULT 'secondary',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_call_outcomes_code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `call_outcomes`
--

LOCK TABLES `call_outcomes` WRITE;
/*!40000 ALTER TABLE `call_outcomes` DISABLE KEYS */;
INSERT INTO `call_outcomes` VALUES
(1,'reached','Ulaşıldı','success',10,1,1,'2026-12-23 02:29:59','2026-12-23 02:29:59'),
(2,'unreached','Ulaşılmadı','danger',20,1,1,'2026-12-23 02:29:59','2026-12-23 02:29:59'),
(3,'unavailable','Müsaitliği olmadığı için görüşülemedi','warning',30,1,1,'2026-12-23 02:29:59','2026-12-23 02:29:59'),
(4,'wrong_number','Yanlış numara','dark',40,1,1,'2026-12-23 02:29:59','2026-12-23 02:29:59'),
(5,'callback_requested','Geri arama istendi','info',50,1,1,'2026-12-23 02:29:59','2026-12-23 02:29:59');
/*!40000 ALTER TABLE `call_outcomes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `call_participants`
--

DROP TABLE IF EXISTS `call_participants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `call_participants` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `call_id` int(10) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'third',
  `number` varchar(40) DEFAULT NULL,
  `extension` varchar(30) DEFAULT NULL,
  `channel_id` varchar(128) DEFAULT NULL,
  `bridge_id` varchar(128) DEFAULT NULL,
  `joined_at` datetime NOT NULL DEFAULT current_timestamp(),
  `left_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_call_participants_call` (`call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `call_participants`
--

LOCK TABLES `call_participants` WRITE;
/*!40000 ALTER TABLE `call_participants` DISABLE KEYS */;
/*!40000 ALTER TABLE `call_participants` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `calls`
--

DROP TABLE IF EXISTS `calls`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `calls` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `call_no` varchar(30) NOT NULL,
  `direction` enum('inbound','outbound') NOT NULL DEFAULT 'outbound',
  `provider` varchar(30) NOT NULL DEFAULT 'mock',
  `provider_call_id` varchar(128) DEFAULT NULL,
  `provider_uniqueid` varchar(128) DEFAULT NULL,
  `agent_channel_id` varchar(128) DEFAULT NULL,
  `originate_action_id` varchar(64) DEFAULT NULL,
  `from_number` varchar(40) DEFAULT NULL,
  `to_number` varchar(40) DEFAULT NULL,
  `extension` varchar(30) DEFAULT NULL,
  `agent_user_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `linked_type` varchar(30) NOT NULL DEFAULT 'none',
  `linked_id` int(10) unsigned DEFAULT NULL,
  `activity_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `status` enum('ringing','answered','held','ended') NOT NULL DEFAULT 'ringing',
  `outcome_id` int(10) unsigned DEFAULT NULL,
  `interaction_note` mediumtext DEFAULT NULL,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `answered_at` datetime DEFAULT NULL,
  `ended_at` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_calls_no` (`call_no`),
  UNIQUE KEY `uq_calls_provider_call` (`provider`,`provider_call_id`),
  KEY `idx_calls_agent` (`agent_user_id`),
  KEY `idx_calls_customer` (`customer_id`),
  KEY `idx_calls_status` (`status`),
  KEY `idx_calls_created` (`created_at`),
  KEY `idx_calls_ticket` (`ticket_id`),
  KEY `idx_calls_provider_uniqueid` (`provider_uniqueid`),
  KEY `idx_calls_originate_action` (`originate_action_id`),
  KEY `idx_calls_call_no` (`call_no`),
  KEY `idx_call_deleted` (`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `calls`
--

LOCK TABLES `calls` WRITE;
/*!40000 ALTER TABLE `calls` DISABLE KEYS */;
/*!40000 ALTER TABLE `calls` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `change_cmdb_items`
--

DROP TABLE IF EXISTS `change_cmdb_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `change_cmdb_items` (
  `change_id` int(10) unsigned NOT NULL,
  `cmdb_item_id` int(10) unsigned NOT NULL,
  `impact_level` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`change_id`,`cmdb_item_id`),
  KEY `idx_cci_item` (`cmdb_item_id`),
  CONSTRAINT `fk_cci_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cci_item` FOREIGN KEY (`cmdb_item_id`) REFERENCES `cmdb_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `change_cmdb_items`
--

LOCK TABLES `change_cmdb_items` WRITE;
/*!40000 ALTER TABLE `change_cmdb_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `change_cmdb_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `changes`
--

DROP TABLE IF EXISTS `changes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `changes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `change_no` varchar(30) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('draft','assessment','approval','implementing','review','done','cancelled') NOT NULL DEFAULT 'draft',
  `change_type` enum('standard','normal','emergency') NOT NULL DEFAULT 'normal',
  `risk` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `impact` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `urgency` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `problem_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `implementation_plan` text DEFAULT NULL,
  `rollback_plan` text DEFAULT NULL,
  `test_plan` text DEFAULT NULL,
  `scheduled_start` datetime DEFAULT NULL,
  `scheduled_end` datetime DEFAULT NULL,
  `implemented_at` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_change_no` (`change_no`),
  KEY `idx_change_status` (`status`),
  KEY `idx_change_assigned` (`assigned_user_id`),
  KEY `idx_change_problem` (`problem_id`),
  KEY `idx_change_ticket` (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `changes`
--

LOCK TABLES `changes` WRITE;
/*!40000 ALTER TABLE `changes` DISABLE KEYS */;
/*!40000 ALTER TABLE `changes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `cmdb_items`
--

DROP TABLE IF EXISTS `cmdb_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cmdb_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ci_no` varchar(30) NOT NULL,
  `name` varchar(190) NOT NULL,
  `ci_type` enum('server','network','workstation','printer','application','service','database','other') NOT NULL DEFAULT 'other',
  `status` enum('in_use','in_stock','maintenance','retired','planned') NOT NULL DEFAULT 'in_use',
  `environment` enum('production','test','development') NOT NULL DEFAULT 'production',
  `criticality` enum('low','medium','high','critical') NOT NULL DEFAULT 'medium',
  `customer_id` int(10) unsigned DEFAULT NULL,
  `device_id` int(10) unsigned DEFAULT NULL,
  `location` varchar(190) DEFAULT NULL,
  `manufacturer` varchar(120) DEFAULT NULL,
  `model` varchar(120) DEFAULT NULL,
  `serial_no` varchar(120) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `support_group` varchar(120) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ci_no` (`ci_no`),
  KEY `idx_ci_type` (`ci_type`),
  KEY `idx_ci_customer` (`customer_id`),
  KEY `idx_ci_device` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cmdb_items`
--

LOCK TABLES `cmdb_items` WRITE;
/*!40000 ALTER TABLE `cmdb_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `cmdb_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `contract_documents`
--

DROP TABLE IF EXISTS `contract_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `contract_documents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_id` int(10) unsigned NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `stored_name` varchar(255) NOT NULL,
  `mime_type` varchar(120) NOT NULL DEFAULT 'application/octet-stream',
  `file_size` int(10) unsigned NOT NULL DEFAULT 0,
  `uploaded_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_contract_documents_contract` (`contract_id`),
  CONSTRAINT `fk_contract_documents_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `contract_documents`
--

LOCK TABLES `contract_documents` WRITE;
/*!40000 ALTER TABLE `contract_documents` DISABLE KEYS */;
/*!40000 ALTER TABLE `contract_documents` ENABLE KEYS */;
UNLOCK TABLES;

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
  `reminder_sent_at` datetime DEFAULT NULL,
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
-- Dumping data for table `contracts`
--

LOCK TABLES `contracts` WRITE;
/*!40000 ALTER TABLE `contracts` DISABLE KEYS */;
/*!40000 ALTER TABLE `contracts` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_contacts`
--

LOCK TABLES `customer_contacts` WRITE;
/*!40000 ALTER TABLE `customer_contacts` DISABLE KEYS */;
/*!40000 ALTER TABLE `customer_contacts` ENABLE KEYS */;
UNLOCK TABLES;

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
  KEY `idx_dev_warranty` (`warranty_end`),
  KEY `idx_customer_devices_serial_no` (`serial_no`),
  KEY `idx_customer_devices_brand` (`brand`),
  KEY `idx_customer_devices_model` (`model`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_devices`
--

LOCK TABLES `customer_devices` WRITE;
/*!40000 ALTER TABLE `customer_devices` DISABLE KEYS */;
/*!40000 ALTER TABLE `customer_devices` ENABLE KEYS */;
UNLOCK TABLES;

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
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_customer_type` (`customer_type`),
  KEY `idx_customer_active` (`is_active`),
  KEY `idx_customer_company` (`company_name`),
  KEY `idx_customer_name` (`first_name`,`last_name`),
  KEY `idx_customers_company_name` (`company_name`),
  KEY `idx_customers_first_name` (`first_name`),
  KEY `idx_customers_last_name` (`last_name`),
  KEY `idx_customer_deleted` (`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=56 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customers`
--

LOCK TABLES `customers` WRITE;
/*!40000 ALTER TABLE `customers` DISABLE KEYS */;
/*!40000 ALTER TABLE `customers` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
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
-- Dumping data for table `demo_tracking`
--

LOCK TABLES `demo_tracking` WRITE;
/*!40000 ALTER TABLE `demo_tracking` DISABLE KEYS */;
/*!40000 ALTER TABLE `demo_tracking` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `demo_tracking_item_serials`
--

LOCK TABLES `demo_tracking_item_serials` WRITE;
/*!40000 ALTER TABLE `demo_tracking_item_serials` DISABLE KEYS */;
/*!40000 ALTER TABLE `demo_tracking_item_serials` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `demo_tracking_items`
--

LOCK TABLES `demo_tracking_items` WRITE;
/*!40000 ALTER TABLE `demo_tracking_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `demo_tracking_items` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `departments`
--

LOCK TABLES `departments` WRITE;
/*!40000 ALTER TABLE `departments` DISABLE KEYS */;
INSERT INTO `departments` VALUES
(2,'IT Destek','IT','IT destek ve servis ekibi',1,'2026-12-23 02:29:58','2026-12-23 02:29:58');
/*!40000 ALTER TABLE `departments` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `document_sequences`
--

LOCK TABLES `document_sequences` WRITE;
/*!40000 ALTER TABLE `document_sequences` DISABLE KEYS */;
/*!40000 ALTER TABLE `document_sequences` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `documents`
--

LOCK TABLES `documents` WRITE;
/*!40000 ALTER TABLE `documents` DISABLE KEYS */;
/*!40000 ALTER TABLE `documents` ENABLE KEYS */;
UNLOCK TABLES;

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
  KEY `idx_fj_planned` (`planned_start`),
  KEY `idx_field_jobs_job_no` (`job_no`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `field_jobs`
--

LOCK TABLES `field_jobs` WRITE;
/*!40000 ALTER TABLE `field_jobs` DISABLE KEYS */;
/*!40000 ALTER TABLE `field_jobs` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `footnotes`
--

LOCK TABLES `footnotes` WRITE;
/*!40000 ALTER TABLE `footnotes` DISABLE KEYS */;
/*!40000 ALTER TABLE `footnotes` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `frontpages`
--

LOCK TABLES `frontpages` WRITE;
/*!40000 ALTER TABLE `frontpages` DISABLE KEYS */;
/*!40000 ALTER TABLE `frontpages` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `integration_deliveries`
--

LOCK TABLES `integration_deliveries` WRITE;
/*!40000 ALTER TABLE `integration_deliveries` DISABLE KEYS */;
/*!40000 ALTER TABLE `integration_deliveries` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `integrations`
--

LOCK TABLES `integrations` WRITE;
/*!40000 ALTER TABLE `integrations` DISABLE KEYS */;
/*!40000 ALTER TABLE `integrations` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `invoice_duplicates`
--

LOCK TABLES `invoice_duplicates` WRITE;
/*!40000 ALTER TABLE `invoice_duplicates` DISABLE KEYS */;
/*!40000 ALTER TABLE `invoice_duplicates` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=243 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoice_items`
--

LOCK TABLES `invoice_items` WRITE;
/*!40000 ALTER TABLE `invoice_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `invoice_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `invoice_payment_exceptions`
--

DROP TABLE IF EXISTS `invoice_payment_exceptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_payment_exceptions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `requested_by` int(10) unsigned NOT NULL,
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reason` varchar(255) NOT NULL,
  `three_way_status` varchar(32) DEFAULT NULL,
  `duplicate_status` varchar(64) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_invoice_payment_exceptions_invoice` (`invoice_id`),
  KEY `idx_invoice_payment_exceptions_status` (`status`),
  CONSTRAINT `fk_invoice_payment_exceptions_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoice_payment_exceptions`
--

LOCK TABLES `invoice_payment_exceptions` WRITE;
/*!40000 ALTER TABLE `invoice_payment_exceptions` DISABLE KEYS */;
/*!40000 ALTER TABLE `invoice_payment_exceptions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `invoice_payment_releases`
--

DROP TABLE IF EXISTS `invoice_payment_releases`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_payment_releases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `released_at` datetime NOT NULL,
  `reason` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_inv` (`invoice_id`),
  KEY `idx_user` (`user_id`),
  CONSTRAINT `fk_release_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_release_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoice_payment_releases`
--

LOCK TABLES `invoice_payment_releases` WRITE;
/*!40000 ALTER TABLE `invoice_payment_releases` DISABLE KEYS */;
/*!40000 ALTER TABLE `invoice_payment_releases` ENABLE KEYS */;
UNLOCK TABLES;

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
  `reminder_sent_at` datetime DEFAULT NULL,
  `payment_method` varchar(50) DEFAULT NULL,
  `released_by` int(10) unsigned DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `release_reason` varchar(100) DEFAULT NULL,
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
) ENGINE=InnoDB AUTO_INCREMENT=10000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoices`
--

LOCK TABLES `invoices` WRITE;
/*!40000 ALTER TABLE `invoices` DISABLE KEYS */;
INSERT INTO `invoices` VALUES
(9998,'INV-2026-001',NULL,9999,NULL,'paid',NULL,'pending',178800.00,29800.00,0.00,0.00,'TRY',NULL,'TRY',NULL,1.000000,1.000000,'2026-01-01','2026-01-01','2026-02-15','2026-01-22',NULL,'bank transfer',NULL,NULL,NULL,'Laptop ve monitor seti fatürası',NULL,'2026-01-20 07:00:00','2026-01-25 11:30:00'),
(9999,'INV-2026-002',NULL,10000,NULL,'',NULL,'pending',12960.00,2160.00,0.00,0.00,'TRY',NULL,'TRY',NULL,1.000000,1.000000,'2026-01-01','2026-01-01','2026-03-15',NULL,NULL,'credit card',NULL,NULL,NULL,'Sunucu ve depolama çözümü fatürası - hâlâ bekliyor',NULL,'2026-02-15 11:30:00','2026-02-15 11:30:00');
/*!40000 ALTER TABLE `invoices` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `itsm_ai_logs`
--

DROP TABLE IF EXISTS `itsm_ai_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `itsm_ai_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `feature` enum('classify','assist') NOT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `model` varchar(120) DEFAULT NULL,
  `status` enum('ok','error','disabled') NOT NULL,
  `latency_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `error_message` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ai_log_feature` (`feature`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `itsm_ai_logs`
--

LOCK TABLES `itsm_ai_logs` WRITE;
/*!40000 ALTER TABLE `itsm_ai_logs` DISABLE KEYS */;
/*!40000 ALTER TABLE `itsm_ai_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `itsm_priority_matrix`
--

DROP TABLE IF EXISTS `itsm_priority_matrix`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `itsm_priority_matrix` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `impact` tinyint(3) unsigned NOT NULL COMMENT '1=Düşük, 2=Orta, 3=Yüksek',
  `urgency` tinyint(3) unsigned NOT NULL COMMENT '1=Düşük, 2=Orta, 3=Yüksek',
  `priority` enum('low','normal','high','critical') NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_matrix_pair` (`impact`,`urgency`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `itsm_priority_matrix`
--

LOCK TABLES `itsm_priority_matrix` WRITE;
/*!40000 ALTER TABLE `itsm_priority_matrix` DISABLE KEYS */;
INSERT INTO `itsm_priority_matrix` VALUES
(1,3,3,'critical'),
(2,3,2,'high'),
(3,3,1,'normal'),
(4,2,3,'high'),
(5,2,2,'normal'),
(6,2,1,'low'),
(7,1,3,'normal'),
(8,1,2,'low'),
(9,1,1,'low');
/*!40000 ALTER TABLE `itsm_priority_matrix` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `kb_articles`
--

DROP TABLE IF EXISTS `kb_articles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `kb_articles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `article_no` varchar(30) NOT NULL,
  `title` varchar(255) NOT NULL,
  `summary` varchar(500) DEFAULT NULL,
  `content` mediumtext DEFAULT NULL,
  `category` varchar(100) DEFAULT NULL,
  `tags` varchar(255) DEFAULT NULL,
  `status` enum('draft','review','published','archived') NOT NULL DEFAULT 'draft',
  `visibility` enum('internal','public') NOT NULL DEFAULT 'internal',
  `module_scope` enum('general','ticket','incident','problem','change','cmdb') NOT NULL DEFAULT 'general',
  `author_id` int(10) unsigned DEFAULT NULL,
  `view_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `published_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_kb_no` (`article_no`),
  KEY `idx_kb_status` (`status`),
  KEY `idx_kb_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `kb_articles`
--

LOCK TABLES `kb_articles` WRITE;
/*!40000 ALTER TABLE `kb_articles` DISABLE KEYS */;
/*!40000 ALTER TABLE `kb_articles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `kb_links`
--

DROP TABLE IF EXISTS `kb_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `kb_links` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `article_id` int(10) unsigned NOT NULL,
  `entity_type` enum('ticket','problem','change','cmdb') NOT NULL,
  `entity_id` int(10) unsigned NOT NULL,
  `link_type` enum('suggested','applied','related') NOT NULL DEFAULT 'related',
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_kb_link` (`article_id`,`entity_type`,`entity_id`),
  KEY `idx_kb_link_entity` (`entity_type`,`entity_id`),
  CONSTRAINT `fk_kb_link_article` FOREIGN KEY (`article_id`) REFERENCES `kb_articles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `kb_links`
--

LOCK TABLES `kb_links` WRITE;
/*!40000 ALTER TABLE `kb_links` DISABLE KEYS */;
/*!40000 ALTER TABLE `kb_links` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `kvkk_consents`
--

LOCK TABLES `kvkk_consents` WRITE;
/*!40000 ALTER TABLE `kvkk_consents` DISABLE KEYS */;
/*!40000 ALTER TABLE `kvkk_consents` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `kvkk_requests`
--

LOCK TABLES `kvkk_requests` WRITE;
/*!40000 ALTER TABLE `kvkk_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `kvkk_requests` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=30 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `login_attempts`
--

LOCK TABLES `login_attempts` WRITE;
/*!40000 ALTER TABLE `login_attempts` DISABLE KEYS */;
/*!40000 ALTER TABLE `login_attempts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_accounts`
--

DROP TABLE IF EXISTS `mail_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `host` varchar(190) NOT NULL,
  `port` smallint(5) unsigned NOT NULL DEFAULT 993,
  `encryption` enum('ssl','tls','none') NOT NULL DEFAULT 'ssl',
  `username` varchar(190) NOT NULL,
  `password` varchar(255) NOT NULL,
  `folder` varchar(100) NOT NULL DEFAULT 'INBOX',
  `sent_folder` varchar(100) NOT NULL DEFAULT 'Sent',
  `sync_sent` tinyint(1) NOT NULL DEFAULT 1,
  `last_sent_uid` bigint(20) unsigned NOT NULL DEFAULT 0,
  `sent_uidvalidity` int(10) unsigned NOT NULL DEFAULT 0,
  `smtp_host` varchar(190) DEFAULT NULL,
  `smtp_port` smallint(5) unsigned DEFAULT NULL,
  `smtp_encryption` enum('ssl','tls','none') DEFAULT NULL,
  `smtp_username` varchar(190) DEFAULT NULL,
  `smtp_password` varchar(255) DEFAULT NULL,
  `smtp_from_email` varchar(190) DEFAULT NULL,
  `signature_html` text DEFAULT NULL,
  `auth_type` enum('password','oauth') NOT NULL DEFAULT 'password',
  `oauth_provider` varchar(20) DEFAULT NULL,
  `oauth_client_id` varchar(190) DEFAULT NULL,
  `oauth_client_secret` varchar(255) DEFAULT NULL,
  `oauth_refresh_token` varchar(512) DEFAULT NULL,
  `oauth_access_token` varchar(512) DEFAULT NULL,
  `oauth_expires_at` datetime DEFAULT NULL,
  `oauth_scope` varchar(255) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `sync_interval_minutes` smallint(5) unsigned NOT NULL DEFAULT 5,
  `category_id` int(10) unsigned DEFAULT NULL,
  `default_priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_uid` int(10) unsigned NOT NULL DEFAULT 0,
  `uidvalidity` int(10) unsigned NOT NULL DEFAULT 0,
  `last_checked_at` datetime DEFAULT NULL,
  `last_status` varchar(255) DEFAULT NULL,
  `error_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_accounts`
--

LOCK TABLES `mail_accounts` WRITE;
/*!40000 ALTER TABLE `mail_accounts` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_accounts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_attachments`
--

DROP TABLE IF EXISTS `mail_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint(20) unsigned NOT NULL,
  `filename` varchar(255) NOT NULL,
  `content_type` varchar(150) NOT NULL DEFAULT 'application/octet-stream',
  `size_bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `content_id` varchar(255) DEFAULT NULL,
  `is_inline` tinyint(1) NOT NULL DEFAULT 0,
  `file_path` varchar(255) DEFAULT NULL,
  `content` longblob DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mail_att_message` (`message_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_attachments`
--

LOCK TABLES `mail_attachments` WRITE;
/*!40000 ALTER TABLE `mail_attachments` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_attachments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_copies`
--

DROP TABLE IF EXISTS `mail_copies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_copies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` varchar(40) NOT NULL,
  `entity_id` int(10) unsigned NOT NULL,
  `source_message_id` bigint(20) unsigned DEFAULT NULL,
  `account_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `direction` enum('in','out') NOT NULL DEFAULT 'in',
  `from_name` varchar(190) DEFAULT NULL,
  `from_email` varchar(190) NOT NULL DEFAULT '',
  `to_emails` text DEFAULT NULL,
  `cc_emails` text DEFAULT NULL,
  `subject` varchar(500) DEFAULT NULL,
  `body_text` mediumtext DEFAULT NULL,
  `body_html` mediumtext DEFAULT NULL,
  `snippet` varchar(300) DEFAULT NULL,
  `has_attachments` tinyint(1) NOT NULL DEFAULT 0,
  `message_date` datetime DEFAULT NULL,
  `original_folder` varchar(20) NOT NULL DEFAULT 'inbox',
  `copied_by` int(10) unsigned DEFAULT NULL,
  `copied_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mail_copy_entity` (`entity_type`,`entity_id`),
  KEY `idx_mail_copy_source` (`source_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_copies`
--

LOCK TABLES `mail_copies` WRITE;
/*!40000 ALTER TABLE `mail_copies` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_copies` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_copy_attachments`
--

DROP TABLE IF EXISTS `mail_copy_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_copy_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `copy_id` bigint(20) unsigned NOT NULL,
  `filename` varchar(255) NOT NULL,
  `content_type` varchar(150) NOT NULL DEFAULT 'application/octet-stream',
  `size_bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `content` longblob DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mail_copy_att_copy` (`copy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_copy_attachments`
--

LOCK TABLES `mail_copy_attachments` WRITE;
/*!40000 ALTER TABLE `mail_copy_attachments` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_copy_attachments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_entity_attachments`
--

DROP TABLE IF EXISTS `mail_entity_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_entity_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` varchar(40) NOT NULL,
  `entity_id` int(10) unsigned NOT NULL,
  `source_message_id` bigint(20) unsigned DEFAULT NULL,
  `source_attachment_id` bigint(20) unsigned DEFAULT NULL,
  `filename` varchar(255) NOT NULL,
  `content_type` varchar(150) NOT NULL DEFAULT 'application/octet-stream',
  `size_bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `content` longblob DEFAULT NULL,
  `uploaded_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mail_entity_att` (`entity_type`,`entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_entity_attachments`
--

LOCK TABLES `mail_entity_attachments` WRITE;
/*!40000 ALTER TABLE `mail_entity_attachments` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_entity_attachments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_folders`
--

DROP TABLE IF EXISTS `mail_folders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_folders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mail_folder_user_name` (`user_id`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_folders`
--

LOCK TABLES `mail_folders` WRITE;
/*!40000 ALTER TABLE `mail_folders` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_folders` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_links`
--

DROP TABLE IF EXISTS `mail_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint(20) unsigned NOT NULL,
  `entity_type` varchar(40) NOT NULL,
  `entity_id` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mail_link` (`message_id`,`entity_type`,`entity_id`),
  KEY `idx_mail_link_entity` (`entity_type`,`entity_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_links`
--

LOCK TABLES `mail_links` WRITE;
/*!40000 ALTER TABLE `mail_links` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_links` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_messages`
--

DROP TABLE IF EXISTS `mail_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `folder` enum('inbox','sent','drafts','trash') NOT NULL DEFAULT 'inbox',
  `custom_folder` varchar(100) DEFAULT NULL,
  `folder_before_trash` varchar(100) DEFAULT NULL,
  `snooze_until` datetime DEFAULT NULL,
  `direction` enum('in','out') NOT NULL DEFAULT 'in',
  `imap_uid` bigint(20) unsigned DEFAULT NULL,
  `imap_folder` varchar(100) DEFAULT NULL,
  `message_id` varchar(255) DEFAULT NULL,
  `in_reply_to` varchar(255) DEFAULT NULL,
  `refs` text DEFAULT NULL,
  `thread_id` bigint(20) unsigned DEFAULT NULL,
  `from_name` varchar(190) DEFAULT NULL,
  `from_email` varchar(190) NOT NULL DEFAULT '',
  `to_emails` text DEFAULT NULL,
  `cc_emails` text DEFAULT NULL,
  `bcc_emails` text DEFAULT NULL,
  `subject` varchar(500) DEFAULT NULL,
  `body_text` mediumtext DEFAULT NULL,
  `body_html` mediumtext DEFAULT NULL,
  `snippet` varchar(300) DEFAULT NULL,
  `has_attachments` tinyint(1) NOT NULL DEFAULT 0,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `is_starred` tinyint(1) NOT NULL DEFAULT 0,
  `is_answered` tinyint(1) NOT NULL DEFAULT 0,
  `is_forwarded` tinyint(1) NOT NULL DEFAULT 0,
  `send_status` enum('none','queued','sent','simulated','failed') NOT NULL DEFAULT 'none',
  `sent_at` datetime DEFAULT NULL,
  `received_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mail_account_folder_uid` (`account_id`,`imap_folder`,`imap_uid`),
  KEY `idx_mail_user_folder` (`user_id`,`folder`,`received_at`),
  KEY `idx_mail_folder_deleted` (`folder`,`deleted_at`),
  KEY `idx_mail_custom_folder` (`user_id`,`custom_folder`),
  KEY `idx_mail_imap_folder` (`account_id`,`imap_folder`,`imap_uid`),
  KEY `idx_mail_thread` (`user_id`,`thread_id`),
  KEY `idx_mail_starred` (`user_id`,`is_starred`),
  KEY `idx_mail_list` (`user_id`,`folder`,`deleted_at`,`created_at`),
  KEY `idx_mail_star` (`user_id`,`is_starred`,`deleted_at`),
  KEY `idx_mail_received` (`user_id`,`received_at`),
  KEY `idx_mail_messages_snooze` (`snooze_until`)
) ENGINE=InnoDB AUTO_INCREMENT=55 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_messages`
--

LOCK TABLES `mail_messages` WRITE;
/*!40000 ALTER TABLE `mail_messages` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_messages` ENABLE KEYS */;
UNLOCK TABLES;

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
  `status` enum('sent','failed','skipped','queued','test') NOT NULL DEFAULT 'queued',
  `error_message` text DEFAULT NULL,
  `context` varchar(50) DEFAULT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `resent_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `bounced_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_mail_outbox_created` (`created_at`),
  KEY `idx_mail_outbox_status` (`status`),
  KEY `idx_mail_outbox_related` (`related_type`,`related_id`)
) ENGINE=InnoDB AUTO_INCREMENT=72 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_outbox`
--

LOCK TABLES `mail_outbox` WRITE;
/*!40000 ALTER TABLE `mail_outbox` DISABLE KEYS */;
INSERT INTO `mail_outbox` VALUES
(71,'qa-alici-0@example.invalid',NULL,'QA retry test 3fce10','','skipped','SMTP yapılandırılmadı; gönderim simüle edildi.','email_module',NULL,NULL,103,'2026-12-25 01:29:55',NULL,NULL,NULL);
/*!40000 ALTER TABLE `mail_outbox` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_outbox_archive`
--

DROP TABLE IF EXISTS `mail_outbox_archive`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_outbox_archive` (
  `id` bigint(20) unsigned NOT NULL,
  `to_emails` varchar(1000) NOT NULL,
  `cc_emails` varchar(1000) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `body` mediumtext NOT NULL,
  `status` enum('sent','failed','skipped') NOT NULL,
  `error_message` text DEFAULT NULL,
  `context` varchar(50) NOT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `resent_at` datetime DEFAULT NULL,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_context_created` (`context`,`created_at`),
  KEY `idx_status_created` (`status`,`created_at`),
  KEY `idx_archived_at` (`archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_outbox_archive`
--

LOCK TABLES `mail_outbox_archive` WRITE;
/*!40000 ALTER TABLE `mail_outbox_archive` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_outbox_archive` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_pending_import`
--

DROP TABLE IF EXISTS `mail_pending_import`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_pending_import` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` varchar(255) NOT NULL,
  `from_email` varchar(190) NOT NULL,
  `subject` varchar(500) NOT NULL DEFAULT '',
  `body_text` mediumtext NOT NULL,
  `received_at` datetime DEFAULT NULL,
  `status` enum('pending','reviewed','processed') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pending_message_id` (`message_id`),
  KEY `idx_pending_email` (`from_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_pending_import`
--

LOCK TABLES `mail_pending_import` WRITE;
/*!40000 ALTER TABLE `mail_pending_import` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_pending_import` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_saved_searches`
--

DROP TABLE IF EXISTS `mail_saved_searches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_saved_searches` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `filters` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mail_saved_search_user_name` (`user_id`,`name`),
  KEY `idx_mail_saved_search_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_saved_searches`
--

LOCK TABLES `mail_saved_searches` WRITE;
/*!40000 ALTER TABLE `mail_saved_searches` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_saved_searches` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `mail_send_queue`
--

DROP TABLE IF EXISTS `mail_send_queue`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `mail_send_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint(20) unsigned NOT NULL,
  `account_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `mode` varchar(20) NOT NULL DEFAULT 'new',
  `send_after` datetime NOT NULL,
  `status` enum('queued','sending','sent','failed','undone') NOT NULL DEFAULT 'queued',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `error` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_queue_message` (`message_id`),
  KEY `idx_queue_due` (`status`,`send_after`),
  KEY `idx_queue_user` (`user_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `mail_send_queue`
--

LOCK TABLES `mail_send_queue` WRITE;
/*!40000 ALTER TABLE `mail_send_queue` DISABLE KEYS */;
/*!40000 ALTER TABLE `mail_send_queue` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `migrations`
--

LOCK TABLES `migrations` WRITE;
/*!40000 ALTER TABLE `migrations` DISABLE KEYS */;
/*!40000 ALTER TABLE `migrations` ENABLE KEYS */;
UNLOCK TABLES;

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
  `unit_price_base` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `unit_currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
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
-- Dumping data for table `order_items`
--

LOCK TABLES `order_items` WRITE;
/*!40000 ALTER TABLE `order_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `order_items` ENABLE KEYS */;
UNLOCK TABLES;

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
  `second_currency` varchar(5) DEFAULT NULL,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `rate_date` date DEFAULT NULL,
  `rate_source` varchar(10) NOT NULL DEFAULT 'manual',
  `show_dual` tinyint(1) NOT NULL DEFAULT 0,
  `subtotal_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_vat_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grand_total_second` decimal(14,2) NOT NULL DEFAULT 0.00,
  `order_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_no` (`order_no`),
  KEY `quote_id` (`quote_id`),
  KEY `customer_id` (`customer_id`),
  KEY `idx_orders_order_no` (`order_no`),
  KEY `idx_order_deleted` (`deleted_at`),
  CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`quote_id`) REFERENCES `quotes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `orders_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=147 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `orders`
--

LOCK TABLES `orders` WRITE;
/*!40000 ALTER TABLE `orders` DISABLE KEYS */;
/*!40000 ALTER TABLE `orders` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER tr_orders_after_update
AFTER UPDATE ON orders
FOR EACH ROW
BEGIN
    -- Sadece 'delivered' (teslim edildi) durumuna geçişte çalıştır
    IF NEW.status = 'delivered' AND OLD.status <> 'delivered' THEN
        -- Stoku azalt: order_items'ten product_id ve quantity topla
        UPDATE products p
        INNER JOIN (
            SELECT oi.product_id, SUM(oi.quantity) AS total_qty
            FROM order_items oi
            WHERE oi.order_id = NEW.id
              AND oi.product_id IS NOT NULL
            GROUP BY oi.product_id
        ) sums ON p.id = sums.product_id
        SET p.stock_quantity = p.stock_quantity - COALESCE(sums.total_qty, 0),
            p.updated_at = CURRENT_TIMESTAMP;

        -- Stock hareket kaydı: 'sale' hareketi
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        SELECT 'sale', 'order', NEW.id, oi.product_id, oi.product_code,
               oi.product_name, oi.quantity, oi.unit_price, oi.line_total, oi.unit_currency,
               'Satış gerçekleşti', CONCAT('Sipariş #', NEW.order_no, ' - Ürün satışı')
        FROM order_items oi
        WHERE oi.order_id = NEW.id
          AND oi.product_id IS NOT NULL;
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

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
-- Dumping data for table `password_reset_requests`
--

LOCK TABLES `password_reset_requests` WRITE;
/*!40000 ALTER TABLE `password_reset_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `password_reset_requests` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `password_resets`
--

LOCK TABLES `password_resets` WRITE;
/*!40000 ALTER TABLE `password_resets` DISABLE KEYS */;
/*!40000 ALTER TABLE `password_resets` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `payments`
--

LOCK TABLES `payments` WRITE;
/*!40000 ALTER TABLE `payments` DISABLE KEYS */;
/*!40000 ALTER TABLE `payments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `po_send_log`
--

DROP TABLE IF EXISTS `po_send_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `po_send_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_id` int(10) unsigned NOT NULL,
  `to_email` varchar(255) NOT NULL,
  `status` enum('sent','failed','skipped') NOT NULL DEFAULT 'sent',
  `sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `error_message` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_po_id` (`po_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `po_send_log`
--

LOCK TABLES `po_send_log` WRITE;
/*!40000 ALTER TABLE `po_send_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `po_send_log` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `portal_rbac_history`
--

DROP TABLE IF EXISTS `portal_rbac_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_rbac_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_type` varchar(20) NOT NULL,
  `role_key` varchar(30) DEFAULT NULL,
  `portal_user_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `target_label` varchar(255) DEFAULT NULL,
  `summary` varchar(500) DEFAULT NULL,
  `before_data` longtext DEFAULT NULL,
  `after_data` longtext DEFAULT NULL,
  `changed_by` int(10) unsigned DEFAULT NULL,
  `changed_by_name` varchar(100) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reverted_at` datetime DEFAULT NULL,
  `reverted_by_name` varchar(100) DEFAULT NULL,
  `reverted_by_ip` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_prh_created` (`created_at`),
  KEY `idx_prh_user` (`portal_user_id`),
  KEY `idx_prh_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `portal_rbac_history`
--

LOCK TABLES `portal_rbac_history` WRITE;
/*!40000 ALTER TABLE `portal_rbac_history` DISABLE KEYS */;
/*!40000 ALTER TABLE `portal_rbac_history` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `portal_role_capabilities`
--

DROP TABLE IF EXISTS `portal_role_capabilities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_role_capabilities` (
  `role_key` varchar(30) NOT NULL,
  `module_key` varchar(40) NOT NULL,
  `capability_key` varchar(30) NOT NULL,
  `allowed` tinyint(1) NOT NULL DEFAULT 0,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`role_key`,`module_key`,`capability_key`),
  CONSTRAINT `fk_prc_role` FOREIGN KEY (`role_key`) REFERENCES `portal_roles` (`role_key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `portal_role_capabilities`
--

LOCK TABLES `portal_role_capabilities` WRITE;
/*!40000 ALTER TABLE `portal_role_capabilities` DISABLE KEYS */;
INSERT INTO `portal_role_capabilities` VALUES
('admin','contracts','view',1,'2026-12-23 16:07:40'),
('admin','dashboard','view',1,'2026-12-23 16:07:40'),
('admin','orders','approve',1,'2026-12-23 16:07:40'),
('admin','orders','manage',1,'2026-12-23 16:07:40'),
('admin','orders','update',1,'2026-12-23 16:07:40'),
('admin','orders','view',1,'2026-12-23 16:07:40'),
('admin','profile','update',1,'2026-12-23 16:07:40'),
('admin','profile','view',1,'2026-12-23 16:07:40'),
('admin','quotes','view',1,'2026-12-23 16:07:40'),
('admin','tickets','create',1,'2026-12-23 16:07:40'),
('admin','tickets','manage',1,'2026-12-23 16:07:40'),
('admin','tickets','update',1,'2026-12-23 16:07:40'),
('admin','tickets','view',1,'2026-12-23 16:07:40'),
('editor','contracts','view',1,'2026-12-23 16:07:40'),
('editor','dashboard','view',1,'2026-12-23 16:07:40'),
('editor','orders','approve',0,'2026-12-23 16:07:40'),
('editor','orders','manage',0,'2026-12-23 16:07:40'),
('editor','orders','update',0,'2026-12-23 16:07:40'),
('editor','orders','view',1,'2026-12-23 16:07:40'),
('editor','profile','update',1,'2026-12-23 16:07:40'),
('editor','profile','view',1,'2026-12-23 16:07:40'),
('editor','quotes','view',1,'2026-12-23 16:07:40'),
('editor','tickets','create',1,'2026-12-23 16:07:40'),
('editor','tickets','manage',0,'2026-12-23 16:07:40'),
('editor','tickets','update',1,'2026-12-23 16:07:40'),
('editor','tickets','view',1,'2026-12-23 16:07:40'),
('viewer','contracts','view',1,'2026-12-23 16:07:40'),
('viewer','dashboard','view',1,'2026-12-23 16:07:40'),
('viewer','orders','approve',0,'2026-12-23 16:07:40'),
('viewer','orders','manage',0,'2026-12-23 16:07:40'),
('viewer','orders','update',0,'2026-12-23 16:07:40'),
('viewer','orders','view',1,'2026-12-23 16:07:40'),
('viewer','profile','update',0,'2026-12-23 16:07:40'),
('viewer','profile','view',1,'2026-12-23 16:07:40'),
('viewer','quotes','view',1,'2026-12-23 16:07:40'),
('viewer','tickets','create',0,'2026-12-23 16:07:40'),
('viewer','tickets','manage',0,'2026-12-23 16:07:40'),
('viewer','tickets','update',0,'2026-12-23 16:07:40'),
('viewer','tickets','view',1,'2026-12-23 16:07:40');
/*!40000 ALTER TABLE `portal_role_capabilities` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `portal_role_permissions`
--

DROP TABLE IF EXISTS `portal_role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_role_permissions` (
  `role_key` varchar(30) NOT NULL,
  `section_key` varchar(40) NOT NULL,
  `access` enum('none','view','manage') NOT NULL DEFAULT 'none',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`role_key`,`section_key`),
  CONSTRAINT `fk_prp_role` FOREIGN KEY (`role_key`) REFERENCES `portal_roles` (`role_key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `portal_role_permissions`
--

LOCK TABLES `portal_role_permissions` WRITE;
/*!40000 ALTER TABLE `portal_role_permissions` DISABLE KEYS */;
INSERT INTO `portal_role_permissions` VALUES
('admin','contracts','manage','2026-12-23 02:29:59'),
('admin','dashboard','manage','2026-12-23 02:29:59'),
('admin','orders','manage','2026-12-23 02:29:59'),
('admin','profile','manage','2026-12-23 02:29:59'),
('admin','quotes','manage','2026-12-23 02:29:59'),
('admin','tickets','manage','2026-12-23 02:29:59'),
('editor','contracts','view','2026-12-23 02:29:59'),
('editor','dashboard','view','2026-12-23 02:29:59'),
('editor','orders','view','2026-12-23 02:29:59'),
('editor','profile','manage','2026-12-23 02:29:59'),
('editor','quotes','view','2026-12-23 02:29:59'),
('editor','tickets','manage','2026-12-23 02:29:59'),
('viewer','contracts','view','2026-12-23 02:29:59'),
('viewer','dashboard','view','2026-12-23 02:29:59'),
('viewer','orders','view','2026-12-23 02:29:59'),
('viewer','profile','view','2026-12-23 02:29:59'),
('viewer','quotes','view','2026-12-23 02:29:59'),
('viewer','tickets','view','2026-12-23 02:29:59');
/*!40000 ALTER TABLE `portal_role_permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `portal_roles`
--

DROP TABLE IF EXISTS `portal_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_roles` (
  `role_key` varchar(30) NOT NULL,
  `label` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_system` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `portal_roles`
--

LOCK TABLES `portal_roles` WRITE;
/*!40000 ALTER TABLE `portal_roles` DISABLE KEYS */;
INSERT INTO `portal_roles` VALUES
('admin','Yönetici','Tüm portal bölümlerini ve işlemlerini yönetebilir.',10,1),
('editor','Yetkili Kullanıcı','Bölümleri görüntüler; destek taleplerini ve profilini yönetir.',20,1),
('viewer','Görüntüleme','Bölümleri yalnızca görüntüler, değişiklik yapamaz.',30,1);
/*!40000 ALTER TABLE `portal_roles` ENABLE KEYS */;
UNLOCK TABLES;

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
  `role` varchar(30) NOT NULL DEFAULT 'viewer',
  `totp_secret` varchar(32) DEFAULT NULL,
  `totp_verified_at` datetime DEFAULT NULL,
  `totp_failed_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `totp_locked_until` datetime DEFAULT NULL,
  `backup_codes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_portal_email` (`email`),
  UNIQUE KEY `uq_portal_customer` (`customer_id`),
  CONSTRAINT `fk_portal_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `portal_users`
--

LOCK TABLES `portal_users` WRITE;
/*!40000 ALTER TABLE `portal_users` DISABLE KEYS */;
/*!40000 ALTER TABLE `portal_users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `problem_tickets`
--

DROP TABLE IF EXISTS `problem_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `problem_tickets` (
  `problem_id` int(10) unsigned NOT NULL,
  `ticket_id` int(10) unsigned NOT NULL,
  `link_type` enum('source','related') NOT NULL DEFAULT 'related',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`problem_id`,`ticket_id`),
  KEY `idx_pt_ticket` (`ticket_id`),
  CONSTRAINT `fk_pt_problem` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pt_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `problem_tickets`
--

LOCK TABLES `problem_tickets` WRITE;
/*!40000 ALTER TABLE `problem_tickets` DISABLE KEYS */;
/*!40000 ALTER TABLE `problem_tickets` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `problems`
--

DROP TABLE IF EXISTS `problems`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `problems` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `problem_no` varchar(30) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('open','investigating','known_error','resolved','closed') NOT NULL DEFAULT 'open',
  `priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `impact` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `urgency` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `is_known_error` tinyint(1) NOT NULL DEFAULT 0,
  `root_cause` text DEFAULT NULL,
  `workaround` text DEFAULT NULL,
  `resolution` text DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `cmdb_item_id` int(10) unsigned DEFAULT NULL,
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_problem_no` (`problem_no`),
  KEY `idx_problem_status` (`status`),
  KEY `idx_problem_assigned` (`assigned_user_id`),
  KEY `idx_problem_cmdb` (`cmdb_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `problems`
--

LOCK TABLES `problems` WRITE;
/*!40000 ALTER TABLE `problems` DISABLE KEYS */;
/*!40000 ALTER TABLE `problems` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_images`
--

DROP TABLE IF EXISTS `product_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_images` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_product_images_product` (`product_id`,`sort_order`),
  CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_images`
--

LOCK TABLES `product_images` WRITE;
/*!40000 ALTER TABLE `product_images` DISABLE KEYS */;
/*!40000 ALTER TABLE `product_images` ENABLE KEYS */;
UNLOCK TABLES;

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
  `reserved_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `warranty_start` date DEFAULT NULL,
  `warranty_end` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `cost_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `reorder_point` decimal(12,2) DEFAULT 0.00,
  `preferred_vendor_name` varchar(100) DEFAULT NULL,
  `lead_time_days` int(10) unsigned DEFAULT 0,
  `last_purchase_price` decimal(12,2) DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_code` (`stock_code`),
  KEY `idx_product_code` (`stock_code`),
  KEY `idx_product_active` (`is_active`),
  KEY `idx_product_name` (`name`),
  KEY `fk_product_vat` (`vat_rate_id`),
  KEY `idx_products_preferred_vendor` (`preferred_vendor_name`),
  KEY `idx_product_reserved` (`reserved_quantity`),
  CONSTRAINT `fk_product_vat` FOREIGN KEY (`vat_rate_id`) REFERENCES `vat_rates` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=63 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `products`
--

LOCK TABLES `products` WRITE;
/*!40000 ALTER TABLE `products` DISABLE KEYS */;
/*!40000 ALTER TABLE `products` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `projects`
--

LOCK TABLES `projects` WRITE;
/*!40000 ALTER TABLE `projects` DISABLE KEYS */;
/*!40000 ALTER TABLE `projects` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=9723 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_order_items`
--

LOCK TABLES `purchase_order_items` WRITE;
/*!40000 ALTER TABLE `purchase_order_items` DISABLE KEYS */;
INSERT INTO `purchase_order_items` VALUES
(9635,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9636,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9637,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9643,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9644,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9645,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9651,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9652,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9653,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9659,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9660,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9661,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9667,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9668,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9669,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9675,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9676,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9677,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9683,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9684,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9685,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9691,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9692,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9693,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9699,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9700,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9701,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9707,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9708,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9709,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3),
(9715,9999,NULL,'Laptop gaming',NULL,2,0,45000.00,'TRY',0.00,0.00,0.00,0.00,0.00,90000.00,1),
(9716,9999,NULL,'Monitor 24 inch',NULL,1,0,24000.00,'TRY',0.00,0.00,0.00,0.00,0.00,24000.00,2),
(9717,9999,NULL,'Mouse ergonomik',NULL,3,0,1500.00,'TRY',0.00,0.00,0.00,0.00,0.00,4500.00,3);
/*!40000 ALTER TABLE `purchase_order_items` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_products_update_last_price
AFTER INSERT ON purchase_order_items
FOR EACH ROW
BEGIN
    
    UPDATE products p
    SET p.last_purchase_price = NEW.unit_price,
        p.updated_at = NOW()
    WHERE p.id = NEW.product_id
      AND (NEW.unit_price > p.last_purchase_price OR p.last_purchase_price = 0);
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
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_purchase_order_items_after_receive
AFTER UPDATE ON purchase_order_items
FOR EACH ROW
BEGIN
    IF NEW.received_quantity > OLD.received_quantity THEN
        UPDATE products
        SET stock_quantity = stock_quantity + (NEW.received_quantity - OLD.received_quantity),
            updated_at = CURRENT_TIMESTAMP
        WHERE id = NEW.product_id;
        INSERT INTO stock_movements
            (movement_type, reference_type, reference_id, product_id, stock_code,
             product_name, quantity, unit_cost, total_cost, currency, reason, notes)
        VALUES ('purchase', 'purchase_order', NEW.po_id, NEW.product_id, NEW.stock_code,
               NEW.product_name, (NEW.received_quantity - OLD.received_quantity),
               NEW.unit_price, NEW.line_total, NEW.currency,
               'Satınalma teslim alımı (kısmi)',
               CONCAT('PO #', NEW.po_id, ' - Satır ', NEW.id, ' kısalmi teslim'));
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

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
) ENGINE=InnoDB AUTO_INCREMENT=51 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_order_receipts`
--

LOCK TABLES `purchase_order_receipts` WRITE;
/*!40000 ALTER TABLE `purchase_order_receipts` DISABLE KEYS */;
/*!40000 ALTER TABLE `purchase_order_receipts` ENABLE KEYS */;
UNLOCK TABLES;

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
  `rate_source` varchar(10) NOT NULL DEFAULT 'manual',
  `rate_date` date DEFAULT NULL,
  `grand_total_base` decimal(14,2) NOT NULL DEFAULT 0.00,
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
  KEY `idx_purchase_orders_received_at` (`received_at`),
  KEY `idx_po_status_currency` (`status`,`currency`),
  KEY `idx_po_supplier_status` (`supplier_name`,`status`),
  KEY `idx_po_order_date` (`order_date`),
  KEY `idx_vendor_performance` (`supplier_name`,`status`,`order_date`),
  KEY `idx_outstanding_pos` (`status`,`order_date`),
  KEY `idx_purchase_orders_grn` (`goods_receipt_no`),
  KEY `idx_purchase_orders_po_no` (`po_no`),
  KEY `idx_purchase_orders_supplier_name` (`supplier_name`),
  CONSTRAINT `fk_po_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=10082 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_orders`
--

LOCK TABLES `purchase_orders` WRITE;
/*!40000 ALTER TABLE `purchase_orders` DISABLE KEYS */;
INSERT INTO `purchase_orders` VALUES
(9999,'PO-2026-001',1,'Arena Bilgisayar','Ahmet Yılmaz','555-0101','ahmet@arenabilgisayar.com','received','2026-01-15','2026-01-20','İstanbul, Merter','Laptop ve monitor seti','TRY',NULL,'manual',NULL,0.00,149000.00,29800.00,178800.00,5000.00,'approved',1,'2026-01-15 10:00:00','GR-2026-001','2026-01-15 10:00:00','2026-01-15 10:00:00',NULL,NULL);
/*!40000 ALTER TABLE `purchase_orders` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_products_update_last_price_from_po
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    
    IF OLD.status != 'received' AND NEW.status = 'received' THEN
        UPDATE products p
        SET p.last_purchase_price = (
            SELECT poi.unit_price
            FROM purchase_order_items poi
            WHERE poi.po_id = NEW.id AND poi.product_id = p.id
            ORDER BY poi.id DESC LIMIT 1
        ),
            p.updated_at = NOW()
        WHERE p.preferred_vendor_name IS NOT NULL
          AND p.last_purchase_price = 0;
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
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_purchase_orders_after_update
AFTER UPDATE ON purchase_orders
FOR EACH ROW
BEGIN
    IF NEW.status = 'received' AND OLD.status <> 'received' THEN
        
        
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
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION' */ ;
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
-- Dumping data for table `quote_contacts`
--

LOCK TABLES `quote_contacts` WRITE;
/*!40000 ALTER TABLE `quote_contacts` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_contacts` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `quote_documents`
--

LOCK TABLES `quote_documents` WRITE;
/*!40000 ALTER TABLE `quote_documents` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_documents` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `quote_email_logs`
--

LOCK TABLES `quote_email_logs` WRITE;
/*!40000 ALTER TABLE `quote_email_logs` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_email_logs` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `quote_footnotes`
--

LOCK TABLES `quote_footnotes` WRITE;
/*!40000 ALTER TABLE `quote_footnotes` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_footnotes` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `quote_items`
--

LOCK TABLES `quote_items` WRITE;
/*!40000 ALTER TABLE `quote_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_items` ENABLE KEYS */;
UNLOCK TABLES;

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
  `second_currency` varchar(5) DEFAULT NULL,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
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
-- Dumping data for table `quote_revisions`
--

LOCK TABLES `quote_revisions` WRITE;
/*!40000 ALTER TABLE `quote_revisions` DISABLE KEYS */;
/*!40000 ALTER TABLE `quote_revisions` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quote_statuses`
--

LOCK TABLES `quote_statuses` WRITE;
/*!40000 ALTER TABLE `quote_statuses` DISABLE KEYS */;
INSERT INTO `quote_statuses` VALUES
(6,'pending_approval','Kâr Kontrolü için Onay Bekliyor','warning','bi-hourglass-half',6),
(7,'pending','Beklemede','warning','bi-clock',1),
(8,'sözlü_onay_alındı','Sözlü Onay Alındı','info','bi-telephone-inbound',2),
(9,'approved','Onaylandı','success','bi-check-circle',3),
(10,'rejected','Reddedildi','danger','bi-x-circle',4),
(11,'cancelled','İptal','secondary','bi-slash-circle',5);
/*!40000 ALTER TABLE `quote_statuses` ENABLE KEYS */;
UNLOCK TABLES;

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
  `status` varchar(50) NOT NULL DEFAULT 'pending',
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
  KEY `idx_quotes_quote_no` (`quote_no`),
  CONSTRAINT `fk_quote_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_quote_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=142 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quotes`
--

LOCK TABLES `quotes` WRITE;
/*!40000 ALTER TABLE `quotes` DISABLE KEYS */;
/*!40000 ALTER TABLE `quotes` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `sales_targets`
--

LOCK TABLES `sales_targets` WRITE;
/*!40000 ALTER TABLE `sales_targets` DISABLE KEYS */;
/*!40000 ALTER TABLE `sales_targets` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `schema_migrations`
--

DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `schema_migrations` (
  `filename` varchar(255) NOT NULL,
  `checksum` varchar(64) NOT NULL,
  `applied_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `schema_migrations`
--

LOCK TABLES `schema_migrations` WRITE;
/*!40000 ALTER TABLE `schema_migrations` DISABLE KEYS */;
INSERT INTO `schema_migrations` VALUES
('migrate_002_quote_revisions.sql','0f3426b8dfc9f648d59f5f03e9ac5421','2026-12-22 23:29:57'),
('migrate_003_blue_theme.sql','cbb406ef23299d43953a760a0854e705','2026-12-22 23:29:57'),
('migrate_004_password_resets.sql','a1bcaea7c09de638bb9e2f8a6633a602','2026-12-22 23:29:57'),
('migrate_005_settings_cache_version.sql','8485a0b123948a8f9da1893226de6a9c','2026-12-22 23:29:57'),
('migrate_006_password_reset_requests.sql','2ada65dbc29840974be4087014e3bc83','2026-12-22 23:29:57'),
('migrate_007_quote_dual_currency.sql','f9554e37b5f607d55c952b07ba14213e','2026-12-22 23:29:57'),
('migrate_008_itsm_core.sql','5efa2700e6bc5b2deb3c09647aad7b5e','2026-12-22 23:29:57'),
('migrate_009_itsm_field_service.sql','b81b68aad83762902072e7de296ae298','2026-12-22 23:29:57'),
('migrate_011_stock_procurement.sql','b3d49bbd352ff0f857c97556b2e7dd91','2026-12-22 23:29:57'),
('migrate_012_activities.sql','297c8a7c5c5d0d1d1e054ae48f0e9276','2026-12-22 23:29:57'),
('migrate_013_purchasing_analytics.sql','6c76c4419380a705d230f4c4426ba2b6','2026-12-22 23:29:57'),
('migrate_014_vendor_management.sql','c76929e9e7cf74a8f782861f79151856','2026-12-22 23:29:57'),
('migrate_015_purchase_invoice_matching.sql','f2c27031f2593be24874609de361b372','2026-12-22 23:29:57'),
('migrate_016_stock_audit_triggers.sql','4a9f85de45859d7da05584f1d3a72abf','2026-12-22 23:29:57'),
('migrate_017_partial_receive_stock.sql','6bdce703e6998dcd76059dbfcfe427ec','2026-12-22 23:29:57'),
('migrate_017_po_goods_receipt.sql','54bff1259c94494f1f7d1015fda8f0ba','2026-12-22 23:29:57'),
('migrate_018_invoice_match_fields.sql','c59a49c58694a74146a4db08e7a3d0cb','2026-12-22 23:29:57'),
('migrate_019_bulk_actions_soft_delete.sql','a1cc3fedae0ee7cd12a5b4a64ff1e26d','2026-12-22 23:29:57'),
('migrate_020_po_approval_workflow.sql','b18dd3a04ef16d6dab5d71535e1e8289','2026-12-22 23:29:57'),
('migrate_021_po_status_pending_approval.sql','3b2cd9d6d8e6bbfb5cf38e583e193ee6','2026-12-22 23:29:57'),
('migrate_022_contracts.sql','993b57bfd7200e08b3e2af69561cd98b','2026-12-22 23:29:57'),
('migrate_022_purchase_receiving.sql','1a8e887ec1e64873ad20f35fdf9ec9d0','2026-12-22 23:29:57'),
('migrate_023_customer_portal.sql','abe7b37eabfad0d08314ead379f8cfed','2026-12-22 23:29:57'),
('migrate_023_mail_outbox.sql','186e77e79d5fe8327b73cafd1054f39c','2026-12-22 23:29:57'),
('migrate_024_mail_to_ticket.sql','ce81ffc6f3565afb1d903032bd00c099','2026-12-22 23:29:57'),
('migrate_025_audit_trail.sql','a232431de9dedae383eda0ca1a592ed5','2026-12-22 23:29:57'),
('migrate_025_purchase_receiving_columns.sql','09f340420d1349a8efbae6044458b075','2026-12-22 23:29:57'),
('migrate_026_email_snooze.sql','78785d51a994e371416485afed87f98d','2026-12-23 23:55:56'),
('migrate_026_integrations.sql','c97f23a879eedd750b8ffce276d98c85','2026-12-22 23:29:57'),
('migrate_026_purchase_receiving_columns.sql','bff096a62ff4f32e8f10838388d685db','2026-12-22 23:29:57'),
('migrate_028_kvkk_backup.sql','8be388e639e3da37fb824868a28e2225','2026-12-22 23:29:57'),
('migrate_029_ticket_escalations.sql','11fe5672ef671e4820df3efb795b034c','2026-12-22 23:29:57'),
('migrate_030_invoices_po_columns.sql','c1b0a8188bb488e33cb29acbd43f80af','2026-12-22 23:29:57'),
('migrate_030_mail_pending_import.sql','faaacc83da2586e5fb62154bff354608','2026-12-23 23:55:56'),
('migrate_031_supplier_invoice_duplicates_and_bank_change_workflow.sql','bb772e2c77ed1dd8234a62796e946ca8','2026-12-22 23:29:57'),
('migrate_032_supplier_invoice_duplicates_detection.sql','8547c126f6c9507cb4d31b019f1a1a7e','2026-12-23 23:55:56'),
('migrate_041_calendar_subscriptions.sql','9135545679e1079431d37b702fd344ea','2026-12-22 23:29:58'),
('migrate_042_utf8_repair.sql','5ef643f9d4ce91e8e1b2fa2e686dfed5','2026-12-22 23:29:58'),
('migrate_043_calendar_subscriptions_revoked_at.sql','8cae1b8c0719627e32e1e4a0367d035c','2026-12-22 23:29:58'),
('migrate_044_smtp_password_external.sql','ca87cab5de0b38211f631204af9dea15','2026-12-22 23:29:58'),
('migrate_045_vw_recent_purchase_orders.sql','70dc5e0625b6e2145301da7a5c06fc33','2026-12-23 23:55:56'),
('migrate_046_vw_payment_currency.sql','c07f5e9368c973152a25819f06129fdd','2026-12-22 23:29:58'),
('migrate_047_vendor_risk_payment_component.sql','1a5ec8923c77955c82b4310a9871c4df','2026-12-23 23:55:59'),
('migrate_048_app_module_activities.sql','05afef2a35fb27324df312abbbf136c1','2026-12-22 23:29:58'),
('migrate_050_sales_stock_decrement.sql','a21d2122eeba8b94052320a8e274c075','2026-12-23 23:55:59'),
('migrate_050_service_parts_catalogue.sql','f098321a8e34dde6a7696e92ece64183','2026-12-22 23:29:58'),
('migrate_051_purchase_exchange_rate.sql','f3235bd4e3c88ce5719a8674e20f1184','2026-12-22 23:29:58'),
('migrate_051_vendor_payment_history_fix.sql','2c28f0916b5e0a230d96904a48b9a376','2026-12-22 23:29:58'),
('migrate_052_invoices.sql','c3f4ecaa02c78fdf0b652666a83a0b1d','2026-12-23 23:55:59'),
('migrate_053_product_supplier_mapping.sql','a9e22694232708cce5224a1ef20fe1ae','2026-12-22 23:29:58'),
('migrate_055_invoice_release_reversal.sql','1f934b1f5adfd32b415b24f2d2577672','2026-12-23 23:55:59'),
('migrate_056_service_invoice_items.sql','be139a31c0064b1a250b9818ce471698','2026-12-23 23:55:59'),
('migrate_057_ticket_labor.sql','dd82c6626c6b32acb0fd9eda564492e4','2026-12-22 23:29:58'),
('migrate_058_products_warranty.sql','8a84e46c8a651fbd7ec5083747486a17','2026-12-22 23:29:58'),
('migrate_059_stock_reservation.sql','4a641140e0b77b9400365ccb48d47306','2026-12-22 23:29:58'),
('migrate_061_dashboard_refresh_interval.sql','cf72eb0d74508388d39eb57938d9e2c8','2026-12-22 23:29:58'),
('migrate_062_dashboard_refresh_interval_seed.sql','59e70b44592e60f07321cd2e72a880c0','2026-12-22 23:29:58'),
('migrate_063_dashboard_refresh_min_trigger.sql','073b679bafc5e624001117aa1a771ee1','2026-12-22 23:29:58'),
('migrate_065_dashboard_refresh_interval_purchasing.sql','81d08a4d89f888b49583934115aeef93','2026-12-22 23:29:58'),
('migrate_066_dashboard_refresh_interval_seed_purchasing.sql','0b8a429302efb3d1352bef4c60ce54b6','2026-12-22 23:29:58'),
('migrate_067_unused_settings_cleanup.sql','474442c1edba00331255fdc1d762132e','2026-12-22 23:29:58'),
('migrate_068_dashboard_refresh_interval_seed.sql','63bdb2d0018c6bb8705646f5bd381be6','2026-12-22 23:29:58'),
('migrate_068_purchase_receipts.sql','771340f8eb03c0e7d63040bfcc5ea431','2026-12-22 23:29:58'),
('migrate_069_dashboard_refresh_and_vendor_cleanup.sql','0f6573c1bb60c4cd5e14a1f4cbee4bc1','2026-12-22 23:29:58'),
('migrate_070_purchase_demo_seed.sql','fefb32f2a88a31f71ac00daff09e43ae','2026-12-25 00:05:39'),
('migrate_070_remove_demo_seed.sql','e9c185352be7c2c87444a14c9d3af880','2026-12-22 23:29:58'),
('migrate_071_vendor_risk_status_currency.sql','c944d3b31dac92f0673a8c20692ec590','2026-12-22 23:29:58'),
('migrate_072_cost_price_on_receive.sql','5243cd144f9b8c892df4dddc503f8bf2','2026-12-22 23:29:58'),
('migrate_072_vendor_payment_history_split.sql','1d76cb611695e85d0e4a1feeac73498f','2026-12-22 23:29:58'),
('migrate_073_vendor_summary_currency.sql','2ce23a916b11b698cebf8d2cfa4fd4ba','2026-12-22 23:29:58'),
('migrate_074_vendor_performance_currency.sql','3c42f6acf58ea63426412e3cf69e39a6','2026-12-22 23:29:58'),
('migrate_075_purchasing_cost_savings_status.sql','257ed7cde61e44fa5c3525ecb087ce81','2026-12-22 23:29:58'),
('migrate_076_purchase_received_at.sql','0efe38ca4a76e8a8b1434bab9eabad46','2026-12-22 23:29:58'),
('migrate_077_vendor_summary_decouple.sql','264718811ea5f33047e2f519736b3ee1','2026-12-22 23:29:58'),
('migrate_078_vendor_name_normalize.sql','39b36dc3d5ff1e5d8e4c4156a124f6aa','2026-12-22 23:29:58'),
('migrate_079_app_module_purchase.sql','7c44db3d5a2299b8b5e6cc2980bfbe35','2026-12-22 23:29:58'),
('migrate_080_app_modules_orders_purchase_calendar.sql','ce928b5fa8680eb0c6e4a60ee4a5edfb','2026-12-22 23:29:58'),
('migrate_081_document_sequences.sql','6ef1093a954b09cd9da693330f3f0551','2026-12-22 23:29:58'),
('migrate_082_quote_soft_delete.sql','0aafb8d8b80699b5034d702e049fba0c','2026-12-22 23:29:58'),
('migrate_083_login_attempts.sql','146189174ece3ea4beabcbcf0ebbff33','2026-12-22 23:29:58'),
('migrate_084_quote_item_cost_snapshot.sql','1ce91ff766e8f7a3a8fbc53d1f193421','2026-12-22 23:29:58'),
('migrate_085_order_item_delivered_quantity.sql','aca7560406364057779ba10bf71d42fe','2026-12-22 23:29:58'),
('migrate_086_single_match_source.sql','9a18499102d6bab7f759abb44c310331','2026-12-22 23:29:58'),
('migrate_087_departments_and_escalation_roles.sql','2d856cf8d7b1c1aebc31768f40202519','2026-12-22 23:29:58'),
('migrate_088_escalation_fixed_recipients.sql','0ca99051f2b8893249c4765165092811','2026-12-22 23:29:58'),
('migrate_089_itsm_permission_rows.sql','feb766369876595552d26dac338d591a','2026-12-22 23:29:58'),
('migrate_090_sla_escalation_role_recipients.sql','7ce355072c8300592b34b677f00de2b1','2026-12-22 23:29:58'),
('migrate_091_ticket_sla_pause.sql','201a8303ca091e55c008769e14906527','2026-12-22 23:29:58'),
('migrate_092_login_attempts_username_index.sql','acc6109faa5e988f6ab83b691a28bae8','2026-12-22 23:29:58'),
('migrate_093_revision_dual_currency.sql','e5c1d0b80e92606e4f82bf5db9058b00','2026-12-22 23:29:58'),
('migrate_094_activity_duration.sql','739081d16f11eba07f2293e66fd36234','2026-12-22 23:29:58'),
('migrate_095_po_send_log.sql','4eb695296738e43c90274a5f4d82bece','2026-12-22 23:29:58'),
('migrate_096_purchase_rate_snapshot.sql','24222b8bfedf896bdb4642bf857de041','2026-12-22 23:29:58'),
('migrate_098_live_schema_tables.sql','1eae6c9c24868a21cae42a555e57faa8','2026-12-22 23:29:58'),
('migrate_100_recreate_views_without_prefix.sql','299cc48555d2c5c2a4a5f0cb4aa8a361','2026-12-23 23:55:59'),
('migrate_101_invoice_release_controls.sql','10db090fa0511fa2de84815a47388b8b','2026-12-23 23:55:59'),
('migrate_102_order_invoice_dual_snapshot.sql','c31a4e30c34710c40ff2f55c230d07e3','2026-12-22 23:29:58'),
('migrate_103_mail_outbox_resent_at.sql','fd02cb846a238411e4f0cd42d656dac1','2026-12-22 23:29:58'),
('migrate_104_quote_status_extend.sql','1b8579ff1d23cef27c5648867d7c8e32','2026-12-22 23:29:58'),
('migrate_105_mail_outbox_archive.sql','e2f0680db015bf92e45a07c918d63313','2026-12-22 23:29:58'),
('migrate_106_product_images.sql','54882fd81be4240a0a959f8459811add','2026-12-22 23:29:58'),
('migrate_107_contract_documents.sql','b8938442b33bd7a6218a8e44faf9c0d7','2026-12-22 23:29:58'),
('migrate_108_itsm_fixes.sql','d4d50f26808b2cd30f586c4c80806962','2026-12-22 23:29:58'),
('migrate_109_itsm_core_sla_ai.sql','4a5cfbdf55e1c51e811ee10116b42fd6','2026-12-22 23:29:59'),
('migrate_110_activity_times.sql','169f34031ea5498cc40f3d46a60074c8','2026-12-22 23:29:59'),
('migrate_111_email_module.sql','a90493952f32dc4f2cde8f5e8edf477b','2026-12-22 23:29:59'),
('migrate_113_email_module_permission.sql','803e9919ddc37d389af9a538066622eb','2026-12-22 23:29:59'),
('migrate_115_portal_rbac.sql','d4cd2cc93c853ef670b405562956b6b5','2026-12-22 23:29:59'),
('migrate_116_portal_module_rbac.sql','2f70e3884cbe5248a17a05abad012884','2026-12-22 23:29:59'),
('migrate_117_portal_rbac_history.sql','56e112db85bbd8fb4f3ae508c120874c','2026-12-22 23:29:59'),
('migrate_118_portal_order_capabilities.sql','f71f6d9528f3528cb2b563d47d969562','2026-12-22 23:29:59'),
('migrate_119_outlook_mail_client.sql','decb5beeaa4588ce0be0fbd629205e92','2026-12-22 23:29:59'),
('migrate_120_email_phase1.sql','e45627aacf683cf19bbc7993a47e03c2','2026-12-22 23:29:59'),
('migrate_120_portal_default_role.sql','704e3d59bb4b7bf065ebc233b1b2d9b6','2026-12-22 23:29:59'),
('migrate_121_mail_saved_searches.sql','bee586677863e7ced4a86411fd51c7f7','2026-12-22 23:29:59'),
('migrate_122_calendar_admin_permission.sql','c49e44dc1e669c19119151b67fd6339a','2026-12-22 23:29:59'),
('migrate_123_portal_role_default_corrections.sql','7e67f048ef1f16f3399808421d6ab606','2026-12-22 23:29:59'),
('migrate_124_email_phase2.sql','2e1712bf93fde6f91d3a80945c7a0eb9','2026-12-22 23:29:59'),
('migrate_125_email_phase3.sql','10aceb2d05775b40999ee61c63daa755','2026-12-22 23:29:59'),
('migrate_126_invoices_nullable_order_customer.sql','8d15c7e85af0c23df2c593ea0a698562','2026-12-22 23:29:59'),
('migrate_126_mail_account_error_count.sql','2bf1c1a195beeac2b15d94dd6edb9a70','2026-12-22 23:29:59'),
('migrate_128_calls_module.sql','df53e017bf283194db6546a3e9d6210a','2026-12-22 23:29:59'),
('migrate_129_calls_reliability.sql','4e9d0b21ff6408282928e9ac025e4d05','2026-12-22 23:29:59'),
('migrate_130_search_exact_match_indexes.sql','92d76aaa796ff862149ec89d57fc5f57','2026-12-22 23:29:59'),
('migrate_131_portal_remove_unused_capabilities.sql','99b82813a6d560464981173d50cc58f3','2026-12-22 23:29:59'),
('migrate_132_drop_schema_version_table.sql','f958675d0b33d604deef1108777b49bf','2026-12-22 23:29:59'),
('migrate_133_search_log.sql','e992bd3ffd9cb3f19eded03cb8e98668','2026-12-22 23:30:00'),
('migrate_134_customers_soft_delete.sql','e535cf674b24bca4615443a6357298b8','2026-12-22 23:30:00'),
('migrate_135_orders_soft_delete.sql','2cab6030a2cbf13c91e016d68e3e64ae','2026-12-22 23:30:00'),
('migrate_136_tickets_soft_delete.sql','27eabed6d3b250345bf4c4d6b5d24c00','2026-12-22 23:30:00'),
('migrate_137_calls_soft_delete.sql','edd17a4a45fcc9f9357ad1a19ca84574','2026-12-22 23:30:00'),
('migrate_138_mail_uid_per_folder.sql','4ac162074d42567d2697e60ce802b8a0','2026-12-22 23:30:00'),
('migrate_140_softphone.sql','4f67f8475cd5ff96c1e63f19fe274348','2026-12-22 23:30:00'),
('migrate_141_contracts_reminder_sent_at.sql','5208358577378b4de63c77029ccea0d7','2026-12-22 23:30:00'),
('migrate_142_portal_rbac_history_ip.sql','e7c9214b0225624a3f3d01200e81fbe6','2026-12-22 23:30:00'),
('migrate_143_notifications.sql','7c2a80b0092107952ce2d726d6fc145b','2027-01-01 02:16:31'),
('migrate_144_notification_queue.sql','6e443fcb65c639b9cd625eb5fdae5c78','2027-01-01 02:16:31'),
('migrate_145_notification_preferences.sql','07e90a126df2bdd07f90f1b6153b6c33','2027-01-01 02:16:31'),
('migrate_151_add_related_id_to_notification_queue.sql','3c9b8655c95a2b3e035767b8d68c51c8','2027-01-01 04:41:50'),
('migrate_152_invoice_reminder_sent_at.sql','9a5c14ca6bb1a1cf7f0ed0fe7c2ffc32','2027-01-01 02:16:31'),
('migrate_154_reconcile_schema_drift.sql','50063adc41af8b9a2963af0c79b3395f','2027-01-01 02:16:31'),
('migrate_155_notifications_resolve_escalate.sql','6630998778a4e2728a91f0b7bab11468','2027-01-01 02:16:31'),
('migrate_156_user_quiet_hours.sql','ad99a26c6764b2255e83919517551884','2027-01-01 02:16:31'),
('migrate_164_acknowledged_at.sql','6fd659b42aab73a502b9c0d9223d72a5','2027-01-01 04:41:38'),
('migrate_165_drop_escalated_at.sql','12c523b6e19c8eee094eeb6c5f925a3e','2027-01-01 02:16:31'),
('migrate_166_notification_dedup.sql','d6c327eac67dcda9f9eb5e50ff1ea898','2027-01-01 02:16:31'),
('migrate_167_user_settings.sql','f2d78305d5202d5280fba01d454509c5','2027-01-01 02:16:31'),
('migrate_169_user_timezone.sql','73d55a27a644967c66e3a8f7d64fb935','2027-01-01 04:41:38'),
('migrate_170_notification_queue_scheduled_at.sql','d48b66d7fa96cadcb0c946d036574836','2027-01-01 02:16:31'),
('migrate_171_notification_templates.sql','6121cf96574aafbe71b11460bbbb33b8','2027-01-01 02:16:31'),
('migrate_172_mail_outbox_delivery.sql','74a7e948d46e4a912c511f756a053bb4','2027-01-01 02:16:31'),
('migrate_173_notification_preferences_timezone.sql','a22fa41f3f198b91298aff5eeffc78e0','2027-01-01 02:16:31'),
('migrate_174_notification_queue_sla.sql','90cd3e6c6b2a51d6d7ac118d8722bd78','2027-01-01 04:41:29'),
('migrate_175_drop_notification_dedup.sql','cbaaa9f8b1b39a40b317f9d1e6c5b04c','2027-01-01 02:16:31'),
('migrate_176_drop_notification_user_settings.sql','5bc172222aa54fe3325c05818ae9900d','2027-01-01 02:16:31'),
('migrate_177_notifications_unique_inapp.sql','302e0f8e4580b9a5410c5c37dfe993fe','2027-01-01 04:41:35'),
('migrate_178_mail_sync_retries.sql','96e021943b819615e0ed086dd616baff','2027-01-01 02:16:31'),
('migrate_179_push_subscriptions.sql','c98dd67c8b415f468e7beef17a1c9d31','2027-01-01 04:41:40'),
('migrate_180_notification_digest.sql','975e83c4825ee0af390487b3f6e9706b','2027-01-01 04:41:40'),
('migrate_181_notification_priority_test_mode.sql','18ee5dbeff24d648ab398660412ccf51','2027-01-01 04:41:40'),
('migrate_182_mail_sync_runs.sql','45dd2425ddd512a039d4635f03459acc','2027-01-01 04:41:50'),
('migrate_2fa_users.sql','bea19c3c48c2413dde727a34f099054d','2026-12-22 23:29:58'),
('migrate_local_001_missing_tables.sql','a042e86c40a39d19f7e47534f1aeee88','2026-12-22 23:30:00),
/*!40000 ALTER TABLE `schema_migrations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `search_log`
--

DROP TABLE IF EXISTS `search_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `search_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `search_query` varchar(255) NOT NULL,
  `result_count` int(11) NOT NULL DEFAULT 0,
  `execution_time_ms` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_search_log_user` (`user_id`),
  KEY `idx_search_log_query` (`search_query`),
  KEY `idx_search_log_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `search_log`
--

LOCK TABLES `search_log` WRITE;
/*!40000 ALTER TABLE `search_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `search_log` ENABLE KEYS */;
UNLOCK TABLES;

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
  KEY `idx_sf_device` (`device_id`),
  KEY `idx_service_forms_invoiced` (`status`,`customer_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `service_forms`
--

LOCK TABLES `service_forms` WRITE;
/*!40000 ALTER TABLE `service_forms` DISABLE KEYS */;
/*!40000 ALTER TABLE `service_forms` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `service_invoice_items`
--

DROP TABLE IF EXISTS `service_invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `service_invoice_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `service_form_id` int(10) unsigned NOT NULL,
  `item_type` enum('labour','part') NOT NULL,
  `description` varchar(255) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(5) NOT NULL DEFAULT 'TRY',
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `match_status` enum('matched','unmatched') NOT NULL DEFAULT 'unmatched',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_svc_inv_inv` (`invoice_id`),
  KEY `idx_svc_inv_svc` (`service_form_id`),
  KEY `idx_svc_inv_match` (`match_status`),
  CONSTRAINT `fk_svc_inv_item_inv` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_svc_inv_item_svc` FOREIGN KEY (`service_form_id`) REFERENCES `service_forms` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `service_invoice_items`
--

LOCK TABLES `service_invoice_items` WRITE;
/*!40000 ALTER TABLE `service_invoice_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `service_invoice_items` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=868 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `settings`
--

LOCK TABLES `settings` WRITE;
/*!40000 ALTER TABLE `settings` DISABLE KEYS */;
INSERT INTO `settings` VALUES
(830,'settings_cache_version','0','system','2026-12-23 02:29:57'),
(831,'cost_savings_target_pct','15','purchasing','2026-12-23 02:29:57'),
(832,'dashboard_refresh_interval','300','purchasing','2026-12-23 02:29:57'),
(833,'contract_warning_days','30','contracts','2026-12-23 02:29:57'),
(834,'kvkk_backup_retention_days','14','kvkk','2026-12-23 02:29:57'),
(835,'itsm_sla_escalation_config','{\"enabled\": 1, \"levels\": [{\"level\": 1, \"label\": \"Atanan kişi\", \"recipient\": \"assignee\", \"user_id\": null, \"threshold_pct\": 50}, {\"level\": 2, \"label\": \"Ekip lideri\", \"recipient\": \"team_lead\", \"user_id\": null, \"threshold_pct\": 100}, {\"level\": 3, \"label\": \"Departman yöneticisi\", \"recipient\": \"department_manager\", \"user_id\": null, \"threshold_pct\": 150}]}','itsm','2026-12-23 02:29:58'),
(836,'bank_change_approval_required','1','vendor_bank','2026-12-23 02:29:57'),
(837,'bank_change_expiry_grace_days','1','vendor_bank','2026-12-23 02:29:57'),
(839,'duplicate_detection_enabled','1','invoices','2026-12-23 02:29:58'),
(840,'duplicate_detection_check_pdf_hash','1','invoices','2026-12-23 02:29:58'),
(841,'duplicate_detection_check_amounts','1','invoices','2026-12-23 02:29:58'),
(842,'duplicate_detection_min_amount_delta_pct','2','invoices','2026-12-23 02:29:58'),
(843,'duplicate_detection_default_check_interval_days','7','invoices','2026-12-23 02:29:58'),
(851,'backup_restore_drill_last','{\"ok\":true,\"file\":\"proars_crm_2026-12-25_023001.sql\",\"tables\":117,\"source_tables\":117,\"message\":\"Restore succeeded: 117 tables restored from proars_crm_2026-12-25_023001.sql.\",\"ran_at\":\"2026-12-25 02:30:03\",\"duration_s\":8.96}','system','2026-12-25 02:30:12'),
(852,'backup_daily_last','{\"ok\":true,\"file\":\"proars_crm_2026-12-25_023001.sql\",\"size\":221490,\"restore_tables\":117,\"restore_message\":\"Restore succeeded: 117 tables restored from proars_crm_2026-12-25_023001.sql.\",\"offsite_file\":\"proars_crm_2026-12-25_023001.sql.gz.enc\",\"offsite_sha256\":\"8f569c12840a999dd7b7bd105982ef5f8ff3b0d4c4c20675cf2e6625558db650\",\"ran_at\":\"2026-12-25 02:30:15\"}','system','2026-12-25 02:30:15'),
(867,'telephony_provider','mock','general','2026-12-25 02:50:06'),
(868,'notification_email_group_minutes','5','notifications','2026-12-25 02:50:06');
/*!40000 ALTER TABLE `settings` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_turkish_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER tr_dashboard_refresh_min
BEFORE UPDATE ON `settings`
FOR EACH ROW
BEGIN
    IF NEW.setting_key = 'dashboard_refresh_interval' AND NEW.setting_value < 30 THEN
        SET NEW.setting_value = 30;
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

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
-- Dumping data for table `shipments`
--

LOCK TABLES `shipments` WRITE;
/*!40000 ALTER TABLE `shipments` DISABLE KEYS */;
/*!40000 ALTER TABLE `shipments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sla_events`
--

DROP TABLE IF EXISTS `sla_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sla_events` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `event_type` enum('calculated','paused','resumed','warning','response_breach','resolve_breach','escalated','notified') NOT NULL,
  `detail` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sla_event_ticket` (`ticket_id`,`event_type`),
  KEY `idx_sla_event_created` (`created_at`),
  CONSTRAINT `fk_sla_event_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sla_events`
--

LOCK TABLES `sla_events` WRITE;
/*!40000 ALTER TABLE `sla_events` DISABLE KEYS */;
/*!40000 ALTER TABLE `sla_events` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `sla_policies`
--

LOCK TABLES `sla_policies` WRITE;
/*!40000 ALTER TABLE `sla_policies` DISABLE KEYS */;
/*!40000 ALTER TABLE `sla_policies` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=166 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_movements`
--

LOCK TABLES `stock_movements` WRITE;
/*!40000 ALTER TABLE `stock_movements` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_movements` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_settings`
--

LOCK TABLES `stock_settings` WRITE;
/*!40000 ALTER TABLE `stock_settings` DISABLE KEYS */;
INSERT INTO `stock_settings` VALUES
(8,NULL,NULL,NULL,NULL,5,1,'TRY','2026-12-23 02:29:57','2026-12-23 02:29:57'),
(9,NULL,NULL,NULL,NULL,5,1,'TRY','2026-12-23 02:29:57','2026-12-23 02:29:57');
/*!40000 ALTER TABLE `stock_settings` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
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
-- Dumping data for table `ticket_categories`
--

LOCK TABLES `ticket_categories` WRITE;
/*!40000 ALTER TABLE `ticket_categories` DISABLE KEYS */;
/*!40000 ALTER TABLE `ticket_categories` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `ticket_emails`
--

LOCK TABLES `ticket_emails` WRITE;
/*!40000 ALTER TABLE `ticket_emails` DISABLE KEYS */;
/*!40000 ALTER TABLE `ticket_emails` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `ticket_escalations`
--

LOCK TABLES `ticket_escalations` WRITE;
/*!40000 ALTER TABLE `ticket_escalations` DISABLE KEYS */;
/*!40000 ALTER TABLE `ticket_escalations` ENABLE KEYS */;
UNLOCK TABLES;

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
  `type` enum('create','note','status','assign','mail','time','resolve','field','escalation','relation','ai','sla') NOT NULL DEFAULT 'note',
  `message` text DEFAULT NULL,
  `old_value` varchar(100) DEFAULT NULL,
  `new_value` varchar(100) DEFAULT NULL,
  `is_internal` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_te_ticket` (`ticket_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=91 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ticket_events`
--

LOCK TABLES `ticket_events` WRITE;
/*!40000 ALTER TABLE `ticket_events` DISABLE KEYS */;
/*!40000 ALTER TABLE `ticket_events` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `ticket_notification_log`
--

DROP TABLE IF EXISTS `ticket_notification_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `ticket_notification_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `old_status` varchar(30) DEFAULT NULL,
  `new_status` varchar(30) DEFAULT NULL,
  `notified_emails` varchar(500) DEFAULT NULL,
  `notified_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notification_ticket` (`ticket_id`),
  CONSTRAINT `fk_notification_log_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ticket_notification_log`
--

LOCK TABLES `ticket_notification_log` WRITE;
/*!40000 ALTER TABLE `ticket_notification_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `ticket_notification_log` ENABLE KEYS */;
UNLOCK TABLES;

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
  `ticket_type` enum('incident','service_request') NOT NULL DEFAULT 'incident',
  `category_id` int(10) unsigned DEFAULT NULL,
  `department` varchar(100) DEFAULT NULL,
  `priority` enum('low','normal','high','critical') NOT NULL DEFAULT 'normal',
  `impact` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `urgency` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `priority_source` enum('manual','matrix') NOT NULL DEFAULT 'matrix',
  `status` enum('new','assigned','in_progress','waiting_customer','waiting_vendor','resolved','closed','cancelled') NOT NULL DEFAULT 'new',
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `problem_id` int(10) unsigned DEFAULT NULL,
  `change_id` int(10) unsigned DEFAULT NULL,
  `cmdb_item_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `first_response_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `response_due_at` datetime DEFAULT NULL,
  `resolve_due_at` datetime DEFAULT NULL,
  `sla_breached` tinyint(1) NOT NULL DEFAULT 0,
  `sla_response_breached` tinyint(1) NOT NULL DEFAULT 0,
  `sla_breached_at` datetime DEFAULT NULL,
  `sla_warned_at` datetime DEFAULT NULL,
  `sla_paused_at` datetime DEFAULT NULL,
  `sla_paused_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `resolution` text DEFAULT NULL,
  `billable` tinyint(1) NOT NULL DEFAULT 0,
  `labor_hours` decimal(10,2) NOT NULL DEFAULT 0.00,
  `labor_rate` decimal(10,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ticket_no` (`ticket_no`),
  KEY `idx_t_customer` (`customer_id`),
  KEY `idx_t_status` (`status`),
  KEY `idx_t_assigned` (`assigned_user_id`),
  KEY `idx_t_due` (`resolve_due_at`),
  KEY `idx_t_priority` (`priority`),
  KEY `idx_t_device` (`device_id`),
  KEY `idx_ticket_labor` (`labor_hours`,`labor_rate`,`billable`),
  KEY `idx_t_type` (`ticket_type`),
  KEY `idx_t_problem` (`problem_id`),
  KEY `idx_t_change` (`change_id`),
  KEY `idx_t_cmdb` (`cmdb_item_id`),
  KEY `idx_tickets_ticket_no` (`ticket_no`),
  KEY `idx_tickets_subject` (`subject`(100)),
  KEY `idx_ticket_deleted` (`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=63 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `tickets`
--

LOCK TABLES `tickets` WRITE;
/*!40000 ALTER TABLE `tickets` DISABLE KEYS */;
/*!40000 ALTER TABLE `tickets` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `time_entries`
--

LOCK TABLES `time_entries` WRITE;
/*!40000 ALTER TABLE `time_entries` DISABLE KEYS */;
/*!40000 ALTER TABLE `time_entries` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `user_module_permissions`
--

LOCK TABLES `user_module_permissions` WRITE;
/*!40000 ALTER TABLE `user_module_permissions` DISABLE KEYS */;
/*!40000 ALTER TABLE `user_module_permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `user_telephony`
--

DROP TABLE IF EXISTS `user_telephony`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_telephony` (
  `user_id` int(10) unsigned NOT NULL,
  `extension` varchar(30) DEFAULT NULL,
  `sip_user` varchar(100) DEFAULT NULL,
  `sip_secret_enc` text DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_user_telephony_extension` (`extension`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `user_telephony`
--

LOCK TABLES `user_telephony` WRITE;
/*!40000 ALTER TABLE `user_telephony` DISABLE KEYS */;
/*!40000 ALTER TABLE `user_telephony` ENABLE KEYS */;
UNLOCK TABLES;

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
  `digest_mode` enum('none','hourly','daily') NOT NULL DEFAULT 'none',
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_active` (`is_active`),
  KEY `idx_users_department` (`department_id`),
  KEY `idx_users_manager` (`manager_id`),
  CONSTRAINT `fk_users_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_users_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=117 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES
(79,'qa_pm_admin_dbg2','qa_pm_admin_dbg2@example.invalid','$2y$10$/h1hFrGRQCjXG7Uk1.m/vedcbeFUcNVMgmUGdbrXhuB45aT5aYM6e','QA PM Admin dbg2','admin',NULL,NULL,1,NULL,'2026-12-23 16:08:43','2026-12-23 16:08:43','none'),
(80,'qa_pm_admin_dbg3','qa_pm_admin_dbg3@example.invalid','$2y$10$wzwEjmDGW16TjqQ9wTAzaORqA83XEcBXQdD/LgxfNwYGEbrxbdh2i','QA PM Admin dbg3','admin',NULL,NULL,1,NULL,'2026-12-23 16:09:20','2026-12-23 16:09:20','none'),
(90,'testuser123','testuser123@example.invalid','$2y$10$VzgWb74NQWH/nvXGatl/xuKsgITcN7lBPdaAmXHvdI2cUWEPalvJe','Test User','user',NULL,NULL,1,NULL,'2026-12-24 15:57:04','2026-12-24 15:57:04','none'),
(91,'testuser999','testuser999@example.invalid','$2y$10$0D194LasDR.3atdI6eJzO.emfDCB9vfoedlLgw18dAq6H2ZmJFZru','Test User','user',NULL,NULL,1,NULL,'2026-12-24 16:00:04','2026-12-24 16:00:04','none'),
(95,'qa_job_outbox_debug123','qa_job_outbox_debug123@example.invalid','$2y$10$QDcL3oHxXEcpFz.XL.Odyu0n.7tyOgNNVng1kSVikeAh5.8Got9om','QA Job Outbox','admin',NULL,NULL,1,NULL,'2026-12-24 23:45:48','2026-12-24 23:45:48','none');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `vat_rates`
--

LOCK TABLES `vat_rates` WRITE;
/*!40000 ALTER TABLE `vat_rates` DISABLE KEYS */;
/*!40000 ALTER TABLE `vat_rates` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `vendor_bank_change_requests`
--

LOCK TABLES `vendor_bank_change_requests` WRITE;
/*!40000 ALTER TABLE `vendor_bank_change_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `vendor_bank_change_requests` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping routines for database 'proars_crm_qa'
--

--
-- Final view structure for view `vw_monthly_purchasing_analysis`
--

/*!50001 DROP VIEW IF EXISTS `vw_monthly_purchasing_analysis`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013  SQL SECURITY DEFINER */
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
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013  SQL SECURITY DEFINER */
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
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013  SQL SECURITY DEFINER */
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
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_turkish_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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
/*!50013  SQL SECURITY DEFINER */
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

-- Dump completed on 2026-12-25 13:47:20

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `event` varchar(60) NOT NULL,
  `title` varchar(255) NOT NULL,
  `body` text DEFAULT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` int(10) unsigned DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `acknowledged_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_read` (`user_id`,`is_read`),
  KEY `idx_notifications_created` (`created_at`),
  UNIQUE KEY `uq_notifications_unread_record` (`user_id`,`related_type`,`related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `notification_queue`;
CREATE TABLE `notification_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(60) NOT NULL,
  `data_json` mediumtext DEFAULT NULL,
  `recipients_json` mediumtext DEFAULT NULL,
  `related_id` bigint(20) unsigned DEFAULT NULL,
  `priority` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `status` enum('queued','processing','sent','failed','dead') NOT NULL DEFAULT 'queued',
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `max_attempts` int(10) unsigned NOT NULL DEFAULT 5,
  `next_attempt_at` datetime NOT NULL DEFAULT current_timestamp(),
  `scheduled_at` datetime DEFAULT NULL,
  `queued_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `last_error` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_nq_status_next` (`status`,`next_attempt_at`),
  KEY `idx_nq_priority` (`status`,`priority`,`next_attempt_at`),
  KEY `idx_nq_related` (`event`,`related_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `notification_preferences`;
CREATE TABLE `notification_preferences` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `event` varchar(60) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `quiet_hours_start` tinyint(4) DEFAULT NULL,
  `quiet_hours_end` tinyint(4) DEFAULT NULL,
  `timezone` varchar(64) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_np_user_event` (`user_id`,`event`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


DROP TABLE IF EXISTS `notification_digest_queue`;
CREATE TABLE `notification_digest_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `email` varchar(150) NOT NULL,
  `recipient_name` varchar(100) DEFAULT NULL,
  `event` varchar(60) NOT NULL,
  `data_json` mediumtext DEFAULT NULL,
  `context` varchar(50) DEFAULT NULL,
  `related_type` varchar(50) DEFAULT NULL,
  `related_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ndq_user_pending` (`user_id`,`sent_at`,`created_at`),
  KEY `idx_ndq_related` (`related_type`,`related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `mail_sync_retries`;
CREATE TABLE `mail_sync_retries` (
  `account_id` int(10) unsigned NOT NULL,
  `folder` varchar(100) NOT NULL,
  `imap_uid` bigint(20) unsigned NOT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`account_id`,`folder`,`imap_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `mail_sync_runs`;
CREATE TABLE `mail_sync_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `account_id` int(10) unsigned NOT NULL,
  `ok` tinyint(1) NOT NULL DEFAULT 0,
  `new_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `error_message` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_msr_account_created` (`account_id`,`created_at`),
  KEY `idx_msr_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
