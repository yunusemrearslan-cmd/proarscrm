<?php
/**
 * Proars IT SM - Çekirdek ITIL modülleri için ortak yardımcılar
 * Sorun (Problem), Değişiklik (Change), CMDB ve Bilgi Bankası etiket/numaraları.
 */

if (!function_exists('itsmTicketTypeLabels')) {

    function itsmTicketTypeLabels(): array
    {
        return ['incident' => 'Olay (Incident)', 'service_request' => 'Hizmet Talebi'];
    }

    function itsmProblemStatuses(): array
    {
        return [
            'open' => 'Açık',
            'investigating' => 'İnceleniyor',
            'known_error' => 'Bilinen Hata',
            'resolved' => 'Çözüldü',
            'closed' => 'Kapatıldı',
        ];
    }

    function itsmProblemBadges(): array
    {
        return ['open' => 'primary', 'investigating' => 'warning', 'known_error' => 'danger', 'resolved' => 'success', 'closed' => 'dark'];
    }

    function itsmChangeStatuses(): array
    {
        return [
            'draft' => 'Taslak',
            'assessment' => 'Değerlendirme',
            'approval' => 'Onay Bekliyor',
            'implementing' => 'Uygulanıyor',
            'review' => 'Gözden Geçirme',
            'done' => 'Tamamlandı',
            'cancelled' => 'İptal',
        ];
    }

    function itsmChangeBadges(): array
    {
        return ['draft' => 'secondary', 'assessment' => 'info', 'approval' => 'warning', 'implementing' => 'primary', 'review' => 'info', 'done' => 'success', 'cancelled' => 'danger'];
    }

    function itsmChangeTypes(): array
    {
        return ['standard' => 'Standart', 'normal' => 'Normal', 'emergency' => 'Acil'];
    }

    function itsmRiskLabels(): array
    {
        return ['low' => 'Düşük', 'medium' => 'Orta', 'high' => 'Yüksek'];
    }

    function itsmCiTypes(): array
    {
        return [
            'server' => 'Sunucu',
            'network' => 'Ağ Cihazı',
            'workstation' => 'Bilgisayar / Uç Nokta',
            'printer' => 'Yazıcı / Tarayıcı',
            'application' => 'Uygulama',
            'service' => 'Hizmet',
            'database' => 'Veritabanı',
            'other' => 'Diğer',
        ];
    }

    function itsmCiStatuses(): array
    {
        return ['in_use' => 'Kullanımda', 'in_stock' => 'Stokta', 'maintenance' => 'Bakımda', 'retired' => 'Kullanım Dışı', 'planned' => 'Planlandı'];
    }

    function itsmCiEnvironments(): array
    {
        return ['production' => 'Canlı (Prod)', 'test' => 'Test', 'development' => 'Geliştirme'];
    }

    function itsmCiCriticalityBadges(): array
    {
        return ['low' => 'secondary', 'medium' => 'info', 'high' => 'warning', 'critical' => 'danger'];
    }

    function itsmKbStatuses(): array
    {
        return ['draft' => 'Taslak', 'review' => 'İncelemede', 'published' => 'Yayında', 'archived' => 'Arşiv'];
    }

    function itsmKbBadges(): array
    {
        return ['draft' => 'secondary', 'review' => 'warning', 'published' => 'success', 'archived' => 'dark'];
    }

    function itsmKbScopes(): array
    {
        return ['general' => 'Genel', 'ticket' => 'Çağrı', 'incident' => 'Olay', 'problem' => 'Sorun', 'change' => 'Değişiklik', 'cmdb' => 'CMDB'];
    }

    /** Sıradaki modül numarası: PRB-2026-00001, CHG-..., CI-..., KB-... */
    function itsmNextModuleNo(string $table, string $prefix): string
    {
        $columns = [
            'problems' => 'problem_no',
            'changes' => 'change_no',
            'cmdb_items' => 'ci_no',
            'kb_articles' => 'article_no',
        ];
        if (!isset($columns[$table])) {
            throw new InvalidArgumentException('Unsupported IT SM module table.');
        }
        $col = $columns[$table];
        $pdo = getDBConnection();
        $full = $prefix . '-' . date('Y') . '-';
        $stmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(`$col`, '-', -1) AS UNSIGNED)) FROM `$table` WHERE `$col` LIKE ?");
        $stmt->execute([$full . '%']);
        $next = ((int)$stmt->fetchColumn()) + 1;
        return $full . str_pad((string)$next, $prefix === 'KB' ? 4 : 5, '0', STR_PAD_LEFT);
    }

    /** Modül kaydını çağrı zaman çizelgesine bağlar ve olay yazar. */
    function itsmDeriveFromTicket(int $ticketId, string $module, int $recordId, string $recordNo, string $label): void
    {
        try {
            $pdo = getDBConnection();
            if ($module === 'problem') {
                $pdo->prepare("INSERT IGNORE INTO problem_tickets (problem_id, ticket_id, link_type) VALUES (?, ?, 'source')")->execute([$recordId, $ticketId]);
                $pdo->prepare("UPDATE tickets SET problem_id = COALESCE(problem_id, ?) WHERE id = ?")->execute([$recordId, $ticketId]);
            } elseif ($module === 'change') {
                $pdo->prepare("UPDATE tickets SET change_id = COALESCE(change_id, ?) WHERE id = ?")->execute([$recordId, $ticketId]);
            }
            itsmLogEvent($ticketId, 'relation', $label . ' oluşturuldu: ' . $recordNo, null, $recordNo);
        } catch (Throwable $e) {
            error_log('[itsm-derive] ' . $e->getMessage());
        }
    }

    /** İlişkili kayıtları (problem / change) çağrı üzerinden getirir. */
    function itsmTicketRelations(PDO $pdo, int $ticketId): array
    {
        $out = ['problems' => [], 'changes' => [], 'kb' => [], 'cmdb' => null];
        try {
            $st = $pdo->prepare("SELECT p.id, p.problem_no, p.title, p.status, p.is_known_error
                                 FROM problems p
                                 JOIN problem_tickets pt ON pt.problem_id = p.id
                                 WHERE pt.ticket_id = ?
                                 UNION
                                 SELECT p.id, p.problem_no, p.title, p.status, p.is_known_error
                                 FROM problems p
                                 JOIN tickets t ON t.problem_id = p.id
                                 WHERE t.id = ?");
            $st->execute([$ticketId, $ticketId]);
            $out['problems'] = $st->fetchAll(PDO::FETCH_ASSOC);

            $st = $pdo->prepare("SELECT c.id, c.change_no, c.title, c.status, c.change_type
                                 FROM changes c
                                 JOIN tickets t ON t.id = ?
                                 WHERE c.id = t.change_id OR c.ticket_id = t.id
                                 ORDER BY c.id DESC");
            $st->execute([$ticketId]);
            $out['changes'] = $st->fetchAll(PDO::FETCH_ASSOC);

            $st = $pdo->prepare("SELECT a.id, a.article_no, a.title, l.link_type
                                 FROM kb_links l JOIN kb_articles a ON a.id = l.article_id
                                 WHERE l.entity_type = 'ticket' AND l.entity_id = ?
                                 ORDER BY a.title");
            $st->execute([$ticketId]);
            $out['kb'] = $st->fetchAll(PDO::FETCH_ASSOC);

            $st = $pdo->prepare("SELECT ci.id, ci.ci_no, ci.name, ci.ci_type
                                 FROM tickets t JOIN cmdb_items ci ON ci.id = t.cmdb_item_id
                                 WHERE t.id = ?");
            $st->execute([$ticketId]);
            $out['cmdb'] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            error_log('[itsm-relations] ' . $e->getMessage());
        }
        return $out;
    }

    /** Departman listesi (users.department_id → departments). */
    function itsmDepartments(): array
    {
        try {
            return getDBConnection()->query("SELECT id, name FROM departments ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Yerel anahtar kelime eşleşmesiyle ilgili KB makalelerini bulur (AI yoksa da çalışır). */
    function itsmKbRelatedArticles(PDO $pdo, string $text, int $limit = 5): array
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        if ($text === '') {
            return [];
        }
        try {
            $rows = $pdo->query("SELECT id, article_no, title, summary, content, category, tags
                                 FROM kb_articles WHERE status = 'published' ORDER BY updated_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        $words = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $text), static fn($w) => mb_strlen($w, 'UTF-8') >= 4)));
        if (!$words) {
            return [];
        }
        $scored = [];
        foreach ($rows as $r) {
            $hay = mb_strtolower(($r['title'] ?? '') . ' ' . ($r['summary'] ?? '') . ' ' . ($r['tags'] ?? '') . ' ' . ($r['category'] ?? '') . ' ' . mb_substr((string)($r['content'] ?? ''), 0, 1500), 'UTF-8');
            $score = 0;
            foreach ($words as $w) {
                if (mb_strpos($hay, $w) !== false) {
                    $score += (mb_strpos(mb_strtolower(($r['title'] ?? '') . ' ' . ($r['tags'] ?? ''), 'UTF-8'), $w) !== false) ? 3 : 1;
                }
            }
            if ($score > 0) {
                $r['score'] = $score;
                $scored[] = $r;
            }
        }
        usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($scored, 0, $limit);
    }
}
