<?php
require_once INCLUDES_PATH . 'audit.php';

/**
 * Proars CRM / IT SM - Soft-delete ve hard-delete yardımcıları
 *
 * Silme/geri yükleme işlemlerinde veritabanı güncellemesi ile denetim
 * kaydı (auditLog) tek yerden yapılır; böylece bir işleyici auditLog
 * çağrısını unutamaz.
 */

/** Soft-delete destekleyen tablolar (deleted_at kolonu olan). */
const SOFT_DELETE_TABLES = ['calls', 'tickets', 'customers', 'quotes', 'orders'];

if (!function_exists('softDeleteRecord')) {
    function softDeleteRecord(PDO $pdo, string $table, int $id, string $moduleKey): bool
    {
        if (!in_array($table, SOFT_DELETE_TABLES, true) || $id <= 0) {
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

    function restoreRecord(PDO $pdo, string $table, int $id, string $moduleKey): bool
    {
        if (!in_array($table, SOFT_DELETE_TABLES, true) || $id <= 0) {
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
    function hardDeleteRecord(PDO $pdo, string $table, int $id, string $moduleKey): bool
    {
        if ($id <= 0 || !preg_match('/^[a-z_]+$/', $table)) {
            return false;
        }

        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            auditLog($moduleKey, $table, $id, 'delete');
            return true;
        }
        return false;
    }
}


if (!function_exists('saveRecord')) {
    function saveRecord(string $moduleKey, string $redirectUrl, string $required, string $table, callable $work): mixed
    {
        requirePostModuleAccess($moduleKey, $redirectUrl, $required);
        $result = $work();
        if (is_array($result) && isset($result['id'])) {
            auditLog(
                $moduleKey,
                $table,
                (int)$result['id'],
                (string)($result['action'] ?? 'save'),
                $result['data'] ?? null,
                $result['old'] ?? null,
                (int)($_SESSION['user_id'] ?? 0)
            );
        }
        return $result;
    }
}
