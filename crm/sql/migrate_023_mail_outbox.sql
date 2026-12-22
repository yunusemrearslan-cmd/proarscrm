-- ============================================================
-- Proars CRM - mail_outbox (023)
--
-- Tek e-posta gönderim yolu (crm/includes/mailer.php) her denemeyi buraya
-- yazar: başarılı ('sent'), başarısız ('failed') ve yapılandırma eksik
-- olduğu için hiç denenmeyen ('skipped') gönderimler. Böylece teklif,
-- aktivite, şifre sıfırlama, SLA ve test e-postaları denetlenebilir.
-- ============================================================

CREATE TABLE IF NOT EXISTS `mail_outbox` (
    `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `to_emails`     VARCHAR(1000) NOT NULL,
    `cc_emails`     VARCHAR(1000) NULL,
    `subject`       VARCHAR(255) NOT NULL,
    `body`          MEDIUMTEXT NULL,
    `status`        ENUM('sent','failed','skipped','queued') NOT NULL DEFAULT 'queued',
    `error_message` TEXT NULL,
    `context`       VARCHAR(50) NULL,
    `related_type`  VARCHAR(50) NULL,
    `related_id`    INT(10) UNSIGNED NULL,
    `user_id`       INT(10) UNSIGNED NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mail_outbox_created` (`created_at`),
    KEY `idx_mail_outbox_status` (`status`),
    KEY `idx_mail_outbox_related` (`related_type`, `related_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
