-- Fix MySQL authentication for local development.
-- MySQL 8.0 defaults to caching_sha2_password which may not work
-- with all PHP clients. Switch to mysql_native_password.
ALTER USER 'root'@'localhost' IDENTIFIED WITH mysql_native_password BY 'root';
ALTER USER 'root'@'%' IDENTIFIED WITH mysql_native_password BY 'root';
CREATE USER IF NOT EXISTS 'proars_app'@'localhost' IDENTIFIED WITH mysql_native_password BY 'proars_app';
ALTER USER 'proars_app'@'localhost' IDENTIFIED WITH mysql_native_password BY 'proars_app';
GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'localhost';
ALTER USER 'proars_app'@'%' IDENTIFIED WITH mysql_native_password BY 'proars_app';

-- Create 127.0.0.1 entries for skip_name_resolve compatibility.
CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED WITH mysql_native_password BY 'root';
CREATE USER IF NOT EXISTS 'proars_app'@'127.0.0.1' IDENTIFIED WITH mysql_native_password BY 'proars_app';
GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_app'@'127.0.0.1';
FLUSH PRIVILEGES;
