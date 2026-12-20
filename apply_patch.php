<?php
$file = __DIR__ . '/../../../itsm/includes/mail_to_ticket.php';
$content = file_get_contents($file);

// old block - the if returning skipped
$old = "    if (\$customerId <= 0) {
        return ['status' => 'skipped', 'reason' => 'müşteri kaydı bulunamadı: ' . \$parsed['from_email']];
    }";

$new = "    if (\$customerId <= 0) {
        \$pdo->prepare(\"INSERT INTO mail_pending_import (message_id, from_email, subject, body_text, received_at, status) VALUES (?, ?, ?, ?, ?, 'pending')\")
            ->execute([
                \$messageKey,
                \$parsed['from_email'],
                mb_substr(\$parsed['subject'], 0, 500),
                \$parsed['body_text'] ?? '',
                \$parsed['received_at'],
            ]);
        return ['status' => 'pending', 'reason' => 'müşteri kaydı bulunamadı: ' . \$parsed['from_email']];
    }";

if (strpos($content, $old) !== false) {
    $content = str_replace($old, $new, $content);
    file_put_contents($file, $content);
    echo "mailProcessMessage patched\n";
} else {
    echo "Old string not found in mailProcessMessage\n";
}

// now patch the stats initialization in mailFetchAccount
$old2 = "\$stats = \['created' => 0, 'replied' => 0, 'duplicate' => 0, 'skipped' => 0, 'errors' => []\];";
$new2 = "\$stats = \['created' => 0, 'replied' => 0, 'duplicate' => 0, 'skipped' => 0, 'pending' => 0, 'errors' => []\];";

if (strpos($content, $old2) !== false) {
    $content = str_replace($old2, $new2, $content);
    file_put_contents($file, $content);
    echo "Stats init patched\n";
} else {
    echo "Old stats string not found\n";
}

// optionally modify mailStatsText to also show pending
$old3 = "if (\$stats['skipped'] > 0) {";
$new3 = "if (\$stats['skipped'] > 0) {
        \$text .= ', ' . \$stats['skipped'] . ' atlandı';
    }
    if (\$stats['pending'] > 0) {
        \$text .= ', ' . \$stats['pending'] . ' pending';
    }";

if (strpos($content, $old3) !== false) {
    $content = str_replace($old3, $new3, $content);
    file_put_contents($file, $content);
    echo "mailStatsText patched\n";
} else {
    echo "Old mailStatsText string not found\n";
}

echo "\nDone";