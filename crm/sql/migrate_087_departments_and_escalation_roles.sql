-- ============================================================
-- 087 — Departments, user hierarchy and role-based escalation
-- ------------------------------------------------------------
-- Adds departments and links users to a department and a direct
-- manager. Escalation levels can now resolve the assignee's
-- team lead and department manager instead of fixed user ids.
-- ============================================================

CREATE TABLE `departments` (
    `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
    `name` varchar(120) NOT NULL,
    `code` varchar(40) NOT NULL DEFAULT '',
    `description` varchar(255) DEFAULT NULL,
    `is_active` tinyint(1) NOT NULL DEFAULT 1,
    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_departments_name` (`name`),
    UNIQUE KEY `uq_departments_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

ALTER TABLE `users`
    ADD COLUMN IF NOT EXISTS `department_id` int(10) unsigned DEFAULT NULL AFTER `role`,
    ADD COLUMN IF NOT EXISTS `manager_id` int(10) unsigned DEFAULT NULL AFTER `department_id`,
    ADD KEY IF NOT EXISTS `idx_users_department` (`department_id`),
    ADD KEY IF NOT EXISTS `idx_users_manager` (`manager_id`);

SET @fk_users_department_exists := (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND CONSTRAINT_NAME = 'fk_users_department'
);

SET @sql_fk_users_department := IF(
    @fk_users_department_exists = 0,
    'ALTER TABLE `users` ADD CONSTRAINT IF NOT EXISTS `fk_users_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL',
    'DO 0'
);

PREPARE stmt_fk_users_department FROM @sql_fk_users_department;
EXECUTE stmt_fk_users_department;
DEALLOCATE PREPARE stmt_fk_users_department;

SET @fk_users_manager_exists := (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND CONSTRAINT_NAME = 'fk_users_manager'
);

SET @sql_fk_users_manager := IF(
    @fk_users_manager_exists = 0,
    'ALTER TABLE `users` ADD CONSTRAINT IF NOT EXISTS `fk_users_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE SET NULL',
    'DO 0'
);

PREPARE stmt_fk_users_manager FROM @sql_fk_users_manager;
EXECUTE stmt_fk_users_manager;
DEALLOCATE PREPARE stmt_fk_users_manager;

INSERT INTO `departments` (`name`, `code`, `description`)
VALUES ('IT Destek', 'IT', 'IT destek ve servis ekibi')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

UPDATE `users`
SET `department_id` = (SELECT `id` FROM `departments` WHERE `code` = 'IT' LIMIT 1)
WHERE `username` IN ('admin', 'ayse.demir', 'mert.kaya', 'zeynep.arslan')
  AND `department_id` IS NULL;

UPDATE `users` u
JOIN `users` m ON m.`username` = 'ayse.demir'
SET u.`manager_id` = m.`id`
WHERE u.`username` = 'mert.kaya'
  AND u.`manager_id` IS NULL;

UPDATE `users` u
JOIN `users` m ON m.`username` = 'mert.kaya'
SET u.`manager_id` = m.`id`
WHERE u.`username` = 'zeynep.arslan'
  AND u.`manager_id` IS NULL;

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES (
    'itsm_sla_escalation_config',
    '{"enabled":1,"levels":[{"level":1,"label":"Atanan kişi","recipient":"assignee","user_id":null,"threshold_pct":50},{"level":2,"label":"Ekip lideri","recipient":"team_lead","user_id":null,"threshold_pct":100},{"level":3,"label":"Departman yöneticisi","recipient":"department_manager","user_id":null,"threshold_pct":150}]}',
    'itsm'
)
ON DUPLICATE KEY UPDATE
    `setting_value` = VALUES(`setting_value`),
    `setting_group` = 'itsm';
