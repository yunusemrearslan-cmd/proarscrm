-- ============================================================
-- migrate_089: IT SM module catalogue matches the /itsm/ pages
-- ============================================================
-- Pages and their permission keys:
--   index.php, includes/auth.php                         -> itsm.dashboard
--   tickets.php, ticket.php, ticket_new.php,
--   mail_accounts.php, mail_fetch.php                    -> itsm.tickets
--   devices.php, device.php, device_form.php             -> itsm.devices
--   jobs.php, job.php, job_new.php,
--   service_form.php, service_form_pdf.php               -> itsm.field
--   reports.php, reports_export.php,
--   report_warranty_expiring*.php                        -> itsm.reports
--
-- Re-runnable: refresh label, scope and sort order. It does not re-enable
-- a module that an administrator disabled. Stale IT SM keys are removed
-- so the Admin Control screen matches the pages that exist.
-- ============================================================

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES
    ('itsm.dashboard', 'IT SM · Servis Paneli',    'itsm', 110, 1),
    ('itsm.tickets',   'IT SM · Çağrılar',         'itsm', 120, 1),
    ('itsm.devices',   'IT SM · Cihaz Envanteri',  'itsm', 124, 1),
    ('itsm.field',     'IT SM · Saha Servisi',     'itsm', 126, 1),
    ('itsm.reports',   'IT SM · Servis Raporları', 'itsm', 130, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `scope` = VALUES(`scope`),
    `sort_order` = VALUES(`sort_order`);

DELETE FROM `user_module_permissions`
WHERE `module_key` LIKE 'itsm.%'
  AND `module_key` NOT IN (
      'itsm.dashboard',
      'itsm.tickets',
      'itsm.devices',
      'itsm.field',
      'itsm.reports'
  );

DELETE FROM `app_modules`
WHERE `module_key` LIKE 'itsm.%'
  AND `module_key` NOT IN (
      'itsm.dashboard',
      'itsm.tickets',
      'itsm.devices',
      'itsm.field',
      'itsm.reports'
  );
