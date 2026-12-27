# Deployment Checklist - Proars CRM & IT SM

## Overview
LAMP stack deployment with Maria Mar 10.4+, PHP 8.1+, MySQL 8.0+. All scripts verified with `php -l` (no syntax errors). Idempotent: re-running does not corrupt state.

---

## 0. Pre-Deploy Schema Check

Run this before any migration or file copy. It checks the database that the deploy will use. It only reads the schema and does not change data.

```bash
php scripts/schema_check.php
```

- Exit code `0`: all checks passed. Continue with the deploy.
- Exit code `1`: one or more mismatches. Stop the deploy. Fix the schema or update the code before you continue.
- Do not run later deploy steps when this check fails.

---

## 1. Database Migrations (strict order)

Run migrations 002 → 028 via `php crm/sql/run_migration.php`.

**Completed:**
- Migration 019 (`migrate_009_itsm_field_service.sql`): Added `deleted_at` columns to `purchase_orders` and `activities` tables.

**All migrations 002‑028 must run in order.** Do not skip or reorder.

---

## 2. File Permissions

| File/Path | Permission | Notes |
|---|---|---|
| `crm/config/local.php` | 600 (owner read/write only) | Git‑ignored, contains DB credentials |
| UI scripts (PHP files in web root) | 755 | Executable by web server |
| Upload directories | 755 | `uploads/`, `uploads/products/` |
| Configuration files | 640 | Readable by web server, not by other users |

Set with: `chmod 600 crm/config/local.php && chmod -R 755 crm/modules/itsm/ crm/modules/orders/ crm/modules/purchase/`

---

## 3. Environment Configuration

- **DB credentials never hard‑coded.** Derived from `CRM_DB_*` environment variables or read from `crm/config/local.php` (git‑ignored).
- Required env vars (or values in `local.php`):
  - `CRM_DB_host` / `CRM_DB_name` / `CRM_DB_user` / `CRM_DB_pass`
  - `CRM_DB_prefix` (default: empty)
  - `BASE_URL` (e.g. `http://localhost/crm` or `https://crm.proars.com`)
  - `ITSM_URL` (e.g. `http://localhost/itsm`)
- `config/app.php` loads these values via `startSecureSession()`.

---

## 4. Directory Structure Verification

Ensure these module directories exist under `crm/modules/`:

- `activities`, `audit`, `calendar`, `commission`, `contracts`
- `customers`, `demo`, `documents`, `integrations`, `invoices`
- `kvkk`, `orders`, `portal`, `products`, `purchase`
- `quotes`, `search`, `settings`, `users`

Missing directories will cause `requireModuleAccess()` to fail.

### Background Job Wrapper (`bin/run_job.php`)

The shared job wrapper is kept in this repository at `bin/run_job.php` and is not deploy-only. Copy it to the deploy root's `bin/` folder, next to `crm/`:

```bash
mkdir -p /c/xampp/htdocs/crm/bin
cp bin/run_job.php /c/xampp/htdocs/crm/bin/run_job.php
cmp -s bin/run_job.php /c/xampp/htdocs/crm/bin/run_job.php && echo "run_job.php in sync"
```

On the local XAMPP deploy the target is `C:\xampp\htdocs\crm\bin\run_job.php`. The wrapper resolves `../crm/config/app.php` and `../crm/includes/job_status.php`, so `bin/` and `crm/` must stay siblings. See [docs/BACKGROUND_JOBS.md](docs/BACKGROUND_JOBS.md) for the full layout, job keys, log location, and the `Proars CRM Email Sync` Task Scheduler example.

---

## 5. IT SM Specific Setup

| Step | Description |
|---|---|
| **Auth check** | `crm/includes/auth_check.php` maps module dirs to permission keys. `orders`, `purchase`, `calendar` already mapped (lines 41‑43). |
| **Warranty expiry** | `itsm/ticket_new.php` checks `customer_devices.warranty_end`; sets `billable=1` and shows warning if expired. |
| **Warranty report** | `itsm/report_warranty_expiring.php` lists devices with `warranty_end` within next 30/60 days. |
| **Order status email** | `crm/modules/orders/sendMailWithSettings()` triggered when status changes to `shipped` or `delivered`. |

---

## 6. Cleanup (done)

- Removed leftover `.bak`, test, and backup files from web root.
- Verified `php -l` on all touched files is clean.

---

## 7. Smoke Tests (run after deployment)

1. **Migration check:** `php crm/sql/run_migration.php status` → migrations 002‑028 applied.
2. **Permission check:** `ls -la crm/config/local.php` → 600. `ls -la crm/modules/itsm/` → 755.
3. **Ticket creation:** Open IT SM ticket with a device whose `warranty_end` is past → flash: *"Bu cihazın garanti süresi dolmuş. Ücretli onarım gerekli."* and `billable=1`.
4. **Warranty report:** Visit `/itsm/report_warranty_expiring.php` → lists devices expiring within 30/60 days.
5. **Order status email:** Update an order status to `shipped` or `delivered` → customer receives email via SMTP.
6. **Portal role seed check:** `php crm/tools/check_portal_role_seed_defaults.php` → `[OK]` and exit code 0. It lists any portal role permission row that differs from the `migrate_116` seed, such as a stale `viewer.tickets.create=1`. Exit code 1 means stale rows exist.

---

## 8. Rollback (if needed)

- Migrations are idempotent (`IF NOT EXISTS` / `INSERT IGNORE`). 
- To undo: run `php crm/sql/run_migration.php down` (if available) or manually revert the schema changes of the last applied migration.
- Always backup `crm/config/local.php` and the database before major changes.

---

## 9. Credentials & Secrets

- **Never commit** `crm/config/local.php` or any file with DB passwords.
- Add `local.php` to `.gitignore`.
- Use `CRM_DB_*` environment variables in production (Docker, VPS, or CI/CD).
- SMTP password is not stored in `settings`. It comes from `SMTP_PASSWORD` env var, then `crm/config/secrets.php`, then `settings.smtp_password` as fallback. `secrets.php` is git-ignored.
- SMTP host, port, encryption, username, and from address are saved in `settings` through Admin > Mail Settings. Use your provider's SMTP server for real delivery; `127.0.0.1:2525` is only a local test sink.

---

## 10. Checklist Before Going Live

- [ ] Pre-deploy schema check passed: `php scripts/schema_check.php` exited 0.
- [ ] All migrations 002‑028 applied in order.
- [ ] `crm/config/local.php` exists with correct DB settings; chmod 600.
- [ ] Web‑root PHP files chmod 755; config files chmod 640.
- [ ] `BASE_URL` and `ITSM_URL` set correctly in `config/app.php`.
- [ ] SMTP host, port, encryption, username, and from address set in Admin > Mail Settings.
- [ ] SMTP password set in `SMTP_PASSWORD` or `crm/config/secrets.php`; do not commit it.
- [ ] PHP `openssl` extension enabled and a test email sent successfully.
- [ ] PHP `fileinfo` extension enabled (required for contract_documents and product_images MIME type validation).
- [ ] Module directories present under `crm/modules/`.
- [ ] `crm/config/.gitignore` includes `local.php`.
- [ ] Run smoke tests (sections 7.1‑7.5).
- [ ] Verify no secrets in git history or commits.

## 11. Task Setup Notes

There are five installer scripts. Each one prints `Gorev kuruldu: <task name>` and then the task details.

| Installer | Task name | Script | Account | Schedule |
|---|---|---|---|---|
| `tools/backup/install_drill_task.ps1` | `Proars CRM Haftalik Geri Yukleme Testi` | `tools/backup/restore_drill_weekly.ps1` | SYSTEM (ServiceAccount, RunLevel Highest) | Every Monday, 03:30 (default) |
| `tools/health/install_task.ps1` | `Proars CRM Saglik Kontrolu` | `tools/health/crm_health_check.ps1` | SYSTEM (ServiceAccount, RunLevel Highest) | At start-up, 1 minute delay |
| `tools/health/install_watchdog_task.ps1` | `Proars CRM Gorev Bekcisi` | `tools/health/task_watchdog.ps1` | SYSTEM (ServiceAccount, RunLevel Highest) | Every day, 08:00 (default), 30 minute limit |
| `tools/health/install_telephony_health_task.ps1` | `Proars CRM Santral Saglik Kontrolu` | `tools/health/telephony_health_check.ps1` | SYSTEM (ServiceAccount, RunLevel Highest) | Every 15 minutes (default) |
| `crm/bin/install_telephony_worker_task.ps1` | `Proars CRM Telephony Worker` | `crm/bin/telephony_worker.php` | S4U (current user) | At start-up, 1 minute delay |

The daily backup, `bin/daily_backup.php`, has no installer. Register it once with
the command in [docs/BACKUP_NEW_MACHINE.md](docs/BACKUP_NEW_MACHINE.md), step 9.

`task_watchdog.ps1` also checks the `Proars CRM Santral Saglik Kontrolu` and `Proars CRM Telephony Worker` tasks. It reports a missing task, a disabled task, a stopped worker, a non-zero health-check result, a stale last run, or a task that points to the wrong script. It sends failure alerts through the CRM email queue.

To verify a task, read the user, command and schedule in the installer output. The drill installer also takes `-RunOnce`. With it, the task runs once and the output shows the last run time and the result code.
