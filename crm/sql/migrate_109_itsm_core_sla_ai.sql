-- ============================================================
-- Proars IT SM - (109) Çekirdek ITIL modülleri, Dinamik SLA ve AI katmanı
-- Geriye dönük güvenli: tüm tablolar IF NOT EXISTS, kolonlar IF NOT EXISTS.
-- Mevcut tickets verisi korunur; yeni kolonlar varsayılan değerlerle eklenir.
-- ============================================================

-- 1) tickets: tür (olay / hizmet talebi), etki-aciliyet, departman, ilişkiler, SLA işaretleri
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `ticket_type` ENUM('incident','service_request') NOT NULL DEFAULT 'incident' AFTER `channel`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `department` VARCHAR(100) DEFAULT NULL AFTER `category_id`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `impact` TINYINT UNSIGNED NOT NULL DEFAULT 2 AFTER `priority`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `urgency` TINYINT UNSIGNED NOT NULL DEFAULT 2 AFTER `impact`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `priority_source` ENUM('manual','matrix') NOT NULL DEFAULT 'matrix' AFTER `urgency`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `problem_id` INT(10) UNSIGNED DEFAULT NULL AFTER `assigned_user_id`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `change_id` INT(10) UNSIGNED DEFAULT NULL AFTER `problem_id`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `cmdb_item_id` INT(10) UNSIGNED DEFAULT NULL AFTER `change_id`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `sla_response_breached` TINYINT(1) NOT NULL DEFAULT 0 AFTER `sla_breached`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `sla_breached_at` DATETIME DEFAULT NULL AFTER `sla_response_breached`;
ALTER TABLE `tickets`
    ADD COLUMN IF NOT EXISTS `sla_warned_at` DATETIME DEFAULT NULL AFTER `sla_breached_at`;
ALTER TABLE `tickets`
    ADD INDEX IF NOT EXISTS `idx_t_type` (`ticket_type`),
    ADD INDEX IF NOT EXISTS `idx_t_problem` (`problem_id`),
    ADD INDEX IF NOT EXISTS `idx_t_change` (`change_id`),
    ADD INDEX IF NOT EXISTS `idx_t_cmdb` (`cmdb_item_id`);

-- ticket_events: yeni olay tipleri
ALTER TABLE `ticket_events`
    MODIFY `type` ENUM('create','note','status','assign','mail','time','resolve','field','escalation','relation','ai','sla') NOT NULL DEFAULT 'note';

-- 2) Etki x Aciliyet -> Öncelik matrisi (3x3)
CREATE TABLE IF NOT EXISTS `itsm_priority_matrix` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `impact` TINYINT UNSIGNED NOT NULL COMMENT '1=Düşük, 2=Orta, 3=Yüksek',
    `urgency` TINYINT UNSIGNED NOT NULL COMMENT '1=Düşük, 2=Orta, 3=Yüksek',
    `priority` ENUM('low','normal','high','critical') NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_matrix_pair` (`impact`,`urgency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

INSERT IGNORE INTO `itsm_priority_matrix` (`impact`,`urgency`,`priority`) VALUES
(3,3,'critical'),(3,2,'high'),(3,1,'normal'),
(2,3,'high'),(2,2,'normal'),(2,1,'low'),
(1,3,'normal'),(1,2,'low'),(1,1,'low');

-- 3) SLA olay günlüğü (idempotent işaretleme ve denetim için)
CREATE TABLE IF NOT EXISTS `sla_events` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `ticket_id` INT(10) UNSIGNED NOT NULL,
    `event_type` ENUM('calculated','paused','resumed','warning','response_breach','resolve_breach','escalated','notified') NOT NULL,
    `detail` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_sla_event_ticket` (`ticket_id`,`event_type`),
    KEY `idx_sla_event_created` (`created_at`),
    CONSTRAINT `fk_sla_event_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 4) Sorun (Problem) yönetimi
CREATE TABLE IF NOT EXISTS `problems` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `problem_no` VARCHAR(30) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `status` ENUM('open','investigating','known_error','resolved','closed') NOT NULL DEFAULT 'open',
    `priority` ENUM('low','normal','high','critical') NOT NULL DEFAULT 'normal',
    `impact` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `urgency` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `is_known_error` TINYINT(1) NOT NULL DEFAULT 0,
    `root_cause` TEXT DEFAULT NULL,
    `workaround` TEXT DEFAULT NULL,
    `resolution` TEXT DEFAULT NULL,
    `customer_id` INT(10) UNSIGNED DEFAULT NULL,
    `cmdb_item_id` INT(10) UNSIGNED DEFAULT NULL,
    `assigned_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `created_by` INT(10) UNSIGNED DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    `updated_at` DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_problem_no` (`problem_no`),
    KEY `idx_problem_status` (`status`),
    KEY `idx_problem_assigned` (`assigned_user_id`),
    KEY `idx_problem_cmdb` (`cmdb_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `problem_tickets` (
    `problem_id` INT(10) UNSIGNED NOT NULL,
    `ticket_id` INT(10) UNSIGNED NOT NULL,
    `link_type` ENUM('source','related') NOT NULL DEFAULT 'related',
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`problem_id`,`ticket_id`),
    KEY `idx_pt_ticket` (`ticket_id`),
    CONSTRAINT `fk_pt_problem` FOREIGN KEY (`problem_id`) REFERENCES `problems` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pt_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 6) CMDB (yapılandırma öğeleri)
CREATE TABLE IF NOT EXISTS `cmdb_items` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `ci_no` VARCHAR(30) NOT NULL,
    `name` VARCHAR(190) NOT NULL,
    `ci_type` ENUM('server','network','workstation','printer','application','service','database','other') NOT NULL DEFAULT 'other',
    `status` ENUM('in_use','in_stock','maintenance','retired','planned') NOT NULL DEFAULT 'in_use',
    `environment` ENUM('production','test','development') NOT NULL DEFAULT 'production',
    `criticality` ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    `customer_id` INT(10) UNSIGNED DEFAULT NULL,
    `device_id` INT(10) UNSIGNED DEFAULT NULL,
    `location` VARCHAR(190) DEFAULT NULL,
    `manufacturer` VARCHAR(120) DEFAULT NULL,
    `model` VARCHAR(120) DEFAULT NULL,
    `serial_no` VARCHAR(120) DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `support_group` VARCHAR(120) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_by` INT(10) UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    `updated_at` DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ci_no` (`ci_no`),
    KEY `idx_ci_type` (`ci_type`),
    KEY `idx_ci_customer` (`customer_id`),
    KEY `idx_ci_device` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 5) Değişiklik (Change) yönetimi
CREATE TABLE IF NOT EXISTS `changes` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `change_no` VARCHAR(30) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `status` ENUM('draft','assessment','approval','implementing','review','done','cancelled') NOT NULL DEFAULT 'draft',
    `change_type` ENUM('standard','normal','emergency') NOT NULL DEFAULT 'normal',
    `risk` ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    `impact` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `urgency` TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `priority` ENUM('low','normal','high','critical') NOT NULL DEFAULT 'normal',
    `problem_id` INT(10) UNSIGNED DEFAULT NULL,
    `ticket_id` INT(10) UNSIGNED DEFAULT NULL,
    `assigned_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `implementation_plan` TEXT DEFAULT NULL,
    `rollback_plan` TEXT DEFAULT NULL,
    `test_plan` TEXT DEFAULT NULL,
    `scheduled_start` DATETIME DEFAULT NULL,
    `scheduled_end` DATETIME DEFAULT NULL,
    `implemented_at` DATETIME DEFAULT NULL,
    `created_by` INT(10) UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    `updated_at` DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_change_no` (`change_no`),
    KEY `idx_change_status` (`status`),
    KEY `idx_change_assigned` (`assigned_user_id`),
    KEY `idx_change_problem` (`problem_id`),
    KEY `idx_change_ticket` (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `change_cmdb_items` (
    `change_id` INT(10) UNSIGNED NOT NULL,
    `cmdb_item_id` INT(10) UNSIGNED NOT NULL,
    `impact_level` ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`change_id`,`cmdb_item_id`),
    KEY `idx_cci_item` (`cmdb_item_id`),
    CONSTRAINT `fk_cci_change` FOREIGN KEY (`change_id`) REFERENCES `changes` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cci_item` FOREIGN KEY (`cmdb_item_id`) REFERENCES `cmdb_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 7) Bilgi Bankası
CREATE TABLE IF NOT EXISTS `kb_articles` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `article_no` VARCHAR(30) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `summary` VARCHAR(500) DEFAULT NULL,
    `content` MEDIUMTEXT DEFAULT NULL,
    `category` VARCHAR(100) DEFAULT NULL,
    `tags` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('draft','review','published','archived') NOT NULL DEFAULT 'draft',
    `visibility` ENUM('internal','public') NOT NULL DEFAULT 'internal',
    `module_scope` ENUM('general','ticket','incident','problem','change','cmdb') NOT NULL DEFAULT 'general',
    `author_id` INT(10) UNSIGNED DEFAULT NULL,
    `view_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    `updated_at` DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `published_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_kb_no` (`article_no`),
    KEY `idx_kb_status` (`status`),
    KEY `idx_kb_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS `kb_links` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `article_id` INT(10) UNSIGNED NOT NULL,
    `entity_type` ENUM('ticket','problem','change','cmdb') NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `link_type` ENUM('suggested','applied','related') NOT NULL DEFAULT 'related',
    `created_by` INT(10) UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_kb_link` (`article_id`,`entity_type`,`entity_id`),
    KEY `idx_kb_link_entity` (`entity_type`,`entity_id`),
    CONSTRAINT `fk_kb_link_article` FOREIGN KEY (`article_id`) REFERENCES `kb_articles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 8) AI çağrı günlüğü (anahtar/istek içeriği tutulmaz)
CREATE TABLE IF NOT EXISTS `itsm_ai_logs` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `feature` ENUM('classify','assist') NOT NULL,
    `ticket_id` INT(10) UNSIGNED DEFAULT NULL,
    `user_id` INT(10) UNSIGNED DEFAULT NULL,
    `model` VARCHAR(120) DEFAULT NULL,
    `status` ENUM('ok','error','disabled') NOT NULL,
    `latency_ms` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `error_message` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_ai_log_feature` (`feature`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- 9) Yeni IT SM modül yetkileri
INSERT IGNORE INTO `app_modules` (`module_key`,`label`,`scope`,`sort_order`,`is_enabled`) VALUES
('itsm.problems',  'IT SM · Sorun Yönetimi',    'itsm', 140, 1),
('itsm.changes',   'IT SM · Değişiklik Yönetimi','itsm', 150, 1),
('itsm.cmdb',      'IT SM · CMDB',               'itsm', 160, 1),
('itsm.knowledge', 'IT SM · Bilgi Bankası',      'itsm', 170, 1),
('itsm.settings',  'IT SM · SLA & AI Ayarları',  'itsm', 180, 1);
