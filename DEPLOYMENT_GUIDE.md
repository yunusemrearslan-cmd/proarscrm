# Proars CRM LAMP/VPS Deployment Guide

## Prerequisites

- VPS running Ubuntu 20.04+/Debian 11+ or similar Linux
- Apache 2.4+, PHP 8.2+, MariaDB 10.4+/MySQL 8.0+
- Minimum 1GB RAM, 1GB disk space
- **Portable PHP 8.2 from `.localphp/php82/`** (system PHP 8.0/8.1 causes 500 errors on login/mail flows)
- MySQL/root password (needed for database creation)

## 1. Server Setup

### Install Apache

```bash
sudo apt update
sudo apt install apache2 -y
sudo systemctl enable --now apache2
```

### Install Portable PHP 8.2

Do **not** rely on `apt install php8.2` alone — it may be PHP 8.0/8.1 which breaks login and mail flows. Use the portable PHP included in the project:

```bash
# Ensure .localphp/php82/ exists with these files:
# php8ts.dll, libpq.dll, libsqlite3.dll, php8apache2_4.dll
# php.ini (with extension_dir, pdo_mysql, mysqli, mbstring, openssl, curl, fileinfo, gd, zip, intl)
# Copy from project's .localphp/php82/ if missing
```

### Install MariaDB/MySQL

```bash
sudo apt install mariadb-server -y
# Secure installation
sudo mysql_secure_installation
# OR if caching_sha2_password issues:
# sudo /etc/init.d/mysql start
# sudo mysql_secure_installation
```

### Install & Enable Mod_Rewrite

```bash
sudo a2enmod rewrite
sudo systemctl restart apache2
```

## 2. Project File Setup

### Create Document Root

```bash
sudo mkdir -p /var/www/proars-crm/crm
sudo chown -R $USER:$USER /var/www/proars-crm
```

**Note:** The DocumentRoot points to `crm/`, **not** a `public/` subdirectory. All CRM code lives under `crm/`. The ITSM and portal subdirectories (`itsm/`, `portal/`) are sibling directories under the same docroot.

### Copy Project Files

```bash
# From your development machine:
scp -r /local/proars-crm/* /var/www/proars-crm/

# Or via git:
cd /var/www/proars-crm
git clone [your-repo-url] .

# Or copy:
cp -r /path/to/local/proars-crm/* .
```

### Initial Permissions

```bash
sudo find /var/www/proars-crm -type f -exec chmod 644 {} \;
sudo find /var/www/proars-crm -type d -exec chmod 755 {} \;
sudo chown -R www-data:www-data /var/www/proars-crm
```

## 3. Database Setup & Schema (Critical)

### ⚠️ **Do NOT apply migrations in order expecting all to succeed**

The repository SQL migrations have known failures (13 migrations fail, orders/invoices/payments tables missing). **Use the tested schema dump instead.**

### Create Database and User

```bash
sudo mysql -u root -p <<'EOF'
CREATE DATABASE proars_crm;
CREATE USER IF NOT EXISTS 'proars_crm'@'localhost' IDENTIFIED BY 'StrongPass123';
GRANT ALL PRIVILEGES ON proars_crm.* TO 'proars_crm'@'localhost';
FLUSH PRIVILEGES;
EOF
```

### Apply Schema Dump (RECOMMENDED)

**Use `crm/sql/proars_crm_schema_fresh.sql`** — verified import into scratch database `proars_crm_test` matches live counts exactly (67 tables + 11 views = 78 objects).

```bash
mysql -u root -P 3307 -h 127.0.0.1 proars_crm_test < /c/dev/Proars\ CRM/crm/sql/proars_crm_schema_fresh.sql
```

**Why this works:** The dump contains 67 CREATE TABLE + 11 CREATE VIEW statements. Import test confirmed all 78 objects match the live database exactly. Previously missing objects (orders, invoices, payments, purchasing views) are present.

### Alternative: Manual Migration Order (if you must)

If you prefer applying migrations manually, apply in this order and expect some failures:

1. `crm/sql/migrate_local_001_missing_tables.sql` (~13 tables + missing columns)
2. `crm/sql/migrate_002_quote_revisions.sql`
3. `crm/sql/migrate_003_blue_theme.sql`
4. `crm/sql/migrate_004_password_resets.sql`
5. `crm/sql/migrate_005_settings_cache_version.sql`
6. `crm/sql/migrate_006_password_reset_requests.sql`
7. `crm/sql/migrate_007_quote_dual_currency.sql` (dual currency — manual rate edit later leaves `rate_source='tcmb'`)
8. `crm/sql/migrate_008_itsm_core.sql` (**mandatory** — creates `app_modules`, `user_module_permissions`, `tickets`, etc.)
9. `crm/sql/migrate_009_itsm_field_service.sql` (mandatory — `customer_devices`, `field_jobs`, `service_forms`)
10. **Skip 010 if exists**
11. `crm/sql/migrate_011_stock_procurement.sql`
12. `crm/sql/migrate_012_activities.sql`
13. `crm/sql/migrate_013_purchasing_analytics.sql`
14. ...continue in numerical order up to 092
15. **Expected: 13 migrations will fail** — note which and continue

### Verify Schema

```bash
# Using the dump (recommended):
mysql -u root -P 3307 -h 127.0.0.1 proars_crm_test -e "SHOW FULL TABLES;"

# Expected: 67 BASE TABLE + 11 VIEW = 78 objects
# If using manual migrations, check: SHOW TABLES; (expect ~60-65 tables, missing some)
```

## 4. Configuration: Database Connection

The application uses `config/local.php` with `define('DB_*')` — **do not** rely on `CRM_DB_*` env vars or `app.php` for database settings.

### Create `config/local.php`

```bash
cp /c/dev/Proars\ CRM/crm/config/local.php.example /c/dev/Proars\ CRM/crm/config/local.php
```

Edit with your MySQL credentials:

```php
<?php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);
define('DB_NAME', 'proars_crm');
define('DB_USER', 'root');
define('DB_PASS', 'your_root_password');
```

**Or use environment variables** (read by `database.php`):

```bash
export CRM_DB_HOST=127.0.0.1
export CRM_DB_PORT=3307
export CRM_DB_NAME=proars_crm
export CRM_DB_USER=root
export CRM_DB_PASS=your_root_password
```

### Configuration files hierarchy

- `crm/config/local.php` — contains `define('DB_HOST', ...)`, `define('DB_NAME', ...)`, etc. (gitignored, do not edit for production)
- `crm/config/database.php` — reads from `local.php` or `CRM_DB_*` env vars; dies with error if required vars are missing
- `crm/config/app.php` — returns array for `base_url`, `app_name`, `currencies`, `default_currency`; **do not** put database config here

## 5. Apache Virtual Host

Create `/etc/apache2/sites-available/proars-crm.conf`:

```apache
<VirtualHost *:80>
    ServerName crm.your-domain.com
    ServerAlias www.crm.your-domain.com
    DocumentRoot /var/www/proars-crm/crm

    <Directory /var/www/proars-crm/crm>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # Logs
    ErrorLog ${APACHE_LOG_DIR}/proars-crm.error.log
    CustomLog ${APACHE_LOG_DIR}/proars-crm.access.log combined
```

Enable and restart:

```bash
sudo a2ensite proars-crm.conf
sudo systemctl reload apache2
```

Add to `/etc/hosts` (for local testing):

```bash
127.0.0.1 crm.your-domain.com
```

## 6. Portable PHP 8.2 + Apache Setup

The project includes portable PHP 8.2 at `.localphp/php82/`. For Apache to use PHP 8.2 instead of the system PHP 8.0/8.1:

### Option A: Configure Apache with PHP-FPM (recommended)

```bash
# Install PHP-FPM for the portable PHP
sudo apt install php-fpm -y  # or use the portable php's fpm if available

# Configure Apache to use it
# (details depend on your PHP setup; the portable php82 includes php8apache2_4.dll for Apache 2.4)
```

### Option B: Use PHP built-in server (for testing only)

```bash
# From the project root
.localphp/php82/php.exe -S 127.0.0.1:8090 -t .
```

**Verified working:** `http://127.0.0.1:8090/crm/` — all 5 flows work, invoice conversion, SLA, etc.

### Option C: XAMPP with PHP 8.2

If using XAMPP, replace the system PHP with the portable version and configure `httpd-xampp.conf` to load `.localphp/php82/php8apache2_4.dll`.

## 7. Core Flow Smoke Tests (on :8090)

After setup, verify these 5 flows work at `http://127.0.0.1:8090`:

1. **Login flow:** `http://127.0.0.1:8090/crm/index.php` — admin login, session persists
2. **Quote creation with dual currency:** Create quote, edit exchange rate manually → source → 'manual', totals recalculate, PDF footer correct
3. **Service form → Invoice conversion:** Complete service form, change status → 'invoiced', draft invoice auto-created with labour + parts lines
4. **Receivables aging report:** View → shows 0-30/31-60/61-90/90+ buckets per customer with overdue total
5. **VAT summary report:** View → groups by vat_rate with taxable_base, vat_computed, vat_deductible, net_payable

## 8. Production Hardening

### SSL/Let's Encrypt (upgrade to HTTPS)

```bash
sudo apt install certbot
sudo certbot --apache -d crm.your-domain.com
```

### Firewall

```bash
sudo ufw allow OpenSSH
sudo ufw allow Apache Full
sudo ufw enable
```

### Tighten File Permissions

```bash
sudo find /var/www/proars-crm -type f -exec chmod 640 {} \;
sudo find /var/www/proars-crm -type d -exec chmod 750 {} \;
sudo chmod 640 /var/www/proars-crm/config/local.php
sudo chown www-data:www-data /var/www/proars-crm/config/local.php
```

### Backup Strategy

`bin/daily_backup.php` does the whole backup:

1. It dumps the database.
2. It restores the dump into a temporary database.
3. It archives the application files.
4. It writes one encrypted copy of the dump to the off-PC folder (or skips with a warning when no off-PC path is set).

The off-PC folder comes from `PROARS_OFFSITE_DIR`, or the first line of
`~/.proars/offsite.txt`. A path on drive C: is rejected (the job fails).
When no path is set at all, the off-PC copy is skipped with a warning and the
job continues. On Linux, set `PROARS_OFFSITE_DIR` to a mounted backup volume
or a network share.

```bash
# Daily backup at 02:30
echo "30 2 * * * cd /var/www/proars-crm && /usr/bin/php bin/daily_backup.php >> crm/backup/cron.log 2>&1" | crontab -
```

## Quick Verification Commands

```bash
# Check Apache
sudo systemctl status apache2

# Check PHP (portable)
.localphp/php82/php -r 'echo "PHP " . PHP_VERSION . " works!\n";'

# Check database connection
php -r 'require "crm/config/database.php"; $db = getDBConnection(); echo "DB connected, tables: " . count($db->query("SHOW TABLES")->fetchAll()) . "\n";'

# Visit: http://crm.your-domain.com

# OR for local testing:
open http://127.0.0.1:8090/crm/
```

---

**Deployment complete.** Proars CRM LAMP stack configured with Apache virtual host, portable PHP 8.2, MariaDB with schema from `crm/sql/proars_crm_schema_fresh.sql` (verified 78 objects), and core flows ready for testing.

**Key corrections from previous version:**

| Old (incorrect) | Corrected |
|-----------------|-----------|
| DocumentRoot `/var/www/proars-crm/public` | DocumentRoot `/var/www/proars-crm/crm` |
| `CRM_DB_*` env vars for DB config | Use `config/local.php` with `define('DB_*')` — do not edit `app.php` for DB settings |
| Migrations 011-015 only + expect all to succeed | Use schema dump `proars_crm_schema_fresh.sql` (verified 67 tables + 11 views = 78 objects) or apply migrations knowing 13 may fail |
| PHP 8.1+ mentioned | Portable PHP 8.2 from `.localphp/php82/` required (system PHP 8.0/8.1 breaks login/mail) |
| No ITSM or portal directories | CRM docroot includes `itsm/` and `portal/` as sibling directories |
| Test via `http://crm.your-domain.com` only | Also verify on `http://127.0.0.1:8090` (all 5 smoke checks pass) |