<?php
/**
 * Proars CRM - Teklif Revizyon Geçmişi
 *
 * Amaç: teklif düzenlendiğinde önceki halin ezilmemesi. Her kaydetmede
 * teklifin tam anlık görüntüsü (başlık alanları, kalemler, dipnot metinleri,
 * yetkililer, belgeler) `quote_revisions` tablosuna numaralı olarak yazılır.
 *
 * Şema: sql/migrate_002_quote_revisions.sql
 */

/**
 * Revizyon tablosu kullanılabilir mi? (migration çalıştırılmadıysa false)
 * Sonuç istek boyunca önbelleklenir.
 */
function quoteRevisionsAvailable(PDO $pdo): bool
{
    static $available = null;
    if ($available !== null) {
        return $available;
    }

    try {
        $pdo->query("SELECT 1 FROM quote_revisions LIMIT 1");
        $available = true;
    } catch (Throwable $e) {
        $available = false;
        error_log('Revizyon geçmişi kullanılamıyor (sql/migrate_002_quote_revisions.sql çalıştırılmalı): ' . $e->getMessage());
    }

    return $available;
}

/**
 * Teklifin o anki tam halini dizi olarak toplar.
 * Dipnot/doküman/yetkili metinleri de kopyalanır; böylece bu kayıtlar
 * sonradan değişse/silinse bile geçmiş bozulmaz.
 */
function buildQuoteSnapshot(PDO $pdo, int $quoteId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM quotes WHERE id = ?");
    $stmt->execute([$quoteId]);
    $quote = $stmt->fetch();
    if (!$quote) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM quote_items WHERE quote_id = ? ORDER BY sort_order ASC, id ASC");
    $stmt->execute([$quoteId]);
    $items = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT c.* FROM customers c WHERE c.id = ? AND c.deleted_at IS NULL");
    $stmt->execute([$quote['customer_id']]);
    $customer = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare("SELECT f.id, f.title, f.content
                           FROM footnotes f JOIN quote_footnotes qf ON f.id = qf.footnote_id
                           WHERE qf.quote_id = ? ORDER BY f.sort_order ASC, f.id DESC");
    $stmt->execute([$quoteId]);
    $footnotes = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT cc.id, cc.name_surname
                           FROM customer_contacts cc JOIN quote_contacts qc ON cc.id = qc.contact_id
                           WHERE qc.quote_id = ? ORDER BY cc.name_surname ASC");
    $stmt->execute([$quoteId]);
    $contacts = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT d.id, d.title
                           FROM documents d JOIN quote_documents qd ON d.id = qd.document_id
                           WHERE qd.quote_id = ? ORDER BY d.title ASC");
    $stmt->execute([$quoteId]);
    $documents = $stmt->fetchAll();

    return [
        'captured_at' => date('Y-m-d H:i:s'),
        'quote'       => $quote,
        'customer'    => $customer,
        'items'       => $items,
        'footnotes'   => $footnotes,
        'contacts'    => $contacts,
        'documents'   => $documents,
    ];
}

/**
 * Verilen tabloda gerçekten var olan id'leri döndürür.
 * (Snapshot alındıktan sonra silinmiş kayıtlar geri yüklenirken atlanır.)
 */
function filterExistingIds(PDO $pdo, string $table, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (empty($ids)) {
        return [];
    }

    $allowedTables = ['footnotes', 'customer_contacts', 'documents', 'products', 'frontpages'];
    if (!in_array($table, $allowedTables, true)) {
        return [];
    }

    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE id IN ({$in})");
    $stmt->execute($ids);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Seçilen revizyonun snapshot'ını teklife uygular.
 * Geçmiş silinmez: uygulanan hâl yeni bir revizyon olarak eklenir.
 *
 * Durum (status) bilinçli olarak korunur — eski bir revizyona dönmek
 * onaylanmış bir teklifi "beklemede"ye düşürmemeli.
 *
 * @return int|null Yeni revizyon numarası, başarısızsa null
 */
function restoreQuoteRevision(PDO $pdo, int $quoteId, int $revisionNo, ?int $userId = null): ?int
{
    if (!quoteRevisionsAvailable($pdo)) {
        return null;
    }

    $revision = getQuoteRevision($pdo, $quoteId, $revisionNo);
    if (!$revision) {
        return null;
    }

    $data = $revision['data'];
    $quote = $data['quote'] ?? null;
    $items = $data['items'] ?? [];

    // Kalemsiz teklif geçersizdir; müşteri silinmişse geri yükleme yapılamaz.
    if (!$quote || empty($items)) {
        return null;
    }

    $customerId = (int)($quote['customer_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$customerId]);
    if (!(int)$stmt->fetchColumn()) {
        return null;
    }

    $ownTransaction = !$pdo->inTransaction();

    try {
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }

        // Frontpage silinmiş olabilir
        $frontpageId = !empty($quote['frontpage_id']) ? (int)$quote['frontpage_id'] : null;
        if ($frontpageId !== null && empty(filterExistingIds($pdo, 'frontpages', [$frontpageId]))) {
            $frontpageId = null;
        }

        $stmt = $pdo->prepare("UPDATE quotes SET customer_id = ?, frontpage_id = ?, quote_date = ?, validity_date = ?,
                               subtotal = ?, total_discount = ?, total_vat = ?, grand_total = ?, currency = ?,
                               content = ?, notes = ?
                               WHERE id = ?");
        $stmt->execute([
            $customerId,
            $frontpageId,
            $quote['quote_date'] ?? date('Y-m-d'),
            !empty($quote['validity_date']) ? $quote['validity_date'] : null,
            (float)($quote['subtotal'] ?? 0),
            (float)($quote['total_discount'] ?? 0),
            (float)($quote['total_vat'] ?? 0),
            (float)($quote['grand_total'] ?? 0),
            $quote['currency'] ?? 'TRY',
            $quote['content'] ?? '',
            $quote['notes'] ?? '',
            $quoteId,
        ]);

        // Kalemleri snapshot'tan yeniden oluştur
        $pdo->prepare("DELETE FROM quote_items WHERE quote_id = ?")->execute([$quoteId]);

        $productIds = filterExistingIds($pdo, 'products', array_column($items, 'product_id'));
        $insertItem = $pdo->prepare("INSERT INTO quote_items
            (quote_id, product_id, product_name, product_image, product_description, stock_code,
             unit_price, cost_price, quantity, discount_rate, discount_amount, vat_rate,
             line_subtotal, line_vat, line_total, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach (array_values($items) as $index => $it) {
            $productId = !empty($it['product_id']) ? (int)$it['product_id'] : null;
            if ($productId !== null && !in_array($productId, $productIds, true)) {
                $productId = null; // ürün silinmişse kalem korunur, bağlantı düşer
            }

            $insertItem->execute([
                $quoteId,
                $productId,
                $it['product_name'] ?? '',
                $it['product_image'] ?? null,
                $it['product_description'] ?? null,
                $it['stock_code'] ?? null,
                (float)($it['unit_price'] ?? 0),
                isset($it['cost_price']) ? (float)$it['cost_price'] : null,
                (float)($it['quantity'] ?? 1),
                (float)($it['discount_rate'] ?? 0),
                (float)($it['discount_amount'] ?? 0),
                (float)($it['vat_rate'] ?? 0),
                (float)($it['line_subtotal'] ?? 0),
                (float)($it['line_vat'] ?? 0),
                (float)($it['line_total'] ?? 0),
                (int)($it['sort_order'] ?? $index),
            ]);
        }

        // Dipnot / yetkili / belge bağlantılarını snapshot'a göre yenile
        $relations = [
            'quote_footnotes' => ['footnote_id', 'footnotes', array_column($data['footnotes'] ?? [], 'id')],
            'quote_contacts'  => ['contact_id', 'customer_contacts', array_column($data['contacts'] ?? [], 'id')],
            'quote_documents' => ['document_id', 'documents', array_column($data['documents'] ?? [], 'id')],
        ];

        foreach ($relations as $table => [$column, $sourceTable, $ids]) {
            $pdo->prepare("DELETE FROM {$table} WHERE quote_id = ?")->execute([$quoteId]);
            $existing = filterExistingIds($pdo, $sourceTable, $ids);
            if (empty($existing)) {
                continue;
            }
            $stmtRel = $pdo->prepare("INSERT INTO {$table} (quote_id, {$column}) VALUES (?, ?)");
            foreach ($existing as $refId) {
                $stmtRel->execute([$quoteId, $refId]);
            }
        }

        // Uygulanan hâl yeni bir revizyon olarak saklanır (geçmiş korunur)
        $newRevision = createQuoteRevision($pdo, $quoteId, $userId, $revisionNo);
        if ($newRevision === null) {
            throw new RuntimeException('Geri yüklenen hâl yeni revizyon olarak kaydedilemedi.');
        }

        if ($ownTransaction) {
            $pdo->commit();
        }

        return $newRevision;

    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Revizyon geri yüklenemedi: ' . $e->getMessage());
        return null;
    }
}

/**
 * Teklifin o anki halini bir sonraki revizyon numarasıyla kaydeder.
 * @return int|null Oluşan revizyon numarası, kaydedilemediyse null
 */
function createQuoteRevision(PDO $pdo, int $quoteId, ?int $userId = null, ?int $restoredFrom = null): ?int
{
    if (!quoteRevisionsAvailable($pdo)) {
        return null;
    }

    $snapshot = buildQuoteSnapshot($pdo, $quoteId);
    if (!$snapshot) {
        return null;
    }

    // Geri yükleme ile oluşan revizyonlar hangi revizyondan dönüldüğünü taşır
    if ($restoredFrom !== null) {
        $snapshot['restored_from'] = $restoredFrom;
    }

    $stmt = $pdo->prepare("SELECT COALESCE(MAX(revision_no), 0) FROM quote_revisions WHERE quote_id = ?");
    $stmt->execute([$quoteId]);
    $nextNo = ((int)$stmt->fetchColumn()) + 1;

    $quote = $snapshot['quote'];

    $stmt = $pdo->prepare("INSERT INTO quote_revisions
        (quote_id, revision_no, user_id, status, currency, grand_total, item_count, snapshot)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $quoteId,
        $nextNo,
        $userId,
        $quote['status'] ?? null,
        $quote['currency'] ?? null,
        (float)($quote['grand_total'] ?? 0),
        count($snapshot['items']),
        json_encode($snapshot, JSON_UNESCAPED_UNICODE)
    ]);

    // Güncel revizyon numarasını quotes üzerinde tut (kolon yoksa sessizce geç)
    try {
        $pdo->prepare("UPDATE quotes SET revision_no = ? WHERE id = ?")->execute([$nextNo, $quoteId]);
    } catch (Throwable $e) {
        error_log('quotes.revision_no güncellenemedi: ' . $e->getMessage());
    }

    return $nextNo;
}

/**
 * Revizyon geçmişi hiç yoksa, düzenleme öncesi mevcut hali başlangıç
 * revizyonu (Rev. 1) olarak kaydeder. Böylece eski tekliflerin ilk
 * düzenlemesinde de önceki hal korunur.
 */
function ensureQuoteRevisionBaseline(PDO $pdo, int $quoteId, ?int $userId = null): void
{
    if (!quoteRevisionsAvailable($pdo)) {
        return;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM quote_revisions WHERE quote_id = ?");
    $stmt->execute([$quoteId]);
    if ((int)$stmt->fetchColumn() > 0) {
        return;
    }

    createQuoteRevision($pdo, $quoteId, $userId);
}

/**
 * Revizyon listesi (snapshot içeriği hariç, hafif).
 */
function getQuoteRevisions(PDO $pdo, int $quoteId): array
{
    if (!quoteRevisionsAvailable($pdo)) {
        return [];
    }

    $stmt = $pdo->prepare("SELECT qr.id, qr.revision_no, qr.user_id, qr.status, qr.currency,
                                  qr.grand_total, qr.item_count, qr.created_at, u.full_name AS user_name
                           FROM quote_revisions qr
                           LEFT JOIN users u ON qr.user_id = u.id
                           WHERE qr.quote_id = ?
                           ORDER BY qr.revision_no DESC");
    $stmt->execute([$quoteId]);
    return $stmt->fetchAll();
}

/**
 * İki revizyon arasındaki farkları hesaplar.
 * Kalem eşleştirmesi ürün id'sine (yoksa ürün adına) göre yapılır.
 *
 * @return array|null ['left'=>rev, 'right'=>rev, 'header'=>[], 'items'=>[], 'relations'=>[], 'totals'=>[]]
 */
function compareQuoteRevisions(PDO $pdo, int $quoteId, int $revA, int $revB): ?array
{
    $left = getQuoteRevision($pdo, $quoteId, $revA);
    $right = getQuoteRevision($pdo, $quoteId, $revB);
    if (!$left || !$right) {
        return null;
    }

    $lq = $left['data']['quote'] ?? [];
    $rq = $right['data']['quote'] ?? [];
    $lc = $left['data']['customer'] ?? null;
    $rc = $right['data']['customer'] ?? null;

    $money = static fn($v): float => (float)($v ?? 0);
    $text = static fn($v): string => trim((string)($v ?? ''));

    // --- Başlık alanları ---
    $header = [];
    $header[] = [
        'label' => 'Müşteri', 'type' => 'text',
        'left' => $lc ? getCustomerDisplayName($lc) : '-',
        'right' => $rc ? getCustomerDisplayName($rc) : '-',
    ];
    $header[] = ['label' => 'Teklif Tarihi', 'type' => 'date', 'left' => $lq['quote_date'] ?? null, 'right' => $rq['quote_date'] ?? null];
    $header[] = ['label' => 'Geçerlilik Tarihi', 'type' => 'date', 'left' => $lq['validity_date'] ?? null, 'right' => $rq['validity_date'] ?? null];
    $header[] = ['label' => 'Durum', 'type' => 'status', 'left' => $lq['status'] ?? null, 'right' => $rq['status'] ?? null];
    $header[] = ['label' => 'Para Birimi', 'type' => 'text', 'left' => $lq['currency'] ?? 'TRY', 'right' => $rq['currency'] ?? 'TRY'];
    $header[] = ['label' => 'Ara Toplam', 'type' => 'money', 'left' => $money($lq['subtotal'] ?? 0), 'right' => $money($rq['subtotal'] ?? 0)];
    $header[] = ['label' => 'Toplam İskonto', 'type' => 'money', 'left' => $money($lq['total_discount'] ?? 0), 'right' => $money($rq['total_discount'] ?? 0)];
    $header[] = ['label' => 'Toplam KDV', 'type' => 'money', 'left' => $money($lq['total_vat'] ?? 0), 'right' => $money($rq['total_vat'] ?? 0)];
    $header[] = ['label' => 'Genel Toplam', 'type' => 'money', 'left' => $money($lq['grand_total'] ?? 0), 'right' => $money($rq['grand_total'] ?? 0)];
    $header[] = ['label' => 'Notlar', 'type' => 'text', 'left' => $text($lq['notes'] ?? ''), 'right' => $text($rq['notes'] ?? '')];
    $header[] = [
        'label' => 'Önsayfa İçeriği', 'type' => 'longtext',
        'left' => $text($lq['content'] ?? ''), 'right' => $text($rq['content'] ?? ''),
    ];

    foreach ($header as &$row) {
        if (in_array($row['type'], ['money'], true)) {
            $row['changed'] = abs($row['left'] - $row['right']) > 0.004;
        } else {
            $row['changed'] = (string)($row['left'] ?? '') !== (string)($row['right'] ?? '');
        }
    }
    unset($row);

    // --- Kalemler ---
    $keyed = static function (array $items): array {
        $out = [];
        $seen = [];
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $name = trim((string)($it['product_name'] ?? ''));
            $base = $pid > 0 ? 'p' . $pid : 'n:' . mb_strtolower($name, 'UTF-8');
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $out[$base . '#' . $seen[$base]] = $it;
        }
        return $out;
    };

    $leftItems = $keyed($left['data']['items'] ?? []);
    $rightItems = $keyed($right['data']['items'] ?? []);

    $itemFields = [
        'unit_price'   => 'Birim Fiyat',
        'quantity'     => 'Miktar',
        'discount_rate' => 'İskonto %',
        'vat_rate'     => 'KDV %',
        'line_subtotal' => 'Tutar (KDV Hariç)',
        'line_total'   => 'Tutar (KDV Dahil)',
    ];

    $items = [];
    foreach (array_unique(array_merge(array_keys($leftItems), array_keys($rightItems))) as $key) {
        $l = $leftItems[$key] ?? null;
        $r = $rightItems[$key] ?? null;

        $changes = [];
        if ($l && $r) {
            foreach ($itemFields as $field => $label) {
                $a = (float)($l[$field] ?? 0);
                $b = (float)($r[$field] ?? 0);
                if (abs($a - $b) > 0.004) {
                    $changes[$field] = ['label' => $label, 'left' => $a, 'right' => $b];
                }
            }
            if ($l['product_name'] !== $r['product_name']) {
                $changes['product_name'] = ['label' => 'Ürün Adı', 'left' => (string)$l['product_name'], 'right' => (string)$r['product_name']];
            }
        }

        $status = !$l ? 'added' : (!$r ? 'removed' : (empty($changes) ? 'same' : 'changed'));

        $items[] = [
            'key'     => $key,
            'name'    => (string)(($r ?? $l)['product_name'] ?? ''),
            'code'    => (string)(($r ?? $l)['stock_code'] ?? ''),
            'status'  => $status,
            'left'    => $l,
            'right'   => $r,
            'changes' => $changes,
        ];
    }

    // Değişenler önce, aynı kalanlar sonda
    $order = ['changed' => 0, 'added' => 1, 'removed' => 2, 'same' => 3];
    usort($items, static fn($a, $b) => $order[$a['status']] <=> $order[$b['status']]);

    // --- İlişkiler (dipnot / evrak / yetkili) ---
    $relationDiffs = [];
    $relationMap = [
        'footnotes' => ['label' => 'Dipnotlar', 'value' => 'content'],
        'documents' => ['label' => 'Ekli Belgeler', 'value' => 'title'],
        'contacts'  => ['label' => 'Yetkililer', 'value' => 'name_surname'],
    ];
    foreach ($relationMap as $relKey => $meta) {
        $valueField = $meta['value'];
        $l = [];
        foreach (($left['data'][$relKey] ?? []) as $row) {
            $l[] = trim((string)($row[$valueField] ?? ''));
        }
        $r = [];
        foreach (($right['data'][$relKey] ?? []) as $row) {
            $r[] = trim((string)($row[$valueField] ?? ''));
        }
        $relationDiffs[$relKey] = [
            'label'   => $meta['label'],
            'added'   => array_values(array_diff($r, $l)),
            'removed' => array_values(array_diff($l, $r)),
            'changed' => $l != $r,
        ];
    }

    // --- Toplamlar ---
    $lCount = count($leftItems);
    $rCount = count($rightItems);
    $totals = [
        'left'  => [
            'items'     => $lCount,
            'subtotal'  => $money($lq['subtotal'] ?? 0),
            'discount'  => $money($lq['total_discount'] ?? 0),
            'vat'       => $money($lq['total_vat'] ?? 0),
            'grand'     => $money($lq['grand_total'] ?? 0),
            'currency'  => $lq['currency'] ?? 'TRY',
        ],
        'right' => [
            'items'     => $rCount,
            'subtotal'  => $money($rq['subtotal'] ?? 0),
            'discount'  => $money($rq['total_discount'] ?? 0),
            'vat'       => $money($rq['total_vat'] ?? 0),
            'grand'     => $money($rq['grand_total'] ?? 0),
            'currency'  => $rq['currency'] ?? 'TRY',
        ],
    ];
    $totals['delta'] = [
        'items'    => $rCount - $lCount,
        'subtotal' => $totals['right']['subtotal'] - $totals['left']['subtotal'],
        'discount' => $totals['right']['discount'] - $totals['left']['discount'],
        'vat'      => $totals['right']['vat'] - $totals['left']['vat'],
        'grand'    => $totals['right']['grand'] - $totals['left']['grand'],
    ];

    return [
        'left'      => $left,
        'right'     => $right,
        'header'    => $header,
        'items'     => $items,
        'relations' => $relationDiffs,
        'totals'    => $totals,
    ];
}

/**
 * Tek bir revizyonu snapshot içeriğiyle getirir.
 */
function getQuoteRevision(PDO $pdo, int $quoteId, int $revisionNo): ?array
{
    if (!quoteRevisionsAvailable($pdo)) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT qr.*, u.full_name AS user_name
                           FROM quote_revisions qr
                           LEFT JOIN users u ON qr.user_id = u.id
                           WHERE qr.quote_id = ? AND qr.revision_no = ?");
    $stmt->execute([$quoteId, $revisionNo]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $row['data'] = json_decode($row['snapshot'], true) ?: [];
    unset($row['snapshot']);
    return $row;
}
