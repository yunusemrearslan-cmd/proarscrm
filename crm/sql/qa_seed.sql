-- QA baseline seed data: minimal reference rows so data-dependent regression tests pass.
-- Imported only by the QA runner (run_regression.php), never in production.
-- Uses natural keys instead of fixed IDs so the rows stay portable.
-- QA baseline is rebuilt from schema_fresh.sql + migrations + this seed (never the live DB).

INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
VALUES ('qa_admin', 'qa_admin@example.invalid', '$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a', 'QA Admin', 'admin', 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE
  username = VALUES(username),
  email = VALUES(email),
  password = VALUES(password),
  full_name = VALUES(full_name),
  role = VALUES(role),
  is_active = VALUES(is_active);

INSERT INTO customers (customer_type, first_name, last_name, email, is_active, created_at, updated_at)
SELECT 'individual', 'QA', 'Customer', 'qa1@example.invalid', 1, NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM customers WHERE email = 'qa1@example.invalid');

INSERT INTO quotes (quote_no, customer_id, user_id, status, grand_total, created_at, updated_at)
SELECT 'QA-QUOTE-1', c.id, u.id, 'draft', 100.00, NOW(), NOW()
FROM customers c
JOIN users u ON u.username = 'qa_admin'
WHERE c.email = 'qa1@example.invalid'
  AND NOT EXISTS (SELECT 1 FROM quotes WHERE quote_no = 'QA-QUOTE-1')
LIMIT 1;
