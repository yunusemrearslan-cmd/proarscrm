-- Proars CRM - E-posta 3. faz: liste/sonsuz kaydırma ve arama için indeksler
-- (idempotent: indeks varsa atlanır)
-- Not: MariaDB 10.1+ CREATE INDEX destekler; PREPARE/EXECUTE
-- kullanılmadığı için migration runner ile tekrar çalıştırılabilir.

CREATE INDEX idx_mail_list ON mail_messages (user_id, folder, deleted_at, created_at);
CREATE INDEX idx_mail_star ON mail_messages (user_id, is_starred, deleted_at);
CREATE INDEX idx_mail_received ON mail_messages (user_id, received_at);
