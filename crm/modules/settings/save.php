<?php
/** Proars CRM - Ayarlar Kaydedici */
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
        redirect(BASE_URL . 'modules/settings/index.php');
    }

    $action = (string)($_POST['action'] ?? '');
    auditLog('crm.settings', 'settings', 0, 'update', ['action' => $action]);

    // ── Mail Ayarları Kaydetme ───────────────────────────────────────
    if ($action === 'mail') {
        $pdo = getDBConnection();

        // Gelen verileri temizle
        $smtpHost = trim($_POST['smtp_host'] ?? '');
        $smtpPort = trim($_POST['smtp_port'] ?? '');
        $smtpUsername = trim($_POST['smtp_username'] ?? '');
        $smtpPassword = trim($_POST['smtp_password'] ?? '');
        $smtpEncryption = trim($_POST['smtp_encryption'] ?? '');
        $mailFromEmail = trim($_POST['mail_from_email'] ?? '');
        $mailFromName = trim($_POST['mail_from_name'] ?? '');
        $mailSignature = trim($_POST['mail_signature'] ?? '');
        $ticketNotifyCustomer = trim($_POST['ticket_notify_customer'] ?? '');
        $ticketNotifyAssignee = trim($_POST['ticket_notify_assignee'] ?? '');

        // Parola alanını işle: şifrele ve DB'ye kaydet
        if (!empty($smtpPassword)) {
            $encryptedPwd = secretEncrypt($smtpPassword);
            updateSetting('smtp_password', $encryptedPwd, 'mail');
            setFlashMessage('SMTP parolası şifrelenerek kaydedildi.', 'success');
        } elseif (empty($smtpPassword)) {
            // Boş bırakıldıysa değişme, mevcut değer korunur
        }
        // SMTP ayarlarını kaydet
        updateSetting('smtp_host', $smtpHost, 'mail');
        updateSetting('smtp_port', $smtpPort, 'mail');
        updateSetting('smtp_username', $smtpUsername, 'mail');
        updateSetting('smtp_encryption', $smtpEncryption, 'mail');
        updateSetting('mail_from_email', $mailFromEmail, 'mail');
        updateSetting('mail_from_name', $mailFromName, 'mail');
        updateSetting('mail_signature', $mailSignature, 'mail');

        // Ticket bildirim toggles
        updateSetting('ticket_notify_customer', $ticketNotifyCustomer, 'general');
        updateSetting('ticket_notify_assignee', $ticketNotifyAssignee, 'general');
        // Diğer ayarları kaydet
        setFlashMessage('Mail ayarları güncellendi.', 'success');
        redirect(BASE_URL . 'modules/settings/mail.php');
    }

    // ── Test E-postası Gönderme ───────────────────────────────────────
    if ($action === 'send_test_mail') {
        require_once INCLUDES_PATH . 'mailer.php';
        $to = trim((string)($_POST['test_mail_to'] ?? ''));
        $ok = sendTestEmail(getDBConnection(), $to);
        setFlashMessage(
            $ok ? 'Test e-postası gönderildi.' : 'Test e-postası gönderilemedi: ' . mailLastError(),
            $ok ? 'success' : 'danger'
        );
        redirect(BASE_URL . 'modules/settings/mail.php');
    }

    // ── IT SM SLA Eskalasyon Ayarları ────────────────────────────────────
    if ($action === 'itsm_escalation') {
        require_once INCLUDES_PATH . 'sla_escalation.php';
        $enabled = !empty($_POST['enabled']);
        $levels = $_POST['levels'] ?? [];
        if (is_array($levels) && itsmEscalationSaveConfig($enabled, $levels)) {
            setFlashMessage('SLA eskalasyon ayarları güncellendi.', 'success');
        } else {
            setFlashMessage('SLA eskalasyon ayarları kaydedilemedi.', 'danger');
        }
        redirect(BASE_URL . 'modules/settings/itsm_escalation.php');
    }

    // ── Genel Ayarlar (dashboard_refresh_interval vb.) ─────────────────────
    $pdo = getDBConnection();
    foreach ($_POST as $key => $value) {
        if (in_array($key, ['csrf_field', 'action', 'module', 'id'])) continue;
        // dashboard_refresh_interval en az 30 saniye olmalı
        if ($key === 'dashboard_refresh_interval') {
            $value = max((int)$value, 30);
        }
        if (in_array($key, ['smtp_password', 'api_key'], true)) {
            $value = trim((string)$value);
            if ($value !== '') {
                $value = secretEncrypt($value);
            }
        }
        updateSetting($key, $value, 'general');
    }
    setFlashMessage('Ayarlar güncellendi.', 'success');
    redirect(BASE_URL . 'modules/settings/index.php');
}