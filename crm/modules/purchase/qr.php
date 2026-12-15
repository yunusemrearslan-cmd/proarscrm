<?php
/** --------------------------------------------------------------
 *  Proars CRM – QR‑code endpoint for purchase orders
 *  Usage: http://host/crm/modules/purchase/qr.php?po_id=123
 *  Returns a PNG image whose content is an absolute URL like:
 *      https://my-crm.example.com/modules/purchase/form.php?id=123
 *  The \"public host\" part can be overridden by the environment variable
 *  PUBLIC_QR_HOST; otherwise the script falls back to the current host.
 *  Token authentication added: base64url 32-byte token required.
 * -------------------------------------------------------------- */

// 1. Allow only GET requests
if (PHP_SAPI !== 'cli') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit('Method not allowed');
    }
}

// 2. Resolve PO id
$poId = (int)($_GET['po_id'] ?? 0);
if ($poId <= 0) {
    http_response_code(400);
    exit('Missing or invalid po_id');
}

// 3. Token authorization (base64url 32-byte, revocable)
$tokenBin = base64url_decode($_GET['token'] ?? '');
if ($tokenBin === false || strlen($tokenBin) !== 32) {
    http_response_code(403);
    exit('403 Forbidden: geçersiz token.');
}

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$stmt = $pdo->prepare(
    'SELECT cs.id, cs.user_id, cs.revoked_at, u.is_active'
    . ' FROM calendar_subscriptions cs'
    . ' JOIN users u ON u.id = cs.user_id'
    . ' WHERE cs.token = ? AND cs.revoked_at IS NULL'
    . ' LIMIT 1'
);
$stmt->execute([$tokenBin]);
$sub = $stmt->fetch(PDO::FETCH_ASSOC);

if ($sub === false || !$sub['is_active']) {
    http_response_code(403);
    exit('403 Forbidden: geçersiz token.');
}

// 4. Load the PO row from the database
$stmt = $pdo->prepare('SELECT po_no, supplier_name, total_amount, currency, created_at FROM purchase_orders WHERE id = ? LIMIT 1');
$stmt->execute([$poId]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$po) {
    http_response_code(404);
    exit('Purchase order not found');
}

// 5. Build the absolute URL
$configHost = getenv('PUBLIC_QR_HOST') ?: $_SERVER['HTTP_HOST'];
$scheme   = $_SERVER['HTTPS'] && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$base     = "$scheme://$configHost";
$qrUrl    = "$base/modules/purchase/form.php?id=$poId";

// 6. Include the phpqrcode library & generate PNG
require_once __DIR__ . '/phpqrcode.php';
$qrCode = QRCode::png($qrUrl, '', QR_ECLEVEL_L, 4, 300);   // 300 × 300 px

// 7. Output PNG headers
header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');   // cache for a day
imagepng($qrCode);
imagedestroy($qrCode);