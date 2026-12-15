<?php
/** --------------------------------------------------------------
 *  Proars CRM – QR‑code endpoint for purchase orders
 *  Usage: http://host/crm/modules/purchase/qr_code.php?po_id=123
 *  Returns a PNG image whose content is an absolute URL like:
 *      https://my-crm.example.com/modules/purchase/form.php?id=123
 *  The \"public host\" part can be overridden by the environment variable
 *  PUBLIC_QR_HOST; otherwise the script falls back to the current host.
 *  Token authentication added: base64url 32-byte token required.
 * -------------------------------------------------------------- */

// ---- 1. Basic safety -----------------------------------------------
if (PHP_SAPI !== 'cli') {
    // allow only GET requests
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit('Method not allowed');
    }
}

// ---- 2. Token authorization -----------------------------------------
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

// ---- 3. Resolve PO id ------------------------------------------------
$poId = (int)($_GET['po_id'] ?? 0);
if ($poId <= 0) {
    http_response_code(400);
    exit('Missing or invalid po_id');
}

// ---- 4. Load the PO row ----------------------------------------------
$stmt = $pdo->prepare('SELECT po_no, supplier_name, total_amount, currency, created_at FROM purchase_orders WHERE id = ? LIMIT 1');
$stmt->execute([$poId]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$po) {
    http_response_code(404);
    exit('Purchase order not found');
}

// ---- 4b. Build the absolute URL --------------------------------------
$configHost = getenv('PUBLIC_QR_HOST') ?: $_SERVER['HTTP_HOST'];
$scheme   = $_SERVER['HTTPS'] && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$base     = "$scheme://$configHost";
$qrUrl    = "$base/modules/purchase/form.php?id=$poId";

// ---- 5. Include the phpqrcode library --------------------------------
require_once __DIR__ . '/phpqrcode.php';

// ---- 5b. Generate the QR‑code PNG ------------------------------------
// we want a modest size (300×300 px is enough for a URL of this length)
$qrCode = QRCode::png($qrUrl, '', QR_ECLEVEL_L, 4, 300);   // 4 = module size in pixels

// ---- 6. Make sure the output is identified as PNG --------------------
header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400'); // cache for a day
// optionally add a Content‑Disposition header if you want a filename
// header('Content-Disposition: attachment; filename="po_'.$poId.'_qr.png"');

// finally output the image
imagepng($qrCode);
imagedestroy($qrCode);