-- Proars CRM - E-posta 3. faz: liste/sonsuz kaydırma ve arama için indeksler
-- (idempotent: indeks varsa atlanır)

SET @db := DATABASE();

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE mail_messages ADD INDEX idx_mail_list (user_id, folder, deleted_at, created_at)',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = @db AND table_name = 'mail_messages' AND index_name = 'idx_mail_list'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE mail_messages ADD INDEX idx_mail_star (user_id, is_starred, deleted_at)',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = @db AND table_name = 'mail_messages' AND index_name = 'idx_mail_star'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE mail_messages ADD INDEX idx_mail_received (user_id, received_at)',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = @db AND table_name = 'mail_messages' AND index_name = 'idx_mail_received'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
