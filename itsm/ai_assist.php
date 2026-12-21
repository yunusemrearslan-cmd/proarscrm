<?php
/**
 * Proars IT SM - AI Asistan Uç Noktası (JSON)
 * POST action=analyze  → ticket_id: bilet özeti + KB önerileri
 * POST action=link_kb  → ticket_id, article_id: KB makalesini çağrıya bağla
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.tickets', 'view');

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Yalnızca POST desteklenir.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!validateCSRFToken(false)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection();
$ticketId = (int)($_POST['ticket_id'] ?? 0);
if ($ticketId <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Geçersiz çağrı.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$stmt = $pdo->prepare("SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name, cat.name AS category_name
                       FROM tickets t JOIN customers c ON c.id = t.customer_id
                       LEFT JOIN ticket_categories cat ON cat.id = t.category_id
                       WHERE t.id = ? AND t.deleted_at IS NULL");
$stmt->execute([$ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) {
    echo json_encode(['ok' => false, 'error' => 'Çağrı bulunamadı.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = $_POST['action'] ?? 'analyze';

if ($action === 'link_kb') {
    $articleId = (int)($_POST['article_id'] ?? 0);
    $valid = $articleId > 0 ? $pdo->prepare("SELECT id FROM kb_articles WHERE id = ? AND status = 'published'") : null;
    if ($valid) {
        $valid->execute([$articleId]);
    }
    if ($valid && $valid->fetchColumn()) {
        $ok = itsmKbLinkArticle($pdo, $articleId, 'ticket', $ticketId, 'applied');
        echo json_encode(['ok' => $ok, 'message' => $ok ? 'Makale çağrıya bağlandı.' : 'Makale bağlanamadı.'], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['ok' => false, 'message' => 'Makale bulunamadı veya yayında değil.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$evStmt = $pdo->prepare("SELECT e.*, u.full_name AS user_name FROM ticket_events e LEFT JOIN users u ON u.id = e.user_id
                         WHERE e.ticket_id = ? ORDER BY e.created_at ASC, e.id ASC");
$evStmt->execute([$ticketId]);
$events = $evStmt->fetchAll();

$result = itsmAiAssistTicket($pdo, $ticket, $events, $ticketId);
// Yerel KB adaylarını her durumda ekle (AI kapalıysa da işe yarar)
if (!empty($result['local_kb'])) {
    $result['local_kb'] = array_map(static function ($a) {
        return [
            'id' => (int)$a['id'],
            'article_no' => $a['article_no'],
            'title' => $a['title'],
            'summary' => mb_substr((string)($a['summary'] ?? ''), 0, 200),
        ];
    }, $result['local_kb']);
} else {
    $result['local_kb'] = [];
}
$result['local_kb'] = array_values($result['local_kb']);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
