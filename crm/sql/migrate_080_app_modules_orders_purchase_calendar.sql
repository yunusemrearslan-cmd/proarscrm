-- ============================================================
-- migrate_080: app_modules — crm.orders, crm.purchase, crm.calendar
-- ============================================================
-- crm/includes/auth_check.php maps the orders, purchase and calendar
-- directories to these module keys and requires 'manage'. If a key is
-- missing from app_modules, userModuleAccess() returns 'none' and the
-- page is blocked for everyone. If the directory is also missing from
-- the map, the page has no module check at all.
--
-- The map entries already exist in auth_check.php. This migration adds
-- the missing catalog rows. crm.purchase is included so older databases
-- that skipped migration 079 are repaired too.
--
-- Re-runnable: ON DUPLICATE KEY UPDATE only refreshes the label. It does
-- not re-enable a module that an administrator disabled.
-- ============================================================

INSERT INTO `app_modules` (`module_key`, `label`, `scope`, `sort_order`, `is_enabled`)
VALUES
    ('crm.orders',   'CRM · Siparişler', 'crm', 75, 1),
    ('crm.calendar', 'CRM · Takvim',     'crm', 76, 1),
    ('crm.purchase', 'Satın Alım',       'crm', 100, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);
