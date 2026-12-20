-- ============================================================
-- Proars IT SM - Eksik şema düzeltmeleri (108)
-- 1) ticket_events.type: 'escalation' değeri eklenir (migrate 029 eksik kalmıştı)
-- 2) ticket_notification_log tablosu (çağrı bildirim kaydı)
-- 3) mail_pending_import tablosu (müşteriyle eşleşmeyen e-postalar)
-- ============================================================

ALTER TABLE `ticket_events`
    MODIFY `type` enum('create','note','status','assign','mail','time','resolve','field','escalation') NOT NULL DEFAULT 'note';

CREATE TABLE IF NOT EXISTS `ticket_notification_log` (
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

CREATE TABLE IF NOT EXISTS `mail_pending_import` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
