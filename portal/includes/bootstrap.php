<?php
/**
 * Proars CRM - Müşteri Portalı önyükleme
 *
 * CRM ile aynı yapılandırmayı ve yardımcıları kullanır, ancak oturumu ayrı
 * çerez adıyla açar (PROARSPORTAL) — personel oturumuyla karışmaz.
 */

require_once __DIR__ . '/../../crm/config/app.php';
require_once dirname(__DIR__, 2) . '/itsm/includes/helpers.php';
require_once INCLUDES_PATH . 'contracts.php';
require_once INCLUDES_PATH . 'orders.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

if (session_status() === PHP_SESSION_NONE) {
    session_name('PROARSPORTAL');
}
startSecureSession();

define('PORTAL_NAME', 'Müşteri Portalı');

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/layout.php';
