-- QA baseline seed data: minimal reference rows so data-dependent regression tests pass.
-- Imported only by the QA runner (run_regression.php), never in production.

INSERT INTO users (id, username, email, password, full_name, role, is_active, created_at, updated_at)
VALUES (1, 'qa_admin', 'qa_admin@example.invalid', '$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a', 'QA Admin', 'admin', 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO users (id, username, email, password, full_name, role, is_active, created_at, updated_at)
VALUES (2, 'qa_admin2', 'admin@proarscrm.com', '$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a', 'QA Admin2', 'admin', 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO customers (id, customer_type, company_name, first_name, last_name, email, phone, is_active, created_at, updated_at)
VALUES
  (1, 'individual', NULL, 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW()),
  (2, 'individual', NULL, 'QA', 'Customer2', 'qa2@example.invalid', '05320000002', 1, NOW(), NOW()),
  (3, 'individual', NULL, 'QA', 'Customer3', 'qa3@example.invalid', '05320000003', 1, NOW(), NOW()),
  (4, 'individual', NULL, 'QA', 'Customer4', 'qa4@example.invalid', '05320000004', 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE id = id;

-- A quote so email's "İlgili Mailler" card test finds a record.
INSERT INTO quotes (id, quote_no, customer_id, user_id, status, grand_total, created_at, updated_at)
VALUES (1, 'QA-QUOTE-1', 1, 1, 'draft', 100.00, NOW(), NOW())
ON DUPLICATE KEY UPDATE id = id;
