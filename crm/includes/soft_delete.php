<?php
require_once INCLUDES_PATH . 'audit.php';
/**
 * Proars CRM / IT SM - Soft-delete ve hard-delete yardımcıları
 *
 * Silme/geri yükleme işlemlerinde veritabanı güncellemesi ile denetim
 * kaydı (auditLog) tek yerden yapılır; böylece bir işleyici auditLog
 * çağrısını unutamaz.
 */

if (!function_exists('softDeleteRecord')) {
    /**
     * Kaydı soft-delete yapar ve denetim kaydı yazar.
     * @return bool Etkilenen satır varsa true
     */
    function softDeleteRecord(PDO $pdo, string $table, int $id, string $moduleKey): bool
    {
        $allowed = ['calls', 'tickets', 'customers', 'quotes', 'orders'];
        if (!in_array($table, $allowed, true) || $id <= 0) {
            return false;
        }

        $stmt = $pdo->prepare("UPDATE {$table} SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);

        if ($stmt->rowCount() > 0) {
            auditLog($moduleKey, $table, $id, 'delete');
            return true;
        }
        return false;
    }

    /**
     * Silinmiş kaydı geri yükler ve denetim kaydı yazar.
     * @return bool Etkilenen satır varsa true
     */
    function restoreRecord(PDO $pdo, string $table, int $id, string $moduleKey): bool
    {
        $allowed = ['calls', 'tickets', 'customers', 'quotes', 'orders'];
        if (!in_array($table, $allowed, true) || $id <= 0) {
            return false;
        }

        $stmt = $pdo->prepare("UPDATE {$table} SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id]);

        if ($stmt->rowCount() > 0) {
            auditLog($moduleKey, $table, $id, 'restore');
            return true;
        }
        return false;
    }
}

if (!function_exists('hardDeleteRecord')) {
    /**
     * Kalıcı (hard) silme + denetim kaydı. Basit tek-tablo silmeleri için.
     * Çok tablolu/iş mantıklı silmeler doğrudan auditLog çağırır.
     * @return bool Etkilenen satır varsa true
     */
    function hardDeleteRecord(PDO $pdo, string $table, int $id, string $moduleKey, string $action = 'delete'): bool
    {
        if ($id <= 0 || !preg_match('/^[a-z_]+$/', $table)) {
            return false;
        }
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            auditLog($moduleKey, $table, $id, $action);
            return true;
        }
        return false;
    }
}