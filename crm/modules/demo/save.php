<?php
/** -----------------------------------------------------------
 * Proars CRM - Demo Takibi Kaydetme Handler
 * Demo cihazları stoktan çıkarılıp geri döndürülür.
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/demo/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/demo/index.php');
}

$pdo = getDBConnection();

$id = intval($_POST['id'] ?? 0);
$demoDate = trim($_POST['demo_date'] ?? '');
$demoEndDate = trim($_POST['demo_end_date'] ?? '');
$status = $_POST['status'] ?? 'teslim_edildi';
$notes = trim($_POST['notes'] ?? '');
$items = $_POST['items'] ?? [];
$backUrl = BASE_URL . 'modules/demo/form.php' . ($id ? '?id=' . $id : '');

// --- Closed-enum validation for status ---
$demoStatuses = ['teslim_edildi', 'iade_edildi', 'satisa_donustu', 'kayip'];
if (!in_array($status, $demoStatuses, true)) {
    setFlashMessage('Geçersiz demo durumu.', 'danger');
    redirect($backUrl);
}
// ------------------------------------------

if (empty($demoDate) || empty($demoEndDate)) {
    setFlashMessage('Demo tarihi ve demo bitiş tarihi seçilmelidir.', 'danger');
    redirect($backUrl);
}

if ($demoEndDate < $demoDate) {
    setFlashMessage('Demo bitiş tarihi, demo tarihinden önce olamaz.', 'danger');
    redirect($backUrl);
}

// Düzenlemede teklif sabittir; DB'deki mevcut quote_id esas alınır (POST üzerinden değiştirilemez)
if ($id > 0) {
    $stmt = $pdo->prepare("SELECT quote_id FROM demo_tracking WHERE id = ?");
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        setFlashMessage('Demo kaydı bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/demo/index.php');
    }
    $quoteId = (int)$existing['quote_id'];
} else {
    $quoteId = intval($_POST['quote_id'] ?? 0);
    if ($quoteId <= 0) {
        setFlashMessage('Teklif seçilmelidir.', 'danger');
        redirect($backUrl);
    }
    $stmt = $pdo->prepare("SELECT id FROM quotes WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$quoteId]);
    if (!$stmt->fetch()) {
        setFlashMessage('Seçilen teklif bulunamadı.', 'danger');
        redirect($backUrl);
    }
}

// İşaretli kalemleri topla
$selectedItems = [];
foreach ($items as $quoteItemId => $data) {
    if (empty($data['checked'])) {
        continue;
    }
    $quantity = max(1, intval($data['quantity'] ?? 1));
    $serials = [];
    foreach ((array)($data['serials'] ?? []) as $serial) {
        $serial = trim($serial);
        if ($serial !== '') {
            $serials[] = $serial;
        }
    }
    $selectedItems[] = ['quote_item_id' => intval($quoteItemId), 'quantity' => $quantity, 'serials' => $serials];
}

if (empty($selectedItems)) {
    setFlashMessage('En az bir ürün seçilmelidir.', 'danger');
    redirect($backUrl);
}

// Eski demo kaydının stok etkilerini geri al (güncelleme durumunda)
$stockChanged = false;
$stockChangeDetails = [];

if ($id > 0) {
    // Önceki stok değişikliklerini geri al
    $stmtOldItems = $pdo->prepare("SELECT product_id, quantity FROM demo_tracking_items WHERE demo_tracking_id = ?");
    $stmtOldItems->execute([$id]);
    foreach ($stmtOldItems->fetchAll() as $oldItem) {
        $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?")
            ->execute([$oldItem['quantity'], $oldItem['product_id']]);
        $stockChanged = true;
        $stockChangeDetails[] = ['product_id' => $oldItem['product_id'], 'action' => 'return', 'quantity' => $oldItem['quantity']];
    }
    $pdo->prepare("DELETE FROM demo_tracking_items WHERE demo_tracking_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM demo_tracking_item_serials WHERE demo_tracking_item_id IN (SELECT id FROM demo_tracking_items WHERE demo_tracking_id = ?)")->execute([$id]);
}

// Yeni demo kaydını işle
if ($id > 0) {
    $stmt = $pdo->prepare("UPDATE demo_tracking SET demo_date = ?, demo_end_date = ?, status = ?, notes = ? WHERE id = ?");
    $stmt->execute([$demoDate, $demoEndDate, $status, $notes, $id]);
    $demoId = $id;
} else {
    $stmt = $pdo->prepare("INSERT INTO demo_tracking (quote_id, user_id, demo_date, demo_end_date, notes) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$quoteId, $_SESSION['user_id'], $demoDate, $demoEndDate, $notes]);
    $demoId = $pdo->lastInsertId();
}

$stmtItem = $pdo->prepare("SELECT id, product_id, product_name, quantity, quote_quantity_at_save FROM quote_items WHERE id = ? AND quote_id = ?");
$stmtInsert = $pdo->prepare("INSERT INTO demo_tracking_items (demo_tracking_id, quote_item_id, product_id, product_name, quantity, quote_quantity_at_save) VALUES (?, ?, ?, ?, ?, ?)");
$stmtSerial = $pdo->prepare("INSERT INTO demo_tracking_item_serials (demo_tracking_item_id, serial_no) VALUES (?, ?)");

foreach ($selectedItems as $sel) {
    $stmtItem->execute([$sel['quote_item_id'], $quoteId]);
    $quoteItem = $stmtItem->fetch();
    if (!$quoteItem) {
        continue;
    }
    $quantity = min($sel['quantity'], $quoteItem['quantity']);
    $stmtInsert->execute([$demoId, $quoteItem['id'], $quoteItem['product_id'], $quoteItem['product_name'], $quantity, $quoteItem['quantity']]);
    $demoItemId = $pdo->lastInsertId();

    $serials = array_slice($sel['serials'], 0, $quantity);
    foreach ($serials as $serial) {
        $stmtSerial->execute([$demoItemId, $serial]);
    }

    // Stokı azalt: alınan miktar product_stock_quantity'ten
    $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?")
        ->execute([$quantity, $quoteItem['product_id']]);
    $stockChanged = true;
    $stockChangeDetails[] = ['product_id' => $quoteItem['product_id'], 'action' => 'deduct', 'quantity' => $quantity];
}

$pdo->commit();
auditLog('crm.demo', 'demo_tracking', (int)$demoId, $id > 0 ? 'update' : 'create',
    ['status' => $status ?? '', 'quote_id' => $quote_id ?? 0],
    null,
    (int)($_SESSION['user_id'] ?? 0));

setFlashMessage($id > 0 ? 'Demo kaydı güncellendi.' : 'Yeni demo kaydı eklendi.', 'success');
redirect(BASE_URL . 'modules/demo/view.php?id=' . $demoId);