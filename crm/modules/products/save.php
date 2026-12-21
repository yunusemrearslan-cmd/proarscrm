<?php
/** -----------------------------------------------------------
 * Proars CRM - Ürün Kaydetme Handler
 * Stok miktarı değiştiğinde stock_movements kaydı oluşturur
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'mailer.php';
require_once INCLUDES_PATH . 'audit.php';

$canEditCost = canViewCosts();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/products/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/products/index.php');
}

$pdo = getDBConnection();
$id = intval($_POST['id'] ?? 0);

$stock_code = trim($_POST['stock_code'] ?? '');
$name = trim($_POST['name'] ?? '');
$description = trim($_POST['description'] ?? '');
$unit_price = floatval($_POST['unit_price'] ?? 0);
$cost_price = $canEditCost ? floatval($_POST['cost_price'] ?? 0) : 0;
$currency = $_POST['currency'] ?? 'TRY';
$vat_rate_id = !empty($_POST['vat_rate_id']) ? intval($_POST['vat_rate_id']) : null;
$stock_quantity = intval($_POST['stock_quantity'] ?? 0);

if (empty($stock_code) || empty($name)) {
    setFlashMessage('Stok kodu ve ürün adı gereklidir.', 'danger');
    redirect(BASE_URL . 'modules/products/form.php' . ($id ? '?id=' . $id : ''));
}

// Stok kodu benzersizlik
$stmt = $pdo->prepare("SELECT id FROM products WHERE stock_code = ? AND id != ?");
$stmt->execute([$stock_code, $id]);
if ($stmt->fetch()) {
    setFlashMessage('Bu stok kodu zaten kullanımda.', 'danger');
    redirect(BASE_URL . 'modules/products/form.php' . ($id ? '?id=' . $id : ''));
}

// Resim yükleme
$image = null;
if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $image = uploadFile($_FILES['image'], 'products');
}

// Önceki stok miktarını ve kullanıcının identity'sini al (güncelleme durumunda)
$oldStock = 0;
$oldCostPrice = 0.0;
$userId = $_SESSION['user_id'] ?? 0;
if ($id > 0) {
    $prev = $pdo->prepare('SELECT stock_quantity, cost_price FROM products WHERE id = ?');
    $prev->execute([$id]);
    $oldRow = $prev->fetch();
    if ($oldRow) {
        $oldStock = (int)$oldRow['stock_quantity'];
        $oldCostPrice = (float)($oldRow['cost_price'] ?? 0);
    }
}

$isUpdate = $id > 0;

try {
    $pdo->beginTransaction();

// Ürün kaydet (yeni veya güncelle)
if ($id > 0) {
    $sql = "UPDATE products SET stock_code = ?, name = ?, description = ?, unit_price = ?";
    $params = [$stock_code, $name, $description, $unit_price];

    // Users who cannot see costs must not overwrite the stored cost value.
    if ($canEditCost) {
        $sql .= ", cost_price = ?";
        $params[] = $cost_price;
    }

    $sql .= ", currency = ?, vat_rate_id = ?, stock_quantity = ?";
    $params[] = $currency;
    $params[] = $vat_rate_id;
    $params[] = $stock_quantity;

    if ($image) {
        // Eski resmi sil
        $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if ($old && $old['image']) deleteUploadedFile($old['image'], 'products');

        $sql .= ", image = ?";
        $params[] = $image;
    }

    $sql .= " WHERE id = ?";
    $params[] = $id;

    $stmt = $pdo->prepare($sql);
    $result = $stmt->execute($params);

    // Stok hareketi kaydı: miktar değişirse adjustment oluştur
    if ($result && $oldStock !== $stock_quantity && $userId > 0) {
        $movementQty = $stock_quantity - $oldStock;
        if ($movementQty !== 0) {
            $movementType = 'adjustment';
            $unitCost = $canEditCost ? $cost_price : $oldCostPrice;
            $totalCost = $movementQty * $unitCost;

            $movementStmt = $pdo->prepare(
                "INSERT INTO stock_movements
                (movement_type, reference_type, reference_id, product_id, stock_code, product_name,
                 quantity, unit_cost, total_cost, currency, reason, notes)
                VALUES (?, 'adjustment', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $movementStmt->execute([
                $movementType,
                $id,
                $id,
                $stock_code,
                $name,  // product_name will be fetched below or we can use the name from the form
                abs($movementQty),
                $unitCost,
                $totalCost,
                $currency,
                'Manuel stok düzeltmesi',
                'Product ID: ' . $id . ' - Güncelleyen: Kullanıcı ID ' . $userId
            ]);
        }
    }
} else {
    $stmt = $pdo->prepare(
        "INSERT INTO products (stock_code, name, description, image, unit_price, cost_price, currency, vat_rate_id, stock_quantity)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$stock_code, $name, $description, $image, $unit_price, $cost_price, $currency, $vat_rate_id, $stock_quantity]);
    $id = (int)$pdo->lastInsertId();
}

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Ürün kaydetme hatası: ' . $e->getMessage());
    setFlashMessage('Ürün kaydedilirken bir hata oluştu.', 'danger');
    redirect(BASE_URL . 'modules/products/form.php' . ($id ? '?id=' . $id : ''));
}

auditLog('crm.products', 'products', (int)$id, $isUpdate ? 'update' : 'create',
    ['stock_code' => $stock_code, 'name' => $name, 'unit_price' => $unit_price, 'currency' => $currency],
    null,
    (int)($_SESSION['user_id'] ?? 0));

setFlashMessage($isUpdate ? 'Ürün güncellendi.' : 'Yeni ürün eklendi.', 'success');

// Stoklaraffected ürünlerin listesini gösterelim (isteğe bağlı preview)
redirect(BASE_URL . 'modules/products/index.php');
