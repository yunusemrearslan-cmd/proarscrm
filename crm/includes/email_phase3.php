<?php
/**
 * Proars CRM - E-posta 3. faz yardımcıları
 * Tarih biçimi, liste satırı üretimi (sonsuz kaydırma ile paylaşılır),
 * hızlı işlemler ve klasör etiketi.
 */
require_once __DIR__ . '/email_phase2.php';

/** Liste/okuma bölmesi için tutarlı tarih: Bugün 14:23, Dün 09:12, 12.12.2026 */
function emailFormatListDate(?string $when): string
{
    if ($when === null || trim($when) === '') return '—';
    $ts = strtotime($when);
    if ($ts === false) return (string)$when;
    $day = date('Y-m-d', $ts);
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    if ($day === $today) return 'Bugün ' . date('H:i', $ts);
    if ($day === $yesterday) return 'Dün ' . date('H:i', $ts);
    return date('d.m.Y', $ts);
}

/** Klasör etiketi (arama tüm postada ise sonuçlarda gösterilir). */
function emailFolderLabelForRow(string $folder, string $customFolder = ''): string
{
    if ($customFolder !== '') return $customFolder;
    $labels = [
        'inbox' => 'Gelen Kutusu',
        'sent' => 'Gönderilen',
        'drafts' => 'Taslaklar',
        'trash' => 'Çöp Kutusu',
    ];
    return $labels[$folder] ?? $folder;
}

/**
 * Tek mail satırı HTML'i. $showFolder=true ise (tüm posta araması) klasör etiketi eklenir.
 * Satır üzerinde hızlı işlemler: yıldız, okundu/okunmadı, taşı, sil.
 */
function emailRenderMessageRow(array $row, bool $isChild, int $threadCount, int $threadId, array $linkCounts, string $messageFolder, bool $showFolder = false): string
{
    $isDraft = $row['folder'] === 'drafts';
    $isSent = $row['folder'] === 'sent';
    $isUnread = $row['folder'] === 'inbox' && !(int)$row['is_read'];
    $when = $row['received_at'] ?: ($row['sent_at'] ?: $row['created_at']);
    if ($isSent || $isDraft) {
        $otherParty = 'Kime: ' . ((string)$row['to_emails'] ?: '—');
    } else {
        $otherParty = (string)$row['from_name'] ?: (string)$row['from_email'];
    }
    $linkCount = $linkCounts[(int)$row['id']] ?? 0;
    $openUrl = $isDraft ? BASE_URL . 'modules/email/compose.php?draft=' . (int)$row['id'] : '';
    $id = (int)$row['id'];
    $subject = (string)($row['subject'] ?: '(konu yok)');
    $starred = (int)$row['is_starred'] === 1;
    $folderBadge = $showFolder ? emailFolderLabelForRow((string)$row['folder'], (string)($row['custom_folder'] ?? '')) : '';

    $h = '';
    $h .= '<div class="mail-row ' . ($isUnread ? 'is-unread ' : '') . ($starred ? 'is-starred ' : '') . ($isChild ? 'is-child' : '') . '"'
        . ' data-id="' . $id . '" data-draft="' . ($isDraft ? '1' : '0') . '" data-folder="' . e((string)$row['folder']) . '"'
        . ' data-thread="' . (int)$threadId . '" data-compose-url="' . e($openUrl) . '" tabindex="0" role="button"'
        . ($row['folder'] !== 'trash' ? ' draggable="true"' : '')
        . ' aria-label="' . e($subject) . '">';
    $h .= '<label class="mr-check" title="Seç"><input type="checkbox" class="mail-check" value="' . $id . '" aria-label="' . e('Maili seç: ' . $subject) . '"></label>';
    $h .= '<span class="mr-dot"><span></span></span>';
    $h .= '<div class="mr-main">';
    $h .= '<div class="mr-top">';
    if (!$isChild && $threadCount > 1) {
        $h .= '<button type="button" class="mr-thread-btn" data-thread-toggle aria-expanded="false" aria-label="Konuşmayı aç/kapat" title="Konuşmayı aç/kapat"><i class="bi bi-chevron-right"></i></button>';
    }
    $h .= '<span class="mr-from">' . e($otherParty) . '</span>';
    if ($folderBadge !== '') $h .= '<span class="mr-folder-badge">' . e($folderBadge) . '</span>';
    $h .= '<span class="mr-date">' . e(emailFormatListDate($when ? (string)$when : null)) . '</span>';
    $h .= '</div>';
    $h .= '<div class="mr-subject">' . e($subject);
    if (!$isChild && $threadCount > 1) $h .= ' <span class="mr-thread-count" title="Konuşmadaki mesaj sayısı">' . (int)$threadCount . '</span>';
    $h .= '</div>';
    if ((string)($row['snippet'] ?? '') !== '') $h .= '<div class="mr-snippet">' . e((string)$row['snippet']) . '</div>';
    $h .= '<div class="mr-badges">';
    if ($isDraft) $h .= '<span class="mr-badge is-warn">Taslak</span>';
    if ($isSent && $row['send_status'] === 'queued') $h .= '<span class="mr-badge is-warn"><i class="bi bi-clock"></i> Gönderim bekliyor</span>';
    if ($isSent && $row['send_status'] === 'simulated') $h .= '<span class="mr-badge is-warn">Simüle gönderim</span>';
    if ($isSent && $row['send_status'] === 'sent') $h .= '<span class="mr-badge is-sent">Gönderildi</span>';
    if ($isSent && $row['send_status'] === 'failed') $h .= '<span class="mr-badge is-danger">Gönderilemedi</span>';
    if ((int)($row['is_answered'] ?? 0) === 1) $h .= '<span class="mr-badge" title="Yanıtlandı"><i class="bi bi-reply"></i> Yanıtlandı</span>';
    if ((int)($row['is_forwarded'] ?? 0) === 1) $h .= '<span class="mr-badge" title="İletildi"><i class="bi bi-forward"></i> İletildi</span>';
    if ((int)$row['has_attachments'] > 0) $h .= '<span class="mr-badge"><i class="bi bi-paperclip"></i> Ek</span>';
    if ($linkCount > 0) $h .= '<span class="mr-badge is-linked"><i class="bi bi-link-45deg"></i> ' . $linkCount . ' bağlı</span>';
    $h .= '</div></div>';
    $h .= '<span class="mr-flag" aria-hidden="true"><i class="bi ' . ($starred ? 'bi-star-fill' : 'bi-star') . '"></i></span>';
    $h .= '<span class="mr-quick" role="group" aria-label="Hızlı işlemler">';
    $h .= '<button type="button" class="mr-qbtn' . ($starred ? ' is-on' : '') . '" data-quick="star" data-id="' . $id . '" aria-pressed="' . ($starred ? 'true' : 'false') . '" title="Yıldızla" aria-label="Yıldızla"><i class="bi ' . ($starred ? 'bi-star-fill' : 'bi-star') . '"></i></button>';
    $h .= '<button type="button" class="mr-qbtn" data-quick="read" data-id="' . $id . '" data-read="' . ($isUnread ? '0' : '1') . '" title="' . ($isUnread ? 'Okundu işaretle' : 'Okunmadı işaretle') . '" aria-label="' . ($isUnread ? 'Okundu işaretle' : 'Okunmadı işaretle') . '"><i class="bi ' . ($isUnread ? 'bi-envelope-open' : 'bi-envelope') . '"></i></button>';
    $h .= '<button type="button" class="mr-qbtn" data-quick="move" data-id="' . $id . '" title="Taşı" aria-label="Taşı"><i class="bi bi-folder2"></i></button>';
    $h .= '<button type="button" class="mr-qbtn is-danger" data-quick="delete" data-id="' . $id . '" title="Sil" aria-label="Sil"><i class="bi bi-trash3"></i></button>';
    $h .= '</span>';
    $h .= '</div>';
    return $h;
}

/** Konuşma gruplarıyla liste satırları. */
function emailRenderRows(array $rows, array $threadMap, array $linkCounts, string $messageFolder, bool $showFolder = false): string
{
    if (!$rows) return '';
    $h = '';
    $rendered = [];
    foreach ($rows as $row) {
        $threadId = (int)($row['thread_id'] ?: $row['id']);
        if (isset($rendered[$threadId])) continue;
        $rendered[$threadId] = true;
        $members = $threadMap[$threadId] ?? [$row];
        $children = array_values(array_filter($members, static fn($m) => (int)$m['id'] !== (int)$row['id']));
        $threadCount = count($members);
        $h .= '<div class="mail-thread' . ($threadCount > 1 ? ' has-members' : '') . '" data-thread="' . $threadId . '">';
        $h .= emailRenderMessageRow($row, false, $threadCount, $threadId, $linkCounts, $messageFolder, $showFolder);
        if ($children) {
            $h .= '<div class="mail-thread-members" hidden>';
            foreach ($children as $child) {
                $h .= emailRenderMessageRow($child, true, $threadCount, $threadId, $linkCounts, $messageFolder, $showFolder);
            }
            $h .= '</div>';
        }
        $h .= '</div>';
    }
    return $h;
}
