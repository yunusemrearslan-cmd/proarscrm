<?php
/** Proars CRM - Çağrı Merkezi JSON API (scope=crm) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'calls_api.php';
callsApiHandle('crm');
