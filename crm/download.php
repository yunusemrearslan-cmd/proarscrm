<?php
/**
 * Proars CRM - Authenticated file download.
 *
 * Files under uploads/documents, uploads/products and uploads/service_signatures
 * are blocked by .htaccess. This endpoint is the only supported way to read
 * them. Every request needs a logged-in user with the matching module access.
 *
 *   ?type=document&id=...   documents module, or a quote the user can view
 *   ?type=product&id=...    products module
 *   ?type=signature&id=...  IT SM field service module
 *
 * Add &download=1 to force a file download instead of inline display.
 */

require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$type = strtolower(trim((string)($_GET['type'] ?? 'document')));
$id = (int)($_GET['id'] ?? 0);

function downloadFail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $message;
    exit;
}

/**
 * Resolve a stored file name inside an uploads sub-folder.
 * Returns the real path, or false when the name escapes the folder.
 */
function downloadResolveFile(string $folder, string $fileName): string|false
{
    $baseDir = realpath(UPLOADS_PATH . $folder);
    if ($baseDir === false) {
        return false;
    }

    $fileName = basename($fileName);
    if ($fileName === '' || $fileName === '.' || $fileName === '..') {
        return false;
    }

    $filePath = realpath($baseDir . DIRECTORY_SEPARATOR . $fileName);
    if ($filePath === false
        || !str_starts_with($filePath, $baseDir . DIRECTORY_SEPARATOR)
        || !is_file($filePath)) {
        return false;
    }

    return $filePath;
}

if ($id <= 0) {
    downloadFail(404, 'Dosya bulunamadı.');
}

$pdo = getDBConnection();
$folder = '';
$fileName = '';
$contentType = 'application/octet-stream';
$disposition = 'inline';

switch ($type) {
    case 'document':
        $stmt = $pdo->prepare('SELECT id, title, file_name FROM documents WHERE id = ?');
        $stmt->execute([$id]);
        $document = $stmt->fetch();

        if (!$document || empty($document['file_name'])) {
            downloadFail(404, 'Belge bulunamadı.');
        }

        $allowed = canAccessModule('crm.documents', 'view');

        if (!$allowed) {
            // A quote user may read a document attached to a quote they can view.
            $stmt = $pdo->prepare(
                'SELECT 1
                   FROM quote_documents qd
                   JOIN quotes q ON q.id = qd.quote_id
                  WHERE qd.document_id = ? AND q.deleted_at IS NULL
                  LIMIT 1'
            );
            $stmt->execute([$id]);
            $allowed = (bool)$stmt->fetchColumn() && canAccessModule('crm.quotes', 'view');
        }

        if (!$allowed) {
            downloadFail(403, 'Bu belgeye erişim yetkiniz yok.');
        }

        $folder = 'documents';
        $fileName = (string)$document['file_name'];

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mimeMap = [
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls'  => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        $contentType = $mimeMap[$extension] ?? 'application/octet-stream';
        $forceDownload = isset($_GET['download']) && $_GET['download'] === '1';
        $disposition = ($forceDownload || $extension !== 'pdf') ? 'attachment' : 'inline';
        break;

    case 'product':
        if (!canAccessModule('crm.products', 'view')) {
            downloadFail(403, 'Bu görsele erişim yetkiniz yok.');
        }

        $stmt = $pdo->prepare('SELECT image FROM products WHERE id = ?');
        $stmt->execute([$id]);
        $fileName = (string)$stmt->fetchColumn();

        if ($fileName === '') {
            downloadFail(404, 'Görsel bulunamadı.');
        }

        $folder = 'products';
        $contentType = 'image/*';
        break;

    case 'signature':
        if (!canAccessModule('itsm.field', 'view')) {
            downloadFail(403, 'Bu imzaya erişim yetkiniz yok.');
        }

        $stmt = $pdo->prepare('SELECT customer_signature FROM service_forms WHERE id = ?');
        $stmt->execute([$id]);
        $fileName = (string)$stmt->fetchColumn();

        if ($fileName === '') {
            downloadFail(404, 'İmza bulunamadı.');
        }

        $folder = 'service_signatures';
        $contentType = 'image/png';
        break;

    default:
        downloadFail(404, 'Dosya bulunamadı.');
}

if ($type === 'document') {
    $bytes = documentReadBytes($fileName);
    if ($bytes === false) {
        downloadFail(404, 'Dosya sunucuda bulunamadı.');
    }

    $safeName = str_replace(['"', "\r", "\n"], '', basename($fileName));
    session_write_close();

    header('Content-Type: ' . $contentType);
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
    header('Content-Length: ' . strlen($bytes));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');

    echo $bytes;
    exit;
}

$filePath = downloadResolveFile($folder, $fileName);
if ($filePath === false) {
    downloadFail(404, 'Dosya sunucuda bulunamadı.');
}

if ($contentType === 'image/*') {
    $imageInfo = @getimagesize($filePath);
    if ($imageInfo !== false && !empty($imageInfo['mime'])) {
        $contentType = $imageInfo['mime'];
    } else {
        $contentType = 'application/octet-stream';
        $disposition = 'attachment';
    }
}

$safeName = str_replace(['"', "\r", "\n"], '', basename($fileName));

session_write_close();

header('Content-Type: ' . $contentType);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

readfile($filePath);
exit;
