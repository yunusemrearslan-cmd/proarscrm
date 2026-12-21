<?php
/** -----------------------------------------------------------
 * Proars CRM - Servis Formu Kaydedici
 * Servis formundan ürün referansı alıp stoku düşer
 * EK: status "invoiced" olduğunda fatura draft'ı oluşturur
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

// Ana sayfaya yönlendirme dışı POST işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/service/form.php');
    }

    // ── Servis Formu Kaydetme ───────────────────────────────────────
    if (isset($_POST['action']) && $_POST['action'] === 'service_form') {
        $pdo = getDBConnection();

        // Gelen verileri temizle
        $formNo = trim($_POST['form_no'] ?? '');
        $type = trim($_POST['type'] ?? 'onsite');
        $ticketId = (int)($_POST['ticket_id'] ?? 0);
        $customerId = (int)($_POST['customer_id'] ?? 0);
        $deviceId = (int)($_POST['device_id'] ?? 0);
        $reportedIssue = trim($_POST['reported_issue'] ?? '');
        $diagnosis = trim($_POST['diagnosis'] ?? '');
        $workDone = trim($_POST['work_done'] ?? '');
        $laborHours = (float)($_POST['labor_hours'] ?? 0);
        $laborRate = (float)($_POST['labor_rate'] ?? 0);
        $isWarranty = (int)($_POST['is_warranty'] ?? 0);
        $status = trim($_POST['status'] ?? 'draft');
        $currency = trim($_POST['currency'] ?? 'TRY');

        // Parts used JSON'dan parse et
        $partsUsedJson = trim($_POST['parts_used'] ?? '[]');
        $parts = json_decode($partsUsedJson, true);
        if (!is_array($parts)) {
            $parts = [];
        }

        // Mevcut formu bul veya yeni oluştur
        $existing = $pdo->prepare('SELECT id FROM service_forms WHERE form_no = ?');
        $existing->execute([$formNo]);

        if ($existing->fetch()) {
            // Varolan formu güncelle
            $update = $pdo->prepare('
                UPDATE service_forms
                SET type = ?, ticket_id = ?, customer_id = ?, device_id = ?,
                    reported_issue = ?, diagnosis = ?, work_done = ?,
                    labor_hours = ?, labor_rate = ?, is_warranty = ?,
                    status = ?, currency = ?, updated_at = CURRENT_TIMESTAMP
                WHERE form_no = ?
            ');
            $update->execute([$type, $ticketId, $customerId, $deviceId,
                $reportedIssue, $diagnosis, $workDone,
                $laborHours, $laborRate, $isWarranty,
                $status, $currency, $formNo]);
            $formId = $existing['id'];
        } else {
            // Yeni form oluştur
            $insert = $pdo->prepare('
                INSERT INTO service_forms
                (form_no, type, ticket_id, customer_id, device_id,
                 reported_issue, diagnosis, work_done,
                 labor_hours, labor_rate, is_warranty, status, currency)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $insert->execute([$formNo, $type, $ticketId, $customerId, $deviceId,
                $reportedIssue, $diagnosis, $workDone,
                $laborHours, $laborRate, $isWarranty, $status, $currency]);
            $formId = $pdo->lastInsertId();
        }

        // NEW: Time entry recording - record labor hours for profitability
        $timeEntryStmt = $pdo->prepare("INSERT INTO time_entries (project_id, activity_id, user_id, date, hours, rate, billable, description, notes) VALUES (?, ?, ?, CURDATE(), ?, ?, 1, ?, ?)");
        $timeEntryStmt->execute([$customerId, 1, $_SESSION[user_id] ?? 0, $laborHours, $laborRate, "Servis formu: " . $formNo, "Form No: " . $formNo . " | Müşteri: " . $customerId]);
        // ── NEW: Invoice creation when status → "invoiced" ────────────
        if ($status === 'invoiced') {
            // Check if an invoice already exists for this form/customer
            $existingInv = $pdo->prepare(
                'SELECT id FROM invoices WHERE customer_id = ? AND status = "draft" ORDER BY created_at DESC LIMIT 1'
            );
            $existingInv->execute([$customerId]);
            $invId = $existingInv->fetchColumn();

            if (!$invId) {
                // Yeni fatura draft'ı oluştur
                $invNo = 'INV-SV-' . date('His') . '-' . sprintf('%06d', $formId);
                $insertInv = $pdo->prepare('
                    INSERT INTO invoices
                    (invoice_no, order_id, customer_id, status, total_currency, issue_date, invoice_date, due_date)
                    VALUES (?, NULL, ?, "draft", ?, CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY))
                ');
                $insertInv->execute([$invNo, $customerId, $currency]);
                $invId = $pdo->lastInsertId();

                // Labour line: labor_hours × labor_rate
                $labourTotal = $laborHours * $laborRate;
                $pdo->prepare('
                    INSERT INTO service_invoice_items
                    (invoice_id, service_form_id, item_type, description, quantity, unit_price, currency, line_total, match_status)
                    VALUES (?, ?, "labour", "Labor hours", 1, ?, ?, "unmatched")
                ', [$invId, $formId, $laborRate, $currency]);

                // Parts lines from parts_used JSON
                $totalPartsCost = 0;
                foreach ($parts as $part) {
                    $pid = (int)($part['product_id'] ?? 0);
                    $qty = (int)($part['quantity'] ?? 0);
                    if ($pid > 0 && $qty > 0) {
                        $prodStmt = $pdo->prepare('SELECT stock_code, name, cost_price, currency FROM products WHERE id = ?');
                        $prodStmt->execute([$pid]);
                        $product = $prodStmt->fetch(PDO::FETCH_ASSOC);
                        if ($product) {
                            $unitPrice = max($product['cost_price'] ?? 0, $part['unit_price'] ?? 0);
                            $lineTotal = $qty * $unitPrice;
                            $totalPartsCost += $lineTotal;

                            $pdo->prepare('
                                INSERT INTO service_invoice_items
                                (invoice_id, service_form_id, item_type, description, quantity, unit_price, currency, line_total, match_status)
                                VALUES (?, ?, "part", ?, ?, ?, ?, ?, "unmatched")
                            ', [
                                $invId, $formId,
                                '[' . ($product['stock_code'] ?? '') . '] ' . ($product['name'] ?? ''),
                                $qty, $unitPrice, $product['currency'] ?? $currency, $lineTotal
                            ]);
                        }
                    }
                }

                // Update invoice totals
                $invTotal = $labourTotal + $totalPartsCost;
                $invVat = $invTotal * 0.18; // Assuming 18% VAT standard
                $pdo->prepare('
                    UPDATE invoices
                    SET total_amount = ?, total_vat = ?, total_currency = ?
                    WHERE id = ?
                ', [$invTotal, $invVat, $currency, $invId]);
            }

            auditLog('crm.service', 'service_forms', (int)$formId, $existingId ? 'update' : 'create',
                ['form_no' => $formNo ?? '', 'customer_name' => $customerName ?? '', 'plate_no' => $plateNo ?? ''],
                null,
                (int)($_SESSION['user_id'] ?? 0));
            setFlashMessage('Servis formu kaydedildi ve fatura draftı oluşturuldu.', 'success');
        } else {
            auditLog('crm.service', 'service_forms', (int)$formId, $existingId ? 'update' : 'create',
                ['form_no' => $formNo ?? '', 'customer_name' => $customerName ?? '', 'plate_no' => $plateNo ?? ''],
                null,
                (int)($_SESSION['user_id'] ?? 0));
            setFlashMessage('Servis formu kaydedildi.', 'success');
        }
    }

    redirect(BASE_URL . 'dashboard.php');
}
