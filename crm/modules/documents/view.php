<?php
/**
 * Proars CRM - Legacy document view link.
 *
 * File serving now goes through the authenticated /crm/download.php endpoint.
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$id = (int)($_GET['id'] ?? 0);
redirect(BASE_URL . 'download.php?type=document&id=' . $id);
