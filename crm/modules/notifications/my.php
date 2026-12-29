<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
header('Location: ' . BASE_URL . 'modules/admin/notification_preferences.php' . ($userId > 0 ? '?user_id=' . $userId : ''));
exit;
