<?php
/** Proars CRM - Çağrı Merkezi yönetici ayarları (santral, kapanış durumları, dahililer) */
$pageTitle = 'Çağrı Merkezi Ayarları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'calls.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$pdo = getDBConnection();
$badges = ['secondary' => 'Gri', 'primary' => 'Mavi', 'success' => 'Yeşil', 'danger' => 'Kırmızı', 'warning text-dark' => 'Sarı', 'info' => 'Açık Mavi', 'dark' => 'Koyu'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/calls/settings.php');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_settings') {
        $provider = in_array($_POST['provider'] ?? '', ['mock', 'asterisk'], true) ? (string)$_POST['provider'] : 'mock';
        $values = [
            'telephony_provider' => $provider,
            'telephony_enabled' => isset($_POST['enabled']) ? '1' : '0',
            'telephony_ami_host' => trim((string)($_POST['ami_host'] ?? '')) ?: 'cloud.proars.com.tr',
            'telephony_ami_port' => (string)max(1, min(65535, (int)($_POST['ami_port'] ?? 5038) ?: 5038)),
            'telephony_ami_user' => trim((string)($_POST['ami_user'] ?? '')),
            'telephony_ari_url' => rtrim(trim((string)($_POST['ari_url'] ?? '')), '/'),
            'telephony_ari_user' => trim((string)($_POST['ari_user'] ?? '')),
            'telephony_ws_url' => trim((string)($_POST['ws_url'] ?? '')),
            'telephony_caller_id' => trim((string)($_POST['caller_id'] ?? '')),
            'telephony_context' => trim((string)($_POST['context'] ?? '')) ?: 'from-internal',
            'telephony_inbound_extensions' => implode(',', array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['inbound_extensions'] ?? '')))))),
            'telephony_trunk_name' => telephonyTrunkName((string)($_POST['trunk_name'] ?? '')),
            'telephony_trunk_host' => trim((string)($_POST['trunk_host'] ?? '')),
            'telephony_trunk_user' => trim((string)($_POST['trunk_user'] ?? '')),
            'telephony_trunk_prefix' => preg_replace('/[^0-9*#+]/', '', trim((string)($_POST['trunk_prefix'] ?? ''))) ?? '',
        ];
        foreach ($values as $key => $val) {
            updateSetting($key, $val, 'telephony');
        }
        if (!empty($_POST['clear_ami_secret'])) {
            updateSetting('telephony_ami_secret', '', 'telephony');
        } elseif (trim((string)($_POST['ami_secret'] ?? '')) !== '') {
            updateSetting('telephony_ami_secret', secretEncrypt(trim((string)$_POST['ami_secret'])), 'telephony');
        }
        if (!empty($_POST['clear_ari_secret'])) {
            updateSetting('telephony_ari_secret', '', 'telephony');
        } elseif (trim((string)($_POST['ari_secret'] ?? '')) !== '') {
            updateSetting('telephony_ari_secret', secretEncrypt(trim((string)$_POST['ari_secret'])), 'telephony');
        }
        if (!empty($_POST['clear_trunk_secret'])) {
            updateSetting('telephony_trunk_secret', '', 'telephony');
        } elseif (trim((string)($_POST['trunk_secret'] ?? '')) !== '') {
            updateSetting('telephony_trunk_secret', secretEncrypt(trim((string)$_POST['trunk_secret'])), 'telephony');
        }
        auditLog('crm.calls', 'telephony_settings', 0, 'settings_update', ['provider' => $provider, 'enabled' => $values['telephony_enabled'] === '1']);
        telephonySettings(true);
        setFlashMessage('Santral ayarları kaydedildi.', 'success');
        redirect(BASE_URL . 'modules/calls/settings.php');
    }

    if ($action === 'test_connection') {
        $providerName = in_array($_POST['provider'] ?? '', ['mock', 'asterisk'], true) ? (string)$_POST['provider'] : 'mock';
        $testSettings = [
            'provider' => $providerName,
            'enabled' => isset($_POST['enabled']) ? '1' : '0',
            'ami_host' => trim((string)($_POST['ami_host'] ?? '')) ?: 'cloud.proars.com.tr',
            'ami_port' => (string)max(1, min(65535, (int)($_POST['ami_port'] ?? 5038) ?: 5038)),
            'ami_user' => trim((string)($_POST['ami_user'] ?? '')),
            'ari_url' => rtrim(trim((string)($_POST['ari_url'] ?? '')), '/'),
            'ari_user' => trim((string)($_POST['ari_user'] ?? '')),
            'ws_url' => trim((string)($_POST['ws_url'] ?? '')),
            'caller_id' => trim((string)($_POST['caller_id'] ?? '')),
            'context' => trim((string)($_POST['context'] ?? '')) ?: 'from-internal',
            'inbound_extensions' => '',
            'trunk_name' => telephonyTrunkName((string)($_POST['trunk_name'] ?? '')),
            'trunk_host' => trim((string)($_POST['trunk_host'] ?? '')),
            'trunk_user' => trim((string)($_POST['trunk_user'] ?? '')),
            'trunk_prefix' => preg_replace('/[^0-9*#+]/', '', trim((string)($_POST['trunk_prefix'] ?? ''))) ?? '',
        ];
        $amiPlain = !empty($_POST['clear_ami_secret'])
            ? ''
            : (trim((string)($_POST['ami_secret'] ?? '')) !== '' ? trim((string)$_POST['ami_secret']) : telephonySecret('ami_secret'));
        $ariPlain = !empty($_POST['clear_ari_secret'])
            ? ''
            : (trim((string)($_POST['ari_secret'] ?? '')) !== '' ? trim((string)$_POST['ari_secret']) : telephonySecret('ari_secret'));
        $result = telephonyProvider($testSettings, $amiPlain, $ariPlain)->testConnection();
        setFlashMessage($result['message'] ?? ($result['ok'] ? 'Bağlantı başarılı.' : 'Bağlantı kurulamadı.'), $result['ok'] ? 'success' : 'warning');
        redirect(BASE_URL . 'modules/calls/settings.php');
    }

    if ($action === 'save_outcome') {
        $outcomeId = (int)($_POST['outcome_id'] ?? 0);
        $label = trim((string)($_POST['label'] ?? ''));
        $badge = (string)($_POST['badge'] ?? 'secondary');
        if (!array_key_exists($badge, $badges)) {
            $badge = 'secondary';
        }
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        if ($label === '') {
            setFlashMessage('Kapanış durumu adı zorunludur.', 'danger');
            redirect(BASE_URL . 'modules/calls/settings.php#outcomes');
        }
        if ($outcomeId > 0) {
            $pdo->prepare('UPDATE call_outcomes SET label = ?, badge = ?, sort_order = ?, is_active = ? WHERE id = ?')
                ->execute([mb_substr($label, 0, 150, 'UTF-8'), $badge, $sortOrder, $isActive, $outcomeId]);
            auditLog('crm.calls', 'call_outcomes', $outcomeId, 'update', ['label' => $label, 'is_active' => $isActive]);
            setFlashMessage('Kapanış durumu güncellendi.', 'success');
        } else {
            $code = strtolower(trim((string)($_POST['code'] ?? '')));
            $code = preg_replace('/[^a-z0-9_]+/', '_', $code) ?? '';
            if ($code === '') {
                $code = 'durum_' . bin2hex(random_bytes(3));
            }
            $chk = $pdo->prepare('SELECT id FROM call_outcomes WHERE code = ? LIMIT 1');
            $chk->execute([$code]);
            if ($chk->fetchColumn()) {
                setFlashMessage('Bu kod zaten kullanılıyor.', 'danger');
                redirect(BASE_URL . 'modules/calls/settings.php#outcomes');
            }
            $pdo->prepare('INSERT INTO call_outcomes (code, label, badge, sort_order, is_active, is_system) VALUES (?, ?, ?, ?, ?, 0)')
                ->execute([$code, mb_substr($label, 0, 150, 'UTF-8'), $badge, $sortOrder, $isActive]);
            auditLog('crm.calls', 'call_outcomes', (int)$pdo->lastInsertId(), 'create', ['code' => $code, 'label' => $label]);
            setFlashMessage('Kapanış durumu eklendi.', 'success');
        }
        redirect(BASE_URL . 'modules/calls/settings.php#outcomes');
    }

    if ($action === 'save_user_extension') {
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        $extension = preg_replace('/[^0-9A-Za-z_\-]/', '', trim((string)($_POST['extension'] ?? '')));
        $sipUser = mb_substr(preg_replace('/[^0-9A-Za-z_.@\-]/', '', trim((string)($_POST['sip_user'] ?? ''))) ?? '', 0, 100, 'UTF-8');
        $chk = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $chk->execute([$targetUserId]);
        if (!$chk->fetchColumn()) {
            setFlashMessage('Kullanıcı bulunamadı.', 'danger');
            redirect(BASE_URL . 'modules/calls/settings.php#extensions');
        }
        if ($extension !== '') {
            $dupExt = $pdo->prepare('SELECT user_id FROM user_telephony WHERE extension = ? AND user_id <> ? LIMIT 1');
            $dupExt->execute([$extension, $targetUserId]);
            if ($dupExt->fetchColumn()) {
                setFlashMessage('Bu dahili başka bir kullanıcıya atanmış.', 'danger');
                redirect(BASE_URL . 'modules/calls/settings.php#extensions');
            }
        }
        $exists = $pdo->prepare('SELECT user_id FROM user_telephony WHERE user_id = ? LIMIT 1');
        $exists->execute([$targetUserId]);
        if ($exists->fetchColumn()) {
            $pdo->prepare('UPDATE user_telephony SET extension = ?, sip_user = ?, updated_at = NOW() WHERE user_id = ?')->execute([$extension !== '' ? $extension : null, $sipUser !== '' ? $sipUser : null, $targetUserId]);
        } else {
            $pdo->prepare('INSERT INTO user_telephony (user_id, extension, sip_user) VALUES (?, ?, ?)')->execute([$targetUserId, $extension !== '' ? $extension : null, $sipUser !== '' ? $sipUser : null]);
        }
        if (!empty($_POST['clear_sip_secret'])) {
            $pdo->prepare('UPDATE user_telephony SET sip_secret_enc = NULL WHERE user_id = ?')->execute([$targetUserId]);
        } elseif (trim((string)($_POST['sip_secret'] ?? '')) !== '') {
            $pdo->prepare('UPDATE user_telephony SET sip_secret_enc = ? WHERE user_id = ?')->execute([secretEncrypt(trim((string)$_POST['sip_secret'])), $targetUserId]);
        }
        auditLog('crm.calls', 'user_telephony', $targetUserId, 'update', ['extension' => $extension, 'sip_user' => $sipUser]);
        setFlashMessage('Kullanıcı dahili bilgisi kaydedildi.', 'success');
        redirect(BASE_URL . 'modules/calls/settings.php#extensions');
    }
}

$settings = telephonySettings(true);
$hasAmiSecret = !empty($settings['ami_secret']);
$hasAriSecret = !empty($settings['ari_secret']);
$hasTrunkSecret = !empty($settings['trunk_secret']);
$outcomes = callsOutcomes($pdo, false);
$users = $pdo->query("SELECT u.id, u.full_name, u.username, u.role, ut.extension, ut.sip_user, (ut.sip_secret_enc IS NOT NULL AND ut.sip_secret_enc <> '') AS has_secret
    FROM users u LEFT JOIN user_telephony ut ON ut.user_id = u.id WHERE u.is_active = 1 ORDER BY (u.role = 'admin') DESC, u.full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
?>
<div class="calls-page">
<div class="page-header">
    <div>
        <div class="small text-muted mb-1"><a href="index.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrı Merkezi</a></div>
        <h1><i class="bi bi-gear me-2"></i>Çağrı Merkezi Ayarları</h1>
        <p class="text-muted mb-0">Santral bağlantısı, kapanış durumları ve kullanıcı dahilileri</p>
    </div>
</div>

<div class="alert alert-info small">
    <i class="bi bi-info-circle me-1"></i>
    Şifreler şifreli olarak saklanır ve ekrana yazılmaz. Boş bırakılan şifre alanı mevcut değeri korur.
    Varsayılan santral adresi <strong><?= e($settings['ami_host']) ?></strong>; port, kullanıcı ve şifreyi bu ekrandan girin.
</div>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-hdd-network me-2"></i>Santral Bağlantısı (Asterisk / FreePBX)</div>
    <div class="card-body">
        <form method="POST" class="row g-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_settings">
            <div class="col-md-4">
                <label class="form-label" for="provider">Sağlayıcı</label>
                <select class="form-select" id="provider" name="provider">
                    <option value="mock" <?= $settings['provider'] === 'mock' ? 'selected' : '' ?>>Mock (test / santral yok)</option>
                    <option value="asterisk" <?= $settings['provider'] === 'asterisk' ? 'selected' : '' ?>>Asterisk / FreePBX (AMI + ARI)</option>
                </select>
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" <?= $settings['enabled'] === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="enabled">Çağrı modülü santral bağlantısı açık</label>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="caller_id">Varsayılan arayan numarası (CallerID)</label>
                <input type="text" class="form-control" id="caller_id" name="caller_id" value="<?= e($settings['caller_id']) ?>" placeholder="Örn. 02120000000">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ami_host">AMI Host</label>
                <input type="text" class="form-control" id="ami_host" name="ami_host" value="<?= e($settings['ami_host']) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="ami_port">AMI Port</label>
                <input type="number" class="form-control" id="ami_port" name="ami_port" value="<?= e($settings['ami_port']) ?>" min="1" max="65535">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ami_user">AMI Kullanıcı</label>
                <input type="text" class="form-control" id="ami_user" name="ami_user" value="<?= e($settings['ami_user']) ?>" autocomplete="off">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ami_secret">AMI Şifre <?php if ($hasAmiSecret): ?><span class="badge bg-success">Kayıtlı</span><?php endif; ?></label>
                <input type="password" class="form-control" id="ami_secret" name="ami_secret" value="" autocomplete="new-password" placeholder="<?= $hasAmiSecret ? 'Değiştirmek için yeni şifre yazın' : 'Şifre' ?>">
                <?php if ($hasAmiSecret): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="clear_ami_secret" name="clear_ami_secret" value="1"><label class="form-check-label small" for="clear_ami_secret">Kayıtlı şifreyi temizle</label></div><?php endif; ?>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="ari_url">ARI URL</label>
                <input type="text" class="form-control" id="ari_url" name="ari_url" value="<?= e($settings['ari_url']) ?>" placeholder="http://cloud.proars.com.tr:8088">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ari_user">ARI Kullanıcı</label>
                <input type="text" class="form-control" id="ari_user" name="ari_user" value="<?= e($settings['ari_user']) ?>" autocomplete="off">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ari_secret">ARI Şifre <?php if ($hasAriSecret): ?><span class="badge bg-success">Kayıtlı</span><?php endif; ?></label>
                <input type="password" class="form-control" id="ari_secret" name="ari_secret" value="" autocomplete="new-password" placeholder="<?= $hasAriSecret ? 'Değiştirmek için yeni şifre yazın' : 'Şifre' ?>">
                <?php if ($hasAriSecret): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="clear_ari_secret" name="clear_ari_secret" value="1"><label class="form-check-label small" for="clear_ari_secret">Kayıtlı şifreyi temizle</label></div><?php endif; ?>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="context">Outbound context (arama bağlamı)</label>
                <input type="text" class="form-control" id="context" name="context" value="<?= e($settings['context']) ?>">
                <div class="form-text">Yalnız dahili modunda (trunk adı boşken) kullanılır. Trunk modunda context kullanılmaz; hedef doğrudan <code>PJSIP/&lt;trunk&gt;/&lt;numara&gt;</code> ile aranır.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ws_url">WebRTC WSS adresi (softphone)</label>
                <input type="text" class="form-control" id="ws_url" name="ws_url" value="<?= e($settings['ws_url']) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="inbound_extensions">Gelen arama dahilileri</label>
                <input type="text" class="form-control" id="inbound_extensions" name="inbound_extensions" value="<?= e($settings['inbound_extensions']) ?>" placeholder="Boş = tüm dahililer. Örn. 101,102">
                <div class="form-text">Boş bırakılırsa tüm dahililere gelen aramalar kaydedilir.</div>
            </div>
            <div class="col-12">
                <hr>
                <h6 class="mb-1"><i class="bi bi-diagram-3 me-1"></i>SIP Trunk (dış hat)</h6>
                <p class="small text-muted mb-0">Trunk adı girildiğinde context ve Exten kullanılmaz; Asterisk dialplanına girilmeden <code>PJSIP/&lt;trunk&gt;/&lt;numara&gt;</code> kanalı doğrudan aranır. Dialplan uygulaması: kullanıcının dahilisi varsa <code>Dial</code> (önce ajan aranır, ajan cevaplayınca hedef trunk üzerinden aranır); dahili yoksa <code>Wait</code> (hedef doğrudan aranır). Trunk'ın Asterisk/FreePBX üzerinde tanımlı ve kayıtlı olması gerekir.</p>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="trunk_name">Trunk adı (PJSIP uç noktası)</label>
                <input type="text" class="form-control" id="trunk_name" name="trunk_name" value="<?= e($settings['trunk_name']) ?>" placeholder="Örn. proars-trunk">
                <div class="form-text">Boş = dahili modu. FreePBX'teki PJSIP trunk adıyla aynı olmalı.</div>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="trunk_prefix">Dış hat öneki</label>
                <input type="text" class="form-control" id="trunk_prefix" name="trunk_prefix" value="<?= e($settings['trunk_prefix']) ?>" placeholder="Örn. 9">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="trunk_host">SIP sunucu / registrar</label>
                <input type="text" class="form-control" id="trunk_host" name="trunk_host" value="<?= e($settings['trunk_host']) ?>" placeholder="Örn. sip.operator.com">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="trunk_user">SIP kullanıcı</label>
                <input type="text" class="form-control" id="trunk_user" name="trunk_user" value="<?= e($settings['trunk_user']) ?>" autocomplete="off">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="trunk_secret">SIP şifre <?php if ($hasTrunkSecret): ?><span class="badge bg-success">Kayıtlı</span><?php endif; ?></label>
                <input type="password" class="form-control" id="trunk_secret" name="trunk_secret" value="" autocomplete="new-password" placeholder="<?= $hasTrunkSecret ? 'Değiştirmek için yeni şifre yazın' : 'Şifre' ?>">
                <?php if ($hasTrunkSecret): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="clear_trunk_secret" name="clear_trunk_secret" value="1"><label class="form-check-label small" for="clear_trunk_secret">Kayıtlı şifreyi temizle</label></div><?php endif; ?>
            </div>
            <div class="col-12">
                <div class="form-text">SIP sunucu, kullanıcı ve şifre bilgileri kayıt/doğrulama içindir; trunk kaydı Asterisk/FreePBX tarafında yapılır. Arayan numarası yukarıdaki CallerID alanından alınır.</div>
            </div>
            <div class="col-12 d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Ayarları Kaydet</button>
                <button type="submit" name="action" value="test_connection" class="btn btn-outline-primary"><i class="bi bi-plug me-1"></i>Bağlantıyı Test Et</button>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4" id="outcomes">
    <div class="card-header"><i class="bi bi-tags me-2"></i>Kapanış Durumları</div>
    <div class="card-body">
        <p class="small text-muted">Durumlar silinmez; kullanımdan kaldırmak için "Aktif" seçeneğini kapatın. Yeni durum ekleyebilir ve mevcut durumları düzenleyebilirsiniz.</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Kod</th><th>Ad</th><th>Renk</th><th>Sıra</th><th>Aktif</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($outcomes as $o): ?>
                <tr>
                    <td><code><?= e($o['code']) ?></code></td>
                    <td><input type="text" class="form-control form-control-sm" name="label" form="outcomeForm<?= (int)$o['id'] ?>" value="<?= e($o['label']) ?>" maxlength="150" required></td>
                    <td>
                        <select class="form-select form-select-sm" name="badge" form="outcomeForm<?= (int)$o['id'] ?>">
                            <?php foreach ($badges as $bk => $bl): ?>
                            <option value="<?= e($bk) ?>" <?= $o['badge'] === $bk ? 'selected' : '' ?>><?= e($bl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td><input type="number" class="form-control form-control-sm" name="sort_order" form="outcomeForm<?= (int)$o['id'] ?>" value="<?= (int)$o['sort_order'] ?>" style="width:80px;"></td>
                    <td><input class="form-check-input" type="checkbox" name="is_active" form="outcomeForm<?= (int)$o['id'] ?>" value="1" <?= (int)$o['is_active'] === 1 ? 'checked' : '' ?>></td>
                    <td class="text-end">
                        <form method="POST" id="outcomeForm<?= (int)$o['id'] ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_outcome">
                            <input type="hidden" name="outcome_id" value="<?= (int)$o['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-check-lg"></i> Kaydet</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <hr>
        <form method="POST" class="row g-2 align-items-end">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_outcome">
            <div class="col-md-3">
                <label class="form-label small" for="new_code">Kod (isteğe bağlı)</label>
                <input type="text" class="form-control form-control-sm" id="new_code" name="code" placeholder="örn. teknik_destek">
            </div>
            <div class="col-md-4">
                <label class="form-label small" for="new_label">Yeni kapanış durumu adı</label>
                <input type="text" class="form-control form-control-sm" id="new_label" name="label" maxlength="150" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="new_badge">Renk</label>
                <select class="form-select form-select-sm" id="new_badge" name="badge">
                    <?php foreach ($badges as $bk => $bl): ?><option value="<?= e($bk) ?>"><?= e($bl) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small" for="new_sort">Sıra</label>
                <input type="number" class="form-control form-control-sm" id="new_sort" name="sort_order" value="60">
            </div>
            <div class="col-md-2">
                <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="new_active" name="is_active" value="1" checked><label class="form-check-label small" for="new_active">Aktif</label></div>
                <button type="submit" class="btn btn-sm btn-primary w-100"><i class="bi bi-plus-lg me-1"></i>Ekle</button>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4" id="extensions">
    <div class="card-header"><i class="bi bi-person-badge me-2"></i>Kullanıcı Dahilileri</div>
    <div class="card-body">
        <p class="small text-muted">Giden aramada kullanıcının dahili telefonu aranır; gelen aramada numara bu dahiliyle eşleştirilir. WebRTC telefon modülü kullanıcının <strong>SIP kullanıcı adı</strong> ve <strong>SIP şifresi</strong> ile santrale bağlanır. Şifreler şifreli saklanır ve gösterilmez.</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Kullanıcı</th><th>Dahili</th><th>SIP Kullanıcı Adı (WebRTC)</th><th>SIP Şifresi (opsiyonel)</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td>
                        <strong><?= e($u['full_name']) ?></strong>
                        <div class="small text-muted">@<?= e($u['username']) ?> · <?= e(roleLabel($u['role'])) ?></div>
                    </td>
                    <td>
                        <input type="text" class="form-control form-control-sm" name="extension" form="extForm<?= (int)$u['id'] ?>" value="<?= e($u['extension'] ?? '') ?>" placeholder="Örn. 101" maxlength="30" style="max-width:130px;">
                    </td>
                    <td>
                        <input type="text" class="form-control form-control-sm" name="sip_user" form="extForm<?= (int)$u['id'] ?>" value="<?= e($u['sip_user'] ?? '') ?>" placeholder="Örn. 101-pbx101" maxlength="100" autocomplete="off" style="max-width:190px;">
                    </td>
                    <td>
                        <input type="password" class="form-control form-control-sm" name="sip_secret" form="extForm<?= (int)$u['id'] ?>" value="" autocomplete="new-password" placeholder="<?= !empty($u['has_secret']) ? 'Kayıtlı · değiştirmek için yazın' : 'WebRTC için gerekli' ?>" style="max-width:220px;">
                    </td>
                    <td class="text-end">
                        <form method="POST" id="extForm<?= (int)$u['id'] ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save_user_extension">
                            <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                            <?php if (!empty($u['has_secret'])): ?><label class="small me-2"><input type="checkbox" name="clear_sip_secret" value="1"> Temizle</label><?php endif; ?>
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-check-lg"></i> Kaydet</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
