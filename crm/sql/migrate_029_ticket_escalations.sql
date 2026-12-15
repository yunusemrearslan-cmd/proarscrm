-- ============================================================
-- Proars CRM - ITSM çok seviyeli SLA eskalasyonu (029)
-- ticket_escalations : çağrı başına seviye başına tek kayıt
-- settings.itsm_sla_escalation_config : seviye tanımları (JSON)
-- ============================================================

CREATE TABLE IF NOT EXISTS `ticket_escalations` (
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
    UNIQUE KEY `uniq_ticket_level` (`ticket_id`, `level`),
    KEY `idx_escalations_created` (`created_at`),
    CONSTRAINT `fk_ticket_escalations_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_escalations_user` FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- Zaman çizelgesinde eskalasyon olayı (mevcut değerler korunur, 'escalation' eklenir)
ALTER TABLE `ticket_events`
    MODIFY `type` enum('create','note','status','assign','mail','time','resolve','field','escalation') NOT NULL DEFAULT 'note';

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('itsm_sla_escalation_config',
        '{"enabled":1,"levels":[{"level":1,"label":"Atanan kişi","recipient":"assignee","user_id":null,"threshold_pct":50},{"level":2,"label":"Ekip lideri","recipient":"team_lead","user_id":null,"threshold_pct":100},{"level":3,"label":"Departman yöneticisi","recipient":"department_manager","user_id":null,"threshold_pct":150}]}',
        'itsm')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
