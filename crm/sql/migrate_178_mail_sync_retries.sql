-- Track failed IMAP message saves across sync runs (max 3 attempts per UID).
CREATE TABLE IF NOT EXISTS mail_sync_retries (
  account_id int(10) unsigned NOT NULL,
  folder varchar(100) NOT NULL,
  imap_uid bigint(20) unsigned NOT NULL,
  attempts int(10) unsigned NOT NULL DEFAULT 0,
  last_error varchar(500) DEFAULT NULL,
  updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (account_id, folder, imap_uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
