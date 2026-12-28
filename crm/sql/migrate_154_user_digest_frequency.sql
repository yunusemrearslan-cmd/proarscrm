-- Per-user digest email frequency: daily, weekly (Mondays), or none.
ALTER TABLE users ADD COLUMN digest_frequency ENUM('daily','weekly','none') NOT NULL DEFAULT 'daily' AFTER is_active;
CREATE INDEX idx_users_digest_frequency ON users (digest_frequency);