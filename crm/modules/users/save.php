<?php
/**
 * Proars CRM - Kullanıcı Kaydetme Handler
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/users/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$pdo = getDBConnection();
require_once INCLUDES_PATH . 'audit.php';
$id = intval($_POST['id'] ?? 0);
$full_name = trim($_POST['full_name'] ?? '');
$username = trim($_POST['username'] ?? '');
$email = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$role = in_array($_POST['role'] ?? '', ['admin', 'manager', 'user'], true) ? $_POST['role'] : 'user';
$is_active = isset($_POST['is_active']) ? 1 : 0;
$departmentId = intval($_POST['department_id'] ?? 0);
$managerId = intval($_POST['manager_id'] ?? 0);
$departmentId = $departmentId > 0 ? $departmentId : null;
$managerId = $managerId > 0 ? $managerId : null;

if (empty($full_name) || empty($username) || empty($email)) {
    setFlashMessage('Tüm zorunlu alanları doldurun.', 'danger');
    redirect(BASE_URL . 'modules/users/form.php' . ($id ? '?id=' . $id : ''));
}

// Benzersizlik kontrolü
$stmt = $pdo->prepare("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?");
$stmt->execute([$username, $email, $id]);
if ($stmt->fetch()) {
    setFlashMessage('Bu kullanıcı adı veya e-posta zaten kullanımda.', 'danger');
    redirect(BASE_URL . 'modules/users/form.php' . ($id ? '?id=' . $id : ''));
}

if ($departmentId !== null) {
    $stmt = $pdo->prepare('SELECT id FROM departments WHERE id = ? AND is_active = 1');
    $stmt->execute([$departmentId]);
    if (!$stmt->fetch()) {
        $departmentId = null;
    }
}

if ($managerId !== null) {
    if ($managerId === $id) {
        $managerId = null;
    } else {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$managerId]);
        if (!$stmt->fetch()) {
            $managerId = null;
        }
    }
}

// Yönetici zincirinde döngü oluşmasını engelle.
if ($id > 0 && $managerId !== null) {
    $seen = [];
    $cur = $managerId;
    while ($cur !== null && $cur > 0 && !isset($seen[$cur])) {
        if ($cur === $id) {
            $managerId = null;
            break;
        }
        $seen[$cur] = true;
        $stmt = $pdo->prepare('SELECT manager_id FROM users WHERE id = ?');
        $stmt->execute([$cur]);
        $next = $stmt->fetchColumn();
        $cur = ($next !== false && $next !== null && (int)$next > 0) ? (int)$next : null;
    }
}

if ($id > 0) {
    // Güncelle
    $stmt = $pdo->prepare('SELECT full_name, username, email, role, is_active, department_id, manager_id FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $before = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if (!empty($password)) {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare("UPDATE users SET full_name = ?, username = ?, email = ?, password = ?, role = ?, is_active = ?, department_id = ?, manager_id = ? WHERE id = ?");
        $stmt->execute([$full_name, $username, $email, $hash, $role, $is_active, $departmentId, $managerId, $id]);
    } else {
        $stmt = $pdo->prepare("UPDATE users SET full_name = ?, username = ?, email = ?, role = ?, is_active = ?, department_id = ?, manager_id = ? WHERE id = ?");
        $stmt->execute([$full_name, $username, $email, $role, $is_active, $departmentId, $managerId, $id]);
    }
    auditLog('crm.users', 'users', $id, 'update', [
        'full_name' => $full_name, 'username' => $username, 'email' => $email, 'role' => $role, 'is_active' => $is_active,
        'department_id' => $departmentId, 'manager_id' => $managerId,
    ], $before);
    if (!empty($password)) {
        auditLog('crm.users', 'users', $id, 'password_reset', ['username' => $username]);
    }
    setFlashMessage('Kullanıcı güncellendi.', 'success');
} else {
    // Yeni ekle
    if (empty($password)) {
        setFlashMessage('Yeni kullanıcı için şifre gereklidir.', 'danger');
        redirect(BASE_URL . 'modules/users/form.php');
    }
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password, role, is_active, department_id, manager_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$full_name, $username, $email, $hash, $role, $is_active, $departmentId, $managerId]);
    auditLog('crm.users', 'users', (int)$pdo->lastInsertId(), 'create', [
        'full_name' => $full_name, 'username' => $username, 'email' => $email, 'role' => $role, 'is_active' => $is_active,
        'department_id' => $departmentId, 'manager_id' => $managerId,
    ]);
    setFlashMessage('Yeni kullanıcı oluşturuldu.', 'success');
}

redirect(BASE_URL . 'modules/users/index.php');
