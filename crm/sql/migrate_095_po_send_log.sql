-- -----------------------------------------------------------
-- 095 – PO send log table
-- -----------------------------------------------------------
-- Run:
--   mysql -u root --port=3307 proars_crm < crm/sql/migrate_095_po_send_log.sql
-- -----------------------------------------------------------

CREATE TABLE IF NOT EXISTS po_send_log (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  po_id        INT UNSIGNED NOT NULL,
  to_email     VARCHAR(255) NOT NULL,
  status       ENUM ('sent','failed','skipped') NOT NULL DEFAULT 'sent',
  sent_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  error_message TEXT NULL,
  INDEX idx_po_id (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;