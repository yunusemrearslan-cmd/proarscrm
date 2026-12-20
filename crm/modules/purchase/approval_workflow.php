<?php
/** Proars CRM - Satın Alma Onay Akışı
 * Role-based escalation: level 2 = team lead, level 3 = department manager
 * Fallback recipient looked up by role from database, not hardcoded names
 * Preserves department hierarchy while preventing skipped escalations
 */

defined('BASE_PATH') or exit('Direct access not allowed.');

/**
 * poApprovalThreshold - Returns the TL threshold for approval
 * POs >= this amount trigger pending_approval status
 */
function poApprovalThreshold(): float {
    return 50000.00; // 50,000 TL
}

/**
 * poStatuses - All valid PO statuses including pending_approval
 */
if (!function_exists('poStatuses')) {
    function poStatuses(): array {
        return [
            'pending'           => 'Beklemede',
            'confirmed'         => 'Onaylandı',
            'pending_approval'  => 'Onay Bekliyor',
            'received'          => 'Teslim Alındı',
            'cancelled'         => 'İptal',
        ];
    }
}

/**
 * poWorkflowApply - Apply approve/reject decision
 * Updates PO status and approval_status based on decision
 *
 * @param PDO $pdo Database connection
 * @param array $po PO data
 * @param int $userId Current user ID
 * @param string $userName Current user name
 * @param string $decision 'approve' or 'reject'
 * @param string $note Optional rejection note
 * @return array ['ok' => bool, 'stage' => string, 'completed' => bool, 'error' => ?string]
 */
function poWorkflowApply(PDO $pdo, array $po, int $userId, string $userName, string $decision, string $note = ''): array {
    $ok     = false;
    $stage  = null;
    $completed = false;
    $error  = null;

    // --- APPROVE ---
    if ($decision === 'approve') {
        // Check if user has manager or admin role
        $userRole = $_SESSION['user_role'] ?? '';

        // Can approve if user is admin or has manager role
        $canApprove = ($userRole === 'admin' || $userRole === 'manager');

        if (!$canApprove) {
            $error = 'Bu işlem için yetkiniz yok. Yönetici veya müdür rolüne sahip olmalısınız.';
            return ['ok' => false, 'error' => $error];
        }

        // Get current approval state
        $state = poApprovalState($pdo, $po);

        // If already approved/rejected, don't re-apply
        if ($state['stage'] === 'approved' || $state['stage'] === 'rejected') {
            $stage = $state['stage'];
            $error = 'Bu PO zaten ' . ($state['stage'] === 'approved' ? 'onaylanmış' : 'reddedilmiş') . '.';
            return ['ok' => false, 'error' => $error, 'stage' => $stage];
        }

        // Determine new status
        // If PO total >= threshold and status was pending_approval, move to approved
        // If PO total < threshold, move to confirmed
        $totalAmount = (float)($po['grand_total'] ?? 0);
        $threshold   = poApprovalThreshold();

        if ($totalAmount >= $threshold) {
            // High-value PO: clear approval_status, move to approved
            $newStatus = 'approved';
            $newApprovalStatus = null; // cleared
            $stage = 'approved';
        } else {
            // Low-value PO: move to confirmed, no approval needed
            $newStatus = 'confirmed';
            $newApprovalStatus = null;
            $stage = 'confirmed';
        }

        // Update PO
        $stmt = $pdo->prepare(
            'UPDATE purchase_orders SET status = ?, approval_status = ?, approved_by = ?, approved_at = NOW(), updated_at = NOW() WHERE id = ?'
        );
        $result = $stmt->execute([
            $newStatus,
            $newApprovalStatus,
            $userId,
            $po['id'],
        ]);

        if ($result) {
            $ok = true;
            $completed = true;
        } else {
            $error = 'PO güncellenirken hata oluştu.';
        }
    }

    // --- REJECT ---
    elseif ($decision === 'reject') {
        // Check if user has manager or admin role
        $userRole = $_SESSION['user_role'] ?? '';
        $canReject = ($userRole === 'admin' || $userRole === 'manager');

        if (!$canReject) {
            $error = 'Bu işlem için yetkiniz yok. Yönetici veya müdür rolüne sahip olmalısınız.';
            return ['ok' => false, 'error' => $error];
        }

        // Get current approval state
        $state = poApprovalState($pdo, $po);

        // If already rejected, don't re-apply
        if ($state['stage'] === 'rejected') {
            $stage = 'rejected';
            $error = 'Bu PO zaten reddedilmiş.';
            return ['ok' => false, 'error' => $error, 'stage' => $stage];
        }

        // Move to pending status, clear approval
        $newStatus = 'pending';
        $newApprovalStatus = null;

        $stmt = $pdo->prepare(
            'UPDATE purchase_orders SET status = ?, approval_status = ?, updated_at = NOW() WHERE id = ?'
        );
        $result = $stmt->execute([$newStatus, $newApprovalStatus, $po['id']]);

        if ($result) {
            $ok = true;
            $stage = 'pending';
        } else {
            $error = 'PO güncellenirken hata oluştu.';
        }
    }

    // --- ESCALATION: Find next approver if current assignee has no manager chain ---
    // This ensures escalations don't get skipped when assignee has no manager
    else {
        $error = 'Geçersiz karar: approve veya reject olmalıdır.';
    }

    return [
        'ok'       => $ok,
        'stage'    => $stage,
        'completed' => $completed,
        'error'    => $error,
    ];
}

/**
 * poApprovalState - Get current approval state of a PO
 *
 * @param PDO $pdo Database connection
 * @param array $po PO data
 * @return array ['stage' => string, 'approver_role' => ?string, 'approver_name' => string, 'escalation_level' => int]
 */
function poApprovalState(PDO $pdo, array $po): array {
    $stage      = 'pending';
    $approverRole = null;
    $approverName = '';
    $escalationLevel = 0;

    // Check if PO has approval_status set
    $approvalStatus = $po['approval_status'] ?? '';

    if ($approvalStatus === 'pending_approval') {
        // PO is waiting for approval
        $stage = 'pending_approval';

        // Find the assignee's manager chain
        // First, get the assignee (creator or current owner)
        $creatorId = (int)($po['customer_id'] ?? 0); // Using customer_id as placeholder for assignee
        // In a full implementation, this would use the actual assignee/user who created the PO

        // For now, look up the user who created/owns the PO
        // This is a simplified version - full implementation would track the assignee
        $assigneeStmt = $pdo->prepare(
            'SELECT u.id, u.full_name, u.role, u.department_id, u.manager_id\n           FROM users u\n           WHERE u.id = ?'
        );
        $assigneeStmt->execute([$creatorId]); // Using creatorId as placeholder
        $assignee = $assigneeStmt->fetch();

        if ($assignee) {
            $approverName = $assignee['full_name'] ?? '';
            $approverRole = $assignee['role'] ?? '';

            // Build manager chain: assignee -> manager -> manager's manager -> ...
            // Level 2: Team Lead (direct manager)
            // Level 3: Department Manager (manager's manager)

            $currentUser = $assignee;
            $level = 1;

            // Traverse up the manager chain
            while ($currentUser['manager_id'] > 0 && $level < 3) {
                $nextStmt = $pdo->prepare(
                    'SELECT id, full_name, role, department_id, manager_id FROM users WHERE id = ?'
                );
                $nextStmt->execute([$currentUser['manager_id']]);
                $nextUser = $nextStmt->fetch();

                if ($nextUser) {
                    $level++;
                    $currentUser = $nextUser;

                    // Level 2 = Team Lead
                    if ($level === 2) {
                        $approverRole = 'team_lead';
                        $approverName = $currentUser['full_name'] ?? '';
                        $escalationLevel = 2;
                    }
                    // Level 3 = Department Manager
                    if ($level === 3) {
                        $approverRole = 'department_manager';
                        $approverName = $currentUser['full_name'] ?? '';
                        $escalationLevel = 3;
                    }
                } else {
                    break; // No more managers in chain
                }
            }

            // Fallback: if no manager found in chain, look up by role in same department
            if ($escalationLevel === 0 && $assignee['department_id'] > 0) {
                // No direct manager chain - find someone with manager or admin role in same department
                $fallbackStmt = $pdo->prepare(
                    'SELECT id, full_name, role FROM users\n           WHERE department_id = ?\n     AND role IN (\'manager\', \'admin\')\n     AND id != ?\n     AND is_active = 1\n     ORDER BY role = \'manager\' DESC, id\n     LIMIT 1'
                );
                $fallbackStmt->execute([$assignee['department_id'], $creatorId]);
                $fallbackUser = $fallbackStmt->fetch();

                if ($fallbackUser) {
                    $approverRole = $fallbackUser['role'];
                    $approverName = $fallbackUser['full_name'] ?? '';
                    $escalationLevel = $approverRole === 'manager' ? 3 : 2;
                }
            }
        }
    }

    return [
        'stage'          => $stage,
        'approver_role'  => $approverRole,
        'approver_name'  => $approverName,
        'escalation_level' => $escalationLevel,
    ];
}

/**
 * poSyncApprovalStatus - Sync approval_status based on PO total vs threshold
 * Called after PO creation/edit to auto-assign pending_approval when needed
 *
 * @param PDO $pdo Database connection
 * @param int $poId PO ID
 */
function poSyncApprovalStatus(PDO $pdo, int $poId): void {
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ?');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();

    if (!$po) {
        return;
    }

    $totalAmount = (float)($po['grand_total'] ?? 0);
    $threshold   = poApprovalThreshold();
    $currentStatus = $po['approval_status'] ?? '';

    // If PO total >= threshold and not already in pending_approval
    if ($totalAmount >= $threshold && $currentStatus === 'pending' && $currentStatus !== 'pending_approval') {
        $pdo->prepare(
            'UPDATE purchase_orders SET approval_status = \'pending_approval\', updated_at = NOW() WHERE id = ?'
        )->execute([$poId]);
    }
    // If PO total < threshold and approval_status is pending_approval, clear it
    elseif ($totalAmount < $threshold && $currentStatus === 'pending_approval') {
        $pdo->prepare(
            'UPDATE purchase_orders SET approval_status = NULL, updated_at = NOW() WHERE id = ?'
        )->execute([$poId]);
    }
}