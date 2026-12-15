-- Migration 017: Portal users and invites tables
-- ------------------------------------------------
-- portal_users: stores credentials for the customer portal.
-- ------------------------------------------------
CREATE TABLE IF NOT EXISTS portal_users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('customer', 'admin') DEFAULT 'customer',
    is_active TINYINT(1) DEFAULT 1,
    last_login DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- portal_invites: one‑time login links sent to users who are not yet registered.
-- ------------------------------------------------
CREATE TABLE IF NOT EXISTS portal_invites (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    token CHAR(64) NOT NULL UNIQUE,
    customer_id INT NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Indexes for fast look‑ups
CREATE INDEX idx_portal_users_email ON portal_users(email);
CREATE INDEX idx_portal_invites_token ON portal_invites(token);
CREATE INDEX idx_portal_invites_customer ON portal_invites(customer_id);
CREATE INDEX idx_portal_invites_used ON portal_invites(used);

-- ------------------------------------------------
-- Optional: migrate existing users who should have portal access.
-- ------------------------------------------------
-- Insert a portal_user row for every active user that has an email.
-- (Run only once after this migration.)
-- ------------------------------------------------
INSERT IGNORE INTO portal_users (user_id, email, password_hash, role)
SELECT id, email, password, 'customer'
FROM users
WHERE email IS NOT NULL AND password IS NOT NULL;
