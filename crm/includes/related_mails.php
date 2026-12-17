<?php
/**
 * Detay sayfalarına "İlgili Mailler" kartı eklemek için kısa giriş dosyası.
 * Kullanım: require_once INCLUDES_PATH . 'related_mails.php'; echo renderRelatedMails($pdo, 'customer', $id);
 */
require_once __DIR__ . '/email_module.php';

if (!function_exists('renderRelatedMails')) {
    function renderRelatedMails(PDO $pdo, string $entityType, int $entityId): string
    {
        return emailRelatedMailsHtml($pdo, $entityType, $entityId);
    }
}
