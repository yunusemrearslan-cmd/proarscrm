# Database Restore: Core Data and Login Check

Use this checklist after restoring the `proars_crm` database from a backup.
It covers the minimum reference data, the admin account, and the login and
page checks.

## 1. Run the restore seed

`bin/daily_backup.php` and the restore drill run the seed automatically. After a
manual restore, run the seed step yourself:

```bash
php crm/tools/seed_restored_database.php
```

The seed connects with `crm/config/local.php`. To target another database, set
`CRM_DB_NAME`:

```bash
CRM_DB_NAME=proars_crm_restore_test php crm/tools/seed_restored_database.php
```

The seed is repeatable. It inserts missing rows and keeps existing values.

## 2. Minimum core rows after restore

| Table | Minimum | Expected seed rows |
|---|---|---|
| `app_modules` | 1 per core module | 33 rows |
| `quote_statuses` | 1 per status | 6 rows |
| `settings` | 25 core keys | 25 rows minimum; a full backup has more |
| `users` | 1 active admin | 1 or more rows with `role = 'admin'` and `is_active = 1` |

Core `app_modules` keys:
`crm.activities`, `crm.audit`, `crm.calendar`, `crm.calls`, `crm.commission`,
`crm.contracts`, `crm.customers`, `crm.dashboard`, `crm.demo`, `crm.documents`,
`crm.email`, `crm.integrations`, `crm.kvkk`, `crm.orders`, `crm.products`,
`crm.purchase`, `crm.quotes`, `crm.reports`, `crm.settings`, `crm.softphone`,
`crm.users`, `email_module`, `itsm.calls`, `itsm.changes`, `itsm.cmdb`,
`itsm.dashboard`, `itsm.devices`, `itsm.field`, `itsm.knowledge`,
`itsm.problems`, `itsm.reports`, `itsm.settings`, `itsm.tickets`.

Core `quote_statuses` codes:
`pending`, `sözlü_onay_alındı`, `approved`, `rejected`, `cancelled`,
`pending_approval`.

Core `settings` keys:
`settings_cache_version`, `company_name`, `company_email`, `company_phone`,
`company_address`, `company_tax_no`, `company_tax_office`, `default_currency`,
`default_validity_days`, `quote_prefix`, `dashboard_refresh_interval`,
`contract_warning_days`, `kvkk_backup_retention_days`, `mail_from_name`,
`mail_from_email`, `smtp_host`, `smtp_port`, `smtp_encryption`,
`theme_primary_color`, `theme_sidebar_color`, `theme_bg_color`,
`duplicate_detection_enabled`, `bank_change_approval_required`,
`po_approval_threshold`, `cost_savings_target_pct`.

Check the rows:

```sql
SELECT
  (SELECT COUNT(*) FROM app_modules) AS app_modules,
  (SELECT COUNT(*) FROM quote_statuses) AS quote_statuses,
  (SELECT COUNT(*) FROM settings) AS settings,
  (SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1) AS active_admins;
```

Every count must be greater than zero. With the seed, expect at least
`33 / 6 / 25 / 1`.

## 3. Admin account

An active admin is a `users` row with `role = 'admin'` and `is_active = 1`.
The seed keeps an existing active admin and does not change its password.

If no active admin exists, the seed sets the `admin` account active, or creates
it:

- username: `admin`
- email: `admin@proarscrm.com`
- role: `admin`
- status: active

Set the password with `CRM_SEED_ADMIN_PASSWORD` when the seed must create the
account:

```bash
CRM_SEED_ADMIN_PASSWORD='change-this-now' php crm/tools/seed_restored_database.php
```

If the variable is empty, the seed generates a random password and prints it
once. Change it after the first login.

## 4. Verify login and basic pages

Start the CRM for the restored database, or use the normal web address. Check
that login works and that these pages return HTTP 200:

- `crm/index.php` (login page)
- `crm/dashboard.php`
- `crm/modules/quotes/index.php`
- `crm/modules/customers/index.php`
- `crm/modules/calls/index.php`
- `crm/modules/products/index.php`
- `crm/modules/orders/index.php`
- `crm/modules/settings/index.php`
- `crm/modules/users/index.php`
- `crm/modules/audit/index.php`
- `crm/reports.php`

Manual check:

1. Open `/crm/` and log in as an active admin.
2. A correct login redirects to `dashboard.php`.
3. Open each page in the list and check that it loads without a database error.

Command-line check with `curl` (replace the address, user and password):

```bash
BASE="http://127.0.0.1:8080/crm/"
JAR="/tmp/crm_cookies.txt"
curl -s -c "$JAR" -o /tmp/crm_login.html "$BASE"
TOKEN=$(grep -oE 'name="csrf_token" value="[^"]+"' /tmp/crm_login.html | head -1 | sed -E 's/.*value="([^"]+)".*/\1/')
curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}\n' \
  --data-urlencode "csrf_token=$TOKEN" \
  --data-urlencode "username=admin" \
  --data-urlencode "password=YOUR_PASSWORD" \
  "$BASE"
for p in dashboard.php modules/quotes/index.php modules/customers/index.php \
  modules/calls/index.php modules/products/index.php modules/orders/index.php \
  modules/settings/index.php modules/users/index.php modules/audit/index.php reports.php; do
  curl -s -b "$JAR" -o /dev/null -w "%{http_code}  $p\n" "$BASE$p"
done
```

A good result is HTTP `302` with `Location: .../crm/dashboard.php` for the
login POST, and HTTP `200` for every page.

For a QA/test database only, the Playwright seed account is
`e2e_admin` / `Playwright123!`. Do not use that account on `proars_crm`.

## 5. If a check fails

- **Missing reference data:** run `php crm/tools/seed_restored_database.php`
  again and re-run the count query.
- **No active admin:** run the seed. It reactivates an existing `admin` row;
  if none exists, it creates the account with the password from
  `CRM_SEED_ADMIN_PASSWORD`.
- **Login returns HTTP 200 on `index.php` with an error:** check the username,
  password and `is_active` value. Also check for a login lockout.
- **Page returns HTTP 500 or a database error:** check `crm/logs/application_error_log`
  and the table schema of the restored database.
