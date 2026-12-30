-- Fix authentication for local development (MariaDB compatible).
ALTER USER 'root'@'localhost' IDENTIFIED BY 'root';
ALTER USER 'root'@'%' IDENTIFIED BY 'root';
CREATE USER IF NOT EXISTS 'proars_app'@'localhost' IDENTIFIED BY 'proars_app';
ALTER USER 'proars_app'@'localhost' IDENTIFIED BY 'proars_app';
GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'localhost';
ALTER USER 'proars_app'@'%' IDENTIFIED BY 'proars_app';

-- Create 127.0.0.1 entries for skip_name_resolve compatibility.
CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY 'root';
CREATE USER IF NOT EXISTS 'proars_app'@'127.0.0.1' IDENTIFIED BY 'proars_app';
GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'127.0.0.1';
FLUSH PRIVILEGES;

-- Seed application schema (tables) from the committed baseline dump.
SOURCE /tmp/proars_schema.sql;
