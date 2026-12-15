<?php
/** Proars CRM - Ayarlar Kaydedici */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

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

    // ── Mail Ayarları Kaydetme ───────────────────────────────────────
    if (isset($_POST['action']) && $_POST['action'] === 'mail') {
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

        // Parola alanını işle: şifrele ve DB'ye kaydet
        if (!empty($smtpPassword)) {
            $encryptedPwd = secretEncrypt($smtpPassword);
            updateSetting('smtp_password', $encryptedPwd, 'mail');
            setFlashMessage('SMTP parolası şifrelenerek kaydedildi.', 'success');
        } elseif (empty($smtpPassword)) {
            // Boş bırakıldıysa değişme, mevcut değer korunur
        }

        // Diğer ayarları kaydet
        updateSetting('smtp_host', $smtpHost, 'mail');
        updateSetting('smtp_port', $smtpPort, 'mail');
        updateSetting('smtp_username', $smtpUsername, 'mail');
        updateSetting('smtp_encryption', $smtpEncryption, 'mail');
        updateSetting('mail_from_email', $mailFromEmail, 'mail');
        updateSetting('mail_from_name', $mailFromName, 'mail');
        updateSetting('mail_signature', $mailSignature, 'mail');

        setFlashMessage('Mail ayarları güncellendi.', 'success');
    }

    // ── Test E-postası Gönderme ───────────────────────────────────────
    if (isset($_POST['action']) && $_POST['action'] === 'send_test_mail') {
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
    if (isset($_POST['action']) && $_POST['action'] === 'itsm_escalation') {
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
        updateSetting($key, $value, 'general');
    }
    setFlashMessage('Ayarlar güncellendi.', 'success');
    redirect(BASE_URL . (isset($_POST['action']) && $_POST['action'] === 'mail' ? 'modules/settings/mail.php' : 'modules/settings/index.php'));
}