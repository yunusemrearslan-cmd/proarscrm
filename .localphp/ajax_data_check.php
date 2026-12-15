<?php
require_once __DIR__ . '/../crm/config/app.php';
startSecureSession();
$_SESSION['user_id'] = 1;
$_GET = [];
include __DIR__ . '/../crm/modules/purchase/ajax_dashboard.php';
