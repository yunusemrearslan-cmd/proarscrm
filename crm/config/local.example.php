<?php
/**
 * Proars CRM - local settings template.
 *
 * Copy this file to crm/config/local.php and fill in your own values.
 * crm/config/local.php is ignored by git. Never commit it.
 *
 * You can also set these values with environment variables instead:
 * CRM_DB_HOST, CRM_DB_PORT, CRM_DB_NAME, CRM_DB_USER, CRM_DB_PASS.
 */

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);
if (!defined('DB_NAME')) {
    define('DB_NAME', 'proars_crm');
}
define('DB_USER', 'proars_app');
define('DB_PASS', 'change-me');
