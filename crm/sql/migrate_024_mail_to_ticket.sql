-- ============================================================
-- Proars CRM - E-posta → Çağrı (024)
-- IMAP hesapları ve gelen e-postaların çağrı kayıtlarıyla eşleşmesi.
-- ticket_emails.message_id tekildir: aynı e-posta ikinci kez çağrı
-- oluşturmaz. Yanıtlar In-Reply-To/References veya konudaki [SRV-...]
-- etiketi ile mevcut çağrıya bağlanır.
-- ============================================================

CREATE TABLE IF NOT EXISTS `mail_accounts` (
    `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`             VARCHAR(100) NOT NULL DEFAULT '',
    `host`             VARCHAR(190) NOT NULL DEFAULT '',
    `port`             SMALLINT UNSIGNED NOT NULL DEFAULT 993,
    `encryption`       ENUM('ssl','tls','none') NOT NULL DEFAULT 'ssl',
    `username`         VARCHAR(190) NOT NULL DEFAULT '',
    `password`         VARCHAR(255) NOT NULL DEFAULT '',
    `folder`           VARCHAR(100) NOT NULL DEFAULT 'INBOX',
    `category_id`      INT UNSIGNED NULL DEFAULT NULL,
    `default_priority` ENUM('low','normal','high','critical') NOT NULL DEFAULT 'normal',
    `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
    `last_uid`         INT UNSIGNED NOT NULL DEFAULT 0,
    `uidvalidity`      INT UNSIGNED NOT NULL DEFAULT 0,
    `last_checked_at`  DATETIME NULL DEFAULT NULL,
    `last_status`      VARCHAR(255) NULL DEFAULT NULL,
    `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ticket_emails` (
    `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ticket_id`        INT UNSIGNED NOT NULL,
    `account_id`       INT UNSIGNED NULL DEFAULT NULL,
    `direction`        ENUM('in','out') NOT NULL DEFAULT 'in',
    `message_id`       VARCHAR(255) NOT NULL,
    `in_reply_to`      VARCHAR(255) NULL DEFAULT NULL,
    `from_email`       VARCHAR(190) NULL DEFAULT NULL,
    `from_name`        VARCHAR(190) NULL DEFAULT NULL,
    `subject`          VARCHAR(500) NULL DEFAULT NULL,
    `body_text`        MEDIUMTEXT NULL,
    `attachment_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `received_at`      DATETIME NULL DEFAULT NULL,
    `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ticket_email_message` (`message_id`),
    KEY `idx_ticket_email_ticket` (`ticket_id`),
    KEY `idx_ticket_email_reply` (`in_reply_to`),
    CONSTRAINT `fk_ticket_email_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ticket_email_account` FOREIGN KEY (`account_id`) REFERENCES `mail_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
