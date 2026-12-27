<?php
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$limit = isset($argv[1]) ? (int)$argv[1] : 50;
$stats = processNotificationQueue($limit);
echo "processed={$stats['processed']} sent={$stats['sent']} failed={$stats['failed']}\n";
