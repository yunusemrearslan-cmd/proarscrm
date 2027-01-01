-- migrate_105_mail_outbox_archive.sql
-- Retention policy: move mail_outbox records older than 90 days to archive table
-- Monthly cron job: crm/cron_archive_mail_outbox.php

CREATE TABLE IF NOT EXISTS mail_outbox_archive (
    id BIGINT(20) UNSIGNED PRIMARY KEY,
    to_emails VARCHAR(1000) NOT NULL,
    cc_emails VARCHAR(1000) DEFAULT NULL,
    subject VARCHAR(255) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    status ENUM('sent','failed','skipped') NOT NULL,
    error_message TEXT DEFAULT NULL,
    context VARCHAR(50) NOT NULL,
    related_type VARCHAR(50) DEFAULT NULL,
    related_id INT(10) UNSIGNED DEFAULT NULL,
    user_id INT(10) UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL,
    resent_at DATETIME DEFAULT NULL,
    archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_context_created (context, created_at),
    INDEX idx_status_created (status, created_at),
    INDEX idx_archived_at (archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
