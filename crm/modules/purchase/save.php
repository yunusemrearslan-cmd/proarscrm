<?php
/** 
 * Proars CRM - Satın Alım kaydet — tek dağıtıcı (single dispatch)
 * 
 * Tüm action'lar tek if/else yapısı ile tek tek işlenir:
 *   workflow   -> onay / ret kararı (AJAX JSON, sadece XMLHttpRequest)
 *   create / edit -> yeni PO başlığı + satırları oluştur/güncelle
 *   default    -> bilinmeyen action'lar flash mesajı + redirect (blank PO yok)
 */

/** ----------------------------------------------------------- 
 * Yardımcı dosyalar ve başlangıç kontrolleri 
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'mailer.php';
require_once INCLUDES_PATH . 'approval_workflow.php';
require_once INCLUDES_PATH . 'audit.php';
require_once __DIR__ . '/save_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/purchase/index.php');
}

// Dağıtıcının girdileri: form hidden alan olarak gönderir; AJAX çağrıları
// (workflow) aynı adları POST eder. Okunmazsa aşağıdaki if/else hiçbir
// action ile eşleşmez ve PO/satır yazılmadan "bilinmeyen işlem" döner.
$action = strtolower(trim((string)($_POST['action'] ?? $_GET['action'] ?? '')));
$id     = (int)($_POST['id'] ?? $_GET['id'] ?? 0);

$pdo = getDBConnection();

if (!validateCSRFToken()) {
        purchaseFail('Güvenlik doğrulaması başarısız.', 'danger');
        return;
    }

    // --- Exchange rate snapshot for multi‑currency POs ---
    $fromCurrency = strtoupper(trim((string)($_POST['currency'] ?? 'TRY')));
    $secondCurrency = strtoupper(trim((string)($_POST['second_currency'] ?? '')));
    $exchangeRate = 1.0;
    if ($fromCurrency !== 'TRY' && $secondCurrency !== '') {
        $exchangeRate = getExchangeRate($fromCurrency, $secondCurrency);
        if ($exchangeRate === null) {
            $exchangeRate = 1.0; // fallback
        }
    }

    /* ================================================================== */
    /*  1. WORKFLOW — onay / ret kararı (yalnızca AJAX)                   */
    /* ================================================================== */
if ($action === 'workflow') {
    if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) 
        || strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) !== 'xmlhttprequest') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Sadece AJAX istekleri kabul edilir']);
        return;
    }

    $decision = (string)($_POST['decision'] ?? '');
    $note     = trim((string)($_POST['note'] ?? ''));

    if (!in_array($decision, ['approve', 'reject'], true)) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Geçersiz karar']);
        return;
    }

    $poStmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $poStmt->execute([$id]);
    $po = $poStmt->fetch();
    if (!$po) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'PO bulunamadı']);
        return;
    }

    $userId   = (int)($_SESSION['user_id'] ?? 0);
    $userName = trim((string)($_SESSION['full_name'] ?? ($_SESSION['username'] ?? '')));

    $result    = poWorkflowApply($pdo, $po, $userId, $userName, $decision, $note);
    $stage     = $result['stage']     ?? null;
    $completed = (bool)($result['completed'] ?? false);

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success'   => (bool)($result['ok'] ?? false),
        'error'     => $result['error'] ?? null,
        'stage'     => $stage,
        'completed' => $completed,
        'message'   => ($stage === 'approved' && $completed)
            ? 'PO onaylandı ve üzerinden geçildi.'
            : null,
    ]);
    return;
}

/* ================================================================== */ 
/*  2. CREATE / EDIT — başlık + satırlar tek yolda                   */
/* ================================================================== */
if ($action === 'create' || $action === 'edit') {
    $isEdit = ($action === 'edit');

    $poNo              = trim((string)($_POST['po_no'] ?? ''));
    $supplierId        = (int)($_POST['supplier_id'] ?? 0);
    $customerId        = (int)($_POST['customer_id'] ?? 0);
    $orderDate         = trim((string)($_POST['order_date'] ?? date('Y-m-d')));
    $expectedDelivery  = trim((string)($_POST['expected_delivery'] ?? date('Y-m-d', strtotime('+30 days'))));
    $status            = trim((string)($_POST['status'] ?? 'pending'));
    // --- received-status guard: cannot be set directly, use receive.php only ---
    if ($status === 'received') {
        purchaseFail('Teslim alınmış (received) durumu bu formdan kaydedilemez. Lütfen teslim alma sayfasını (receive.php) kullanın.', 'danger');
        return;
    }
    $notes             = trim((string)($_POST['notes'] ?? ''));
    $currency          = trim((string)($_POST['currency'] ?? 'TRY')) ?: 'TRY';
    $approvalThreshold = poApprovalThreshold();
    $deliveryAddress   = trim((string)($_POST['delivery_address'] ?? ''));
    $supplierContact   = trim((string)($_POST['supplier_contact'] ?? ''));
    $supplierPhone     = trim((string)($_POST['supplier_phone'] ?? ''));
    $supplierEmail     = trim((string)($_POST['supplier_email'] ?? ''));

    if (!array_key_exists($status, poStatuses())) {
        purchaseFail('Geçersiz PO durumu.', 'danger');
        return;
    }

    $supplierName = purchaseSupplierName($pdo, $supplierId, $customerId);

    // Satırlar: tek yerde çözümlenir, tek yerde yazılır.
    $parsed = purchaseParseItems($_POST['items'] ?? [], $currency);

    // Formdaki mevcut satır kimliklerini koru. Böylece edit sırasında
    // purchase_order_items.id değişmez; invoice_items.po_item_id bağı kopmaz.
    if ($isEdit) {
        $idsBySort = [];
        $idsByOrder = [];
        foreach (array_values((array)($_POST['items'] ?? [])) as $rawIndex => $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $rawSort = array_key_exists('sort_order', $rawItem) ? (int)$rawItem['sort_order'] : (int)$rawIndex;
            $rawId = (int)($rawItem['item_id'] ?? 0);
            $idsBySort[$rawSort] = $rawId;
            $idsByOrder[(int)$rawIndex] = $rawId;
        }
        $rowIndex = 0;
        foreach ($parsed['rows'] as &$parsedRow) {
            $rowSort = array_key_exists('sort_order', $parsedRow)
                ? (int)$parsedRow['sort_order']
                : (int)$rowIndex;
            $parsedRow['id'] = $idsBySort[$rowSort] ?? ($idsByOrder[$rowIndex] ?? 0);
            $rowIndex++;
        }
        unset($parsedRow);
    }

    // --- edit: hedef PO doğrulaması ---
    if ($isEdit) {
        if ($id <= 0) {
            purchaseFail('PO kimliği gerekiyor.', 'danger');
            return;
        }
        $poStmt = $pdo->prepare('SELECT id, po_no, status FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
        $poStmt->execute([$id]);
        $existing = $poStmt->fetch();
        if (!$existing) {
            purchaseFail('PO bulunamadı.', 'danger');
            return;
        }
        // Teslim alınmış PO düzenlenemez: stok hareketleri (trigger) ve
        // irsaliye/fatura eşleşmesi sonradan tutarsızlaşır.
        if (($existing['status'] ?? '') === 'received') {
            purchaseFail('Teslim alınmış PO düzenlenemez.', 'danger');
            return;
        }
        // PO numarası formdan gelmiyorsa mevcut numara korunur.
        if ($poNo === '') {
            $poNo = (string)$existing['po_no'];
        }
    }

    if ($poNo === '') {
        purchaseFail('PO numarası gereklidir.', 'danger');
        return;
    }

    try {
        $pdo->beginTransaction();

        // Tek alan kaynağı: INSERT ve UPDATE aynı kolon listesini kullanır.
        // Yeni kolon eklenirken yalnızca bu dizi güncellenir.
        $fields = [
            'po_no'              => $poNo,
            'supplier_name'      => $supplierName,
            'supplier_contact'   => $supplierContact,
            'supplier_phone'     => $supplierPhone,
            'supplier_email'     => $supplierEmail,
            'customer_id'        => $customerId > 0 ? $customerId : null,
            'order_date'         => $orderDate,
            'expected_delivery'  => $expectedDelivery,
            'delivery_address'   => $deliveryAddress,
            'status'             => $status,
            'notes'              => $notes,
            'currency'           => $currency,
            'approval_threshold' => $approvalThreshold,
            'total_amount'       => $parsed['total_amount'],
            'total_vat'          => $parsed['total_vat'],
            'grand_total'        => $parsed['grand_total'],
            'exchange_rate'    => $exchangeRate,
        ];
        $fieldNames  = array_keys($fields);
        $fieldValues = array_values($fields);

        if ($isEdit) {
            $assignments = implode(', ', array_map(
                static fn (string $column): string => $column . ' = ?',
                $fieldNames
            ));
            $pdo->prepare("UPDATE purchase_orders SET $assignments, updated_at = CURRENT_TIMESTAMP"
                . " WHERE id = ? AND deleted_at IS NULL")
                ->execute([...$fieldValues, $id]);

            $targetId = $id;
        } else {
            $placeholders = implode(', ', array_fill(0, count($fieldNames), '?'));
            $pdo->prepare("INSERT INTO purchase_orders (" . implode(', ', $fieldNames) . ", created_at, updated_at) "
                . "VALUES (" . $placeholders . ", NOW(), NOW())")
                ->execute($fieldValues);
            $targetId = (int)$pdo->lastInsertId();
        }

        // Satırlar, PO kimliği kesinleştikten SONRA yazılır.
        if ($isEdit) {
            purchaseSyncItems($pdo, $targetId, $parsed['rows']);
        } else {
            purchaseInsertItems($pdo, $targetId, $parsed['rows']);
        }

        $pdo->commit();
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        purchaseFail($e->getMessage(), 'danger');
        return;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('purchase/save.php: PO kaydedilemedi (' . $action . '): ' . $e->getMessage());
        purchaseFail('Satın talep kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
        return;
    }

    poSyncApprovalStatus($pdo, $targetId);

    auditLog('crm.purchase', 'purchase_orders', (int)$targetId, $isEdit ? 'update' : 'create',
        ['po_no' => $parsed['po_no'] ?? '', 'status' => $parsed['status'] ?? ''],
        null,
        (int)($_SESSION['user_id'] ?? 0));

    if (purchaseIsAjax()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'     => true,
            'poId'        => $targetId,
            'itemCount'   => count($parsed['rows']),
            'grand_total' => $parsed['grand_total'],
        ]);
        return;
    }

    setFlashMessage(
        $isEdit
            ? 'Satın talep güncellendi (' . count($parsed['rows']) . ' satır).'
            : 'Yeni satın talebi oluşturuldu (' . count($parsed['rows']) . ' satır).',
        'success'
    );
    redirect(BASE_URL . 'modules/purchase/form.php?id=' . $targetId . '&action=edit');
}

/* ================================================================== */ 
/*  3. BİLINMEYEN / KAPSAM DISI ACTION                               */ 
/* ================================================================== */
else {
    purchaseFail('Bilinmeyen işlem: ' . ($action !== '' ? $action : '(boş)') . '.', 'danger');
    return;
}

/** ----------------------------------------------------------- 
 * Daha fazla yardımcı fonksiyon                                                   
 * ----------------------------------------------------------- */
function purchaseIsAjax(): bool
{
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

function purchaseFail(string $message, string $flashType = 'danger'): void
{
    if (purchaseIsAjax()) {
        purchaseJsonError($message);
        return;
    }
    setFlashMessage($message, $flashType);
    redirect(BASE_URL . 'modules/purchase/index.php');
}

function purchaseJsonError(string $message, int $status = 400): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
}
