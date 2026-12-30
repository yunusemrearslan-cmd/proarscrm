CREATE TABLE IF NOT EXISTS notification_templates (
  id int(10) unsigned NOT NULL AUTO_INCREMENT,
  event varchar(60) NOT NULL,
  subject_template varchar(500) DEFAULT NULL,
  body_template text DEFAULT NULL,
  updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_nt_event (event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
