<?php
/**
 * Proars IT SM - AI servis katmanı
 *
 * 1) itsmAiClassifyTicket(): başlık + açıklamadan kategori ve departman önerisi.
 * 2) itsmAiAssistTicket(): bilet geçmişi özeti + Bilgi Bankası çözüm önerileri.
 *
 * Tüm fonksiyonlar hata durumunda istisna fırlatmaz; ['ok' => false, 'error' => ...]
 * döndürür. Ekranlar bu mesajı nazik bir uyarı olarak gösterir.
 */

require_once __DIR__ . '/ai_client.php';
require_once __DIR__ . '/module_helpers.php';

if (!function_exists('itsmAiClassifyTicket')) {

    /**
     * @return array{ok:bool,error?:string,category_id?:?int,category_name?:?string,department?:?string,priority_hint?:?string,confidence?:float,reason?:string}
     */
    function itsmAiClassifyTicket(PDO $pdo, string $subject, string $description, ?int $ticketId = null): array
    {
        $subject = trim($subject);
        $description = trim($description);
        if ($subject === '' && $description === '') {
            return ['ok' => false, 'error' => 'Öneri için önce konu veya açıklama girin.'];
        }

        $categories = $pdo->query("SELECT id, name FROM ticket_categories WHERE is_active = 1 ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
        $departments = itsmDepartments();
        $catList = [];
        foreach ($categories as $c) {
            $catList[] = ['id' => (int)$c['id'], 'name' => $c['name']];
        }
        $deptNames = array_map(static fn($d) => (string)$d['name'], $departments);

        $system = 'Sen bir IT servis masası sınıflandırma asistanısın. Verilen çağrı başlığı ve açıklamasını incele. '
            . 'Yalnızca geçerli JSON döndür: {"category_id": sayı veya null, "department": "listeden birebir isim veya boş", "priority_hint": "low|normal|high|critical", "confidence": 0-1 arası sayı, "reason": "kısa Türkçe gerekçe"}. '
            . 'Kategori listesi: ' . json_encode($catList, JSON_UNESCAPED_UNICODE) . '. '
            . 'Departman listesi: ' . json_encode($deptNames, JSON_UNESCAPED_UNICODE) . '. '
            . 'Listede uygun yoksa category_id null ve department boş metin olsun. Uydurma kategori/departman adı yazma.';

        $user = "Başlık: " . mb_substr($subject, 0, 250) . "\nAçıklama: " . mb_substr($description, 0, 3000);

        $res = itsmAiChat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], 'classify', $ticketId, ['json' => true, 'max_tokens' => 300]);

        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'AI servisine ulaşılamadı.'];
        }

        $data = itsmAiExtractJson((string)$res['content']);
        if ($data === null) {
            return ['ok' => false, 'error' => 'AI yanıtı anlaşılamadı. Lütfen tekrar deneyin.'];
        }

        $categoryId = isset($data['category_id']) && is_numeric($data['category_id']) ? (int)$data['category_id'] : null;
        $categoryName = null;
        if ($categoryId !== null) {
            $match = array_filter($catList, static fn($c) => $c['id'] === $categoryId);
            if ($match) {
                $categoryName = array_values($match)[0]['name'];
            } else {
                $categoryId = null;
            }
        }
        $department = isset($data['department']) ? trim((string)$data['department']) : '';
        if ($department !== '' && itsmDepartments() && !in_array($department, $deptNames, true)) {
            $ci = array_filter($deptNames, static fn($n) => mb_strtolower($n, 'UTF-8') === mb_strtolower($department, 'UTF-8'));
            $department = $ci ? array_values($ci)[0] : '';
        }
        $priorityHint = (string)($data['priority_hint'] ?? '');
        if (!array_key_exists($priorityHint, itsmPriorityLabels())) {
            $priorityHint = '';
        }

        return [
            'ok' => true,
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'department' => $department !== '' ? $department : null,
            'priority_hint' => $priorityHint ?: null,
            'confidence' => isset($data['confidence']) ? max(0, min(1, (float)$data['confidence'])) : null,
            'reason' => isset($data['reason']) ? mb_substr(trim((string)$data['reason']), 0, 400) : '',
        ];
    }

    /**
     * Uzman ekranı için bilet özeti ve KB çözüm önerileri.
     * @return array{ok:bool,error?:string,summary?:string,suggested_resolution?:string,steps?:string[],kb?:array<int,array{id:int,title:string,article_no:string,reason:string}>}
     */
    function itsmAiAssistTicket(PDO $pdo, array $ticket, array $events, ?int $ticketId = null): array
    {
        $ticketId = $ticketId ?? (int)($ticket['id'] ?? 0);
        $textForKb = trim(($ticket['subject'] ?? '') . ' ' . ($ticket['description'] ?? ''));
        $localKb = itsmKbRelatedArticles($pdo, $textForKb, 6);

        $history = [];
        foreach ($events as $ev) {
            $line = '[' . ($ev['created_at'] ?? '') . '] ' . ($ev['type'] ?? '') . (!empty($ev['user_name']) ? ' (' . $ev['user_name'] . ')' : '')
                . ': ' . mb_substr(trim((string)($ev['message'] ?? '')), 0, 400);
            if (!empty($ev['old_value']) || !empty($ev['new_value'])) {
                $line .= ' [' . ($ev['old_value'] ?? '') . ' → ' . ($ev['new_value'] ?? '') . ']';
            }
            $history[] = $line;
        }
        $historyText = mb_substr(implode("\n", array_slice($history, -25)), 0, 4000);

        $kbList = [];
        foreach ($localKb as $a) {
            $kbList[] = ['id' => (int)$a['id'], 'title' => $a['title'], 'summary' => mb_substr((string)($a['summary'] ?? ''), 0, 200)];
        }

        $system = 'Sen deneyimli bir IT destek uzmanına yardım eden asistanısın. Çağrı bilgisi, geçmiş ve Bilgi Bankası adaylarını kullanarak '
            . 'YALNIZCA geçerli JSON döndür: {"summary":"çağrının 2-4 cümlelik Türkçe özeti", "suggested_resolution":"uygulanabilir Türkçe çözüm önerisi", '
            . '"steps":["adım 1","adım 2"], "kb":[{"id": sayı, "reason":"neden ilgili"}]}. '
            . 'kb listesinde yalnızca verilen aday id\'lerini kullan; uygun aday yoksa boş dizi döndür. Emin olmadığın bilgiyi uydurma.';

        $user = "Çağrı No: " . ($ticket['ticket_no'] ?? '') . "\nKonu: " . ($ticket['subject'] ?? '')
            . "\nAçıklama: " . mb_substr((string)($ticket['description'] ?? ''), 0, 2500)
            . "\nDurum: " . ($ticket['status'] ?? '') . " | Öncelik: " . ($ticket['priority'] ?? '')
            . "\nGeçmiş:\n" . ($historyText !== '' ? $historyText : '(kayıt yok)')
            . "\nBilgi Bankası adayları: " . json_encode($kbList, JSON_UNESCAPED_UNICODE);

        $res = itsmAiChat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], 'assist', $ticketId, ['json' => true, 'max_tokens' => 800]);

        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'AI servisine ulaşılamadı.', 'local_kb' => $localKb];
        }

        $data = itsmAiExtractJson((string)$res['content']);
        if ($data === null) {
            return ['ok' => false, 'error' => 'AI yanıtı anlaşılamadı. Lütfen tekrar deneyin.', 'local_kb' => $localKb];
        }

        $kbById = [];
        foreach ($localKb as $a) {
            $kbById[(int)$a['id']] = $a;
        }
        $kbOut = [];
        foreach ((array)($data['kb'] ?? []) as $item) {
            $aid = is_array($item) ? (int)($item['id'] ?? 0) : (int)$item;
            if ($aid > 0 && isset($kbById[$aid]) && !isset($kbOut[$aid])) {
                $kbOut[$aid] = [
                    'id' => $aid,
                    'article_no' => $kbById[$aid]['article_no'],
                    'title' => $kbById[$aid]['title'],
                    'reason' => is_array($item) ? mb_substr(trim((string)($item['reason'] ?? '')), 0, 200) : '',
                ];
            }
        }
        $steps = [];
        foreach ((array)($data['steps'] ?? []) as $s) {
            if (is_string($s) && trim($s) !== '') {
                $steps[] = mb_substr(trim($s), 0, 300);
            }
        }

        return [
            'ok' => true,
            'summary' => mb_substr(trim((string)($data['summary'] ?? '')), 0, 1500),
            'suggested_resolution' => mb_substr(trim((string)($data['suggested_resolution'] ?? '')), 0, 1500),
            'steps' => array_slice($steps, 0, 8),
            'kb' => array_values($kbOut),
            'local_kb' => $localKb,
        ];
    }

    /** KB makalesini bir kayda (ticket/problem/change/cmdb) bağlar. */
    function itsmKbLinkArticle(PDO $pdo, int $articleId, string $entityType, int $entityId, string $linkType = 'related'): bool
    {
        if (!in_array($entityType, ['ticket', 'problem', 'change', 'cmdb'], true)) {
            return false;
        }
        try {
            $pdo->prepare("INSERT INTO kb_links (article_id, entity_type, entity_id, link_type, created_by)
                           VALUES (?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE link_type = VALUES(link_type)")
                ->execute([$articleId, $entityType, $entityId, $linkType, (int)($_SESSION['user_id'] ?? 0) ?: null]);
            if ($entityType === 'ticket') {
                itsmLogEvent($entityId, 'relation', 'Bilgi Bankası makalesi bağlandı.', null, 'KB #' . $articleId);
            }
            return true;
        } catch (Throwable $e) {
            error_log('[itsm-kb-link] ' . $e->getMessage());
            return false;
        }
    }
}
