# QA Test Server Setup — Proars CRM

## 1. Dedicated QA Database User

**Created**: `qa_user`@`127.0.0.1` in `proars_crm_test`

| Attribute | Value |
|-----------|-------|
| Username | `qa_user` |
| Password | `QaPass123` |
| Host | `127.0.0.1` |
| Database | `proars_crm_test` |
| Privileges | ALL on `proars_crm_test.*` |

### Verify QA User Connection
```bash
cd /c/dev/Proars CRM
php -r "\$db = new PDO('mysql:host=127.0.0.1;dbname=proars_crm_test', 'qa_user', 'QaPass123'); echo 'QA user connected OK: ' . \$db->query('SELECT 1')->fetchColumn() . \"\n\";"
```

### Recreate QA User (if needed)
```bash
php /tmp/fix_qa_user.php
```

---

## Composer Dependencies (Required)

`crm/vendor/` is gitignored. Install dependencies from the project root before starting the server:

```bash
composer install --no-dev --optimize-autoloader
```

The guard in `crm/includes/vendor_guard.php` is loaded by Composer through `composer.json` (`autoload.files`), so it survives `composer install` and `composer dump-autoload`.

---

## 2. Start Apache on Port 8090

**DocumentRoot**: `crm/` (project root)

### Using Portable PHP 8.2 + Apache

```bash
# 1. Ensure portable PHP is set up
# - .localphp/php82/ must contain php.exe, php8apache2_4.dll, php.ini
# - Apache must be installed and running

# 2. Start Apache with portable PHP
#    (httpd.conf must point to .localphp/php82 for PHP module)
httpd -k start -f "/path/to/conf/httpd.conf"

# 3. Verify CRM is accessible
#    Open: http://127.0.0.1:8090/
#    Login: qa_user / QaPass123
```

### If Apache is Already Installed as Service
```bash
# Start Apache on port 8090 (ensure Listen 8090 in httpd.conf)
sudo apachectl -k start -D "Listen 8090"

# Or using net start
net start apache2 -D "Listen 8090"

# Verify:
# http://127.0.0.1:8090/
```

### Apache Configuration Notes
- `DocumentRoot "/c/dev/Proars CRM/crm"`
- `.htaccess` in `crm/` handles front-controller routing
- `mod_rewrite` must be enabled
- `vendor/composer/` and `three_way_match.php` are blocked by `.htaccess`

---

## 3. Start PHP Built-in Server on Port 8095

**DocumentRoot**: `crm/`

```bash
# Navigate to project directory
cd /c/dev/Proars CRM

# Start PHP built-in server
#    -t : document root
#    -S : host:port
php -S 127.0.0.1:8095 -t crm/

# Verify CRM is accessible
#    Open: http://127.0.0.1:8095/
#    Login: qa_user / QaPass123
```

### PHP Server Notes
- Works with PHP 8.2 from `.localphp/php82/php.exe`
- PHP's built-in server does not process `.htaccess`; use Apache if you need rewrite rules
- **Cannot use `0.0.0.0`** — must bind to `127.0.0.1`
- Server logs appear in terminal; errors write to `crm/logs/application_error_log`

---

## 4. Login Credentials (QA)

| Access Level | Username | Password |
|--------------|----------|----------|
| CRM Web UI   | `qa_user` | `QaPass123` |
| Database     | `qa_user` | `QaPass123` |
| PHPMyAdmin   | `root`   | (system default) |

### Login Flow
1. Open browser: `http://127.0.0.1:8090/` OR `http://127.0.0.1:8095/`
2. Click "Login" 
3. Enter: `qa_user` / `QaPass123`
4. Access: quotes, contracts, tickets, reports, settings

### Expected After Login
- Dashboard shows CRM data from `proars_crm_test`
- 78 tables + 11 views accessible
- Dual-currency quote flows functional
- Accessibility features active (label for=, aria-live, skip-link)

---

## 5. Repeatable Workflow

```bash
# Option A: Apache on 8090
# 1. Start Apache (see section 2)
# 2. Open http://127.0.0.1:8090/
# 3. Login with qa_user / QaPass123
# 4. Run tests / verify features
# 5. Stop Apache: sudo apachectl -k stop

# Option B: PHP built-in server on 8095
# 1. Start: php -S 127.0.0.1:8095 -t crm/
# 2. Open http://127.0.0.1:8095/
# 3. Login with qa_user / QaPass123
# 4. Run tests / verify features
# 5. Stop: Ctrl+C in terminal
```

### Without Recreating QA User
- QA user persists in `proars_crm_test` across sessions
- Only reset/test data needs re-seeding if database is wiped
- To fully reset: use `php /tmp/verify_crm.sh` or manual SQL dumps

---

## 6. Troubleshooting

| Issue | Cause | Fix |
|-------|-------|-----|
| 500 error on login | Wrong PHP version (not 8.2) | Use `.localphp/php82/php.exe` |
| Port already in use | Another server on 8090/8095 | Kill existing process, change port |
| QA login fails | User host mismatch | Ensure connection uses `127.0.0.1` not `localhost` |
| CSS/JS not loading | `.htaccess` not processed | Ensure `mod_rewrite` or use full HTTP server |

---

## 7. E-posta Güvenlik Regresyon Testi (tek komut)

Ön koşul: CRM sunucusu erişilebilir olmalı. Varsayılan adres `http://localhost:8080/crm/`.

### Windows (cmd)

```cmd
.\test-email.cmd
```

Farklı sunucu adresi için:

```cmd
.\test-email.cmd http://127.0.0.1:8090/crm/
```

### Git Bash (doğrudan)

```bash
  .localphp/php82/php.exe -c .localphp/php82/php.ini \
  crm/tests/run_tests.sh email
```

### Composer (Composer ve doğru PHP PATH'teyse)

```bash
composer test:email
```

Test kendi geçici QA kullanıcı, hesap, mail ve ek verilerini oluşturur; sonunda temizler. Çıkış kodu `0` ise tüm kontroller geçti.

---

## 8. Dedicated QA Database (Regression Suite)

Tests use a separate database (`proars_crm_qa`) to avoid touching live data.

### Start PHP Server with QA Database

```bash
# Git Bash (document root must be the project root, not crm/)
CRM_DB_NAME=proars_crm_qa php -S 127.0.0.1:8091 -t "C:/dev/Proars CRM"

# Or with process manager
CRM_DB_NAME=proars_crm_qa php -S 127.0.0.1:8091 -t "C:/dev/Proars CRM" > /tmp/php8091.log 2>&1 &
```

### Run Regression Suite

```bash
CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_qa CRM_DB_USER=proars_app CRM_DB_PASS=<app_password> CRM_DB_ADMIN_USER=root CRM_DB_ADMIN_PASS=<admin_password> php crm/tests/run_regression.php
```

### CLI Flags

| Flag | Description |
|------|-------------|
| `--force` | Run quarantined tests as well. Without this flag, quarantined tests are skipped. |
| `--unquarantine=<name>` | Remove a test from the quarantine list and exit. |
| `--quarantine-list` | List all test names currently in the quarantine file and exit. |
| `--changed` | Run only tests whose source files changed since the last git commit. |

```bash
# List quarantined tests
php crm/tests/run_regression.php --quarantine-list

# Remove a test from quarantine
php crm/tests/run_regression.php --unquarantine=calls

# Run quarantined tests too
php crm/tests/run_regression.php --force

# Run only changed tests
php crm/tests/run_regression.php --changed
```

### Notes
- `run_regression.php` builds its template database from `crm/sql/proars_crm_baseline.sql` and resets the QA database before each test.
- The default `CRM_DB_NAME` is `proars_crm_qa_<shell_pid>`; set it explicitly to reuse a fixed name.
- The PHP server must use the same `CRM_DB_NAME` as the runner (via env var).
- `CRM_DB_PASS` and `CRM_DB_ADMIN_PASS` default to empty; set them when the DB requires a password.
- `app_modules` flips (crm.calls, itsm.calls) now happen on the QA database only.
