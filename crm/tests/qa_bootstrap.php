<?php
/** Shared QA test bootstrap: resets DB state once per test run. */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
if (file_exists(INCLUDES_PATH . 'portal_rbac.php')) {
    require_once INCLUDES_PATH . 'portal_rbac.php';
}

$pdo = getDBConnection();

// Clean leftover QA state from earlier/crashed runs.
qa_http_precleanup($pdo);

// Ensure required modules are enabled.
$pdo->exec("UPDATE app_modules SET is_enabled = 1 WHERE module_key IN ('crm.calls','itsm.calls','crm.activities','crm.calendar')");

// Reset portal permission matrix to seed defaults.
$seedMatrix = [];
foreach (portalRoleSeedDefaults() as $key => $allowed) {
    [$role, $module, $cap] = explode('.', $key, 3);
    $seedMatrix[$role][$module][$cap] = (bool)$allowed;
}
portalApplyRolePermissionMatrix($pdo, $seedMatrix);

// Reset viewer tickets.create to 0 (test baseline).
$pdo->exec("UPDATE portal_role_capabilities SET allowed = 0 WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'");