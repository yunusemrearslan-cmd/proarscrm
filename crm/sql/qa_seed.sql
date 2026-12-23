-- QA baseline seed data: minimal reference rows so data-dependent regression tests pass.
-- Imported only by the QA runner (run_regression.php), never in production.
-- Uses natural keys instead of fixed IDs so the rows stay portable.
-- QA baseline is rebuilt from schema_fresh.sql + migrations + this seed (never the live DB).

INSERT INTO app_modules (module_key, label, scope, sort_order, is_enabled) VALUES
('crm.dashboard', 'CRM · Panel', 'crm', 10, 1),
('crm.quotes', 'CRM · Teklifler', 'crm', 20, 1),
('crm.customers', 'CRM · Müşteriler', 'crm', 30, 1),
('crm.products', 'CRM · Ürünler', 'crm', 40, 1),
('crm.contracts', 'CRM · Sözleşmeler', 'crm', 45, 1),
('crm.email', 'CRM · E-posta', 'crm', 48, 1),
('crm.demo', 'CRM · Demo Takibi', 'crm', 50, 1),
('email_module', 'E-posta Modülü', 'crm', 50, 1),
('crm.activities', 'CRM · Aktiviteler', 'crm', 55, 1),
('crm.calls', 'CRM · Çağrı Merkezi', 'crm', 56, 1),
('crm.documents', 'CRM · Belgelerim', 'crm', 60, 1),
('crm.commission', 'CRM · Hedef & Prim', 'crm', 65, 1),
('crm.reports', 'CRM · Raporlar', 'crm', 70, 1),
('crm.orders', 'CRM · Siparişler', 'crm', 75, 1),
('crm.calendar', 'CRM · Takvim', 'crm', 76, 1),
('crm.users', 'CRM · Kullanıcılar', 'crm', 80, 1),
('crm.settings', 'CRM · Ayarlar', 'crm', 90, 1),
('crm.audit', 'CRM · Yetki & Denetim', 'crm', 95, 1),
('crm.integrations', 'CRM · Entegrasyonlar', 'crm', 96, 1),
('crm.kvkk', 'CRM · KVKK & Yedekleme', 'crm', 97, 1),
('crm.purchase', 'Satın Alım', 'crm', 100, 1),
('itsm.dashboard', 'IT SM · Servis Paneli', 'itsm', 110, 1),
('itsm.tickets', 'IT SM · Çağrılar', 'itsm', 120, 1),
('itsm.calls', 'IT SM · Çağrı Merkezi', 'itsm', 122, 1),
('itsm.devices', 'IT SM · Cihaz Envanteri', 'itsm', 124, 1),
('itsm.field', 'IT SM · Saha Servisi', 'itsm', 126, 1),
('itsm.reports', 'IT SM · Servis Raporları', 'itsm', 130, 1),
('itsm.problems', 'IT SM · Sorun Yönetimi', 'itsm', 140, 1),
('itsm.changes', 'IT SM · Değişiklik Yönetimi', 'itsm', 150, 1),
('itsm.cmdb', 'IT SM · CMDB', 'itsm', 160, 1),
('itsm.knowledge', 'IT SM · Bilgi Bankası', 'itsm', 170, 1),
('itsm.settings', 'IT SM · SLA & AI Ayarları', 'itsm', 180, 1)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  scope = VALUES(scope),
  sort_order = VALUES(sort_order),
  is_enabled = VALUES(is_enabled);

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
