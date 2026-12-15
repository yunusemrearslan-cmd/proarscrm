<?php
/**
 * .localphp/seed_demo.php ile eklenen demo kayıtlarını siler.
 * Yalnızca notes alanı "Demo veri" ile başlayan PO/faturalara dokunur.
 */
require __DIR__ . '/../crm/config/app.php';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$mark = 'Demo veri — pano doğrulaması%';

$pdo->beginTransaction();
try {
    $st = $pdo->prepare("DELETE ii FROM invoice_items ii
                         JOIN invoices i ON i.id = ii.invoice_id
                         WHERE i.notes LIKE ?");
    $st->execute([$mark]);
    $nInvItems = $st->rowCount();

    $st = $pdo->prepare("DELETE FROM invoices WHERE notes LIKE ?");
    $st->execute([$mark]);
    $nInv = $st->rowCount();

    $st = $pdo->prepare("DELETE poi FROM purchase_order_items poi
                         JOIN purchase_orders po ON po.id = poi.po_id
                         WHERE po.notes LIKE ?");
    $st->execute([$mark]);
    $nItems = $st->rowCount();

    $st = $pdo->prepare("DELETE FROM purchase_orders WHERE notes LIKE ?");
    $st->execute([$mark]);
    $nPo = $st->rowCount();

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    fwrite(STDERR, "SİLME HATASI: " . $e->getMessage() . "\n");
    exit(1);
}

printf("Silindi: %d PO, %d kalem, %d fatura, %d fatura kalemi\n", $nPo, $nItems, $nInv, $nInvItems);
printf("Kalan: %d PO, %d kalem, %d fatura\n",
    (int)$pdo->query('SELECT COUNT(*) FROM purchase_orders')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM purchase_order_items')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn());
