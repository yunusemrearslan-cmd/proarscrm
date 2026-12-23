<?php
/**
 * Proars CRM - Müşteri Ekle/Düzenle (Dinamik Form)
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$canManage = canAccessModule('crm.customers', 'manage');
$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$customer = null;
$pageTitle = 'Yeni Müşteri';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$editId]);
    $customer = $stmt->fetch();
    if (!$customer) {
        setFlashMessage('Müşteri bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/customers/index.php');
    }
    
    // Yetkilileri çek
    $stmtContacts = $pdo->prepare("SELECT * FROM customer_contacts WHERE customer_id = ? ORDER BY id ASC");
    $stmtContacts->execute([$editId]);
    $contacts = $stmtContacts->fetchAll();
    
    $pageTitle = 'Müşteri Düzenle';
} else {
    $contacts = [];
}

$customerType = $customer['customer_type'] ?? 'corporate';

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-<?= $customer ? 'gear' : 'plus' ?> me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-9">
        <form method="POST" action="save.php">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $editId ?>">

            <!-- Müşteri Tipi Seçimi -->
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-person-badge me-2"></i>Müşteri Tipi</div>
                <div class="card-body">
                    <div class="d-flex gap-4">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="customer_type" id="typeCorporate" value="corporate" <?= $customerType === 'corporate' ? 'checked' : '' ?> onchange="toggleCustomerType()">
                            <label class="form-check-label fw-medium" for="typeCorporate">
                                <i class="bi bi-building me-1"></i> Tüzel Kişi (Firma)
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="customer_type" id="typeIndividual" value="individual" <?= $customerType === 'individual' ? 'checked' : '' ?> onchange="toggleCustomerType()">
                            <label class="form-check-label fw-medium" for="typeIndividual">
                                <i class="bi bi-person me-1"></i> Gerçek Kişi
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tüzel Kişi Alanları -->
            <div class="card mb-4" id="corporateFields" style="display: <?= $customerType === 'corporate' ? 'block' : 'none' ?>;">
                <div class="card-header"><i class="bi bi-building me-2"></i>Firma Bilgileri</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Firma Ünvanı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="company_name" id="companyName" value="<?= e($customer['company_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Vergi Dairesi</label>
                            <input type="text" class="form-control" name="tax_office" value="<?= e($customer['tax_office'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Vergi No</label>
                            <input type="text" class="form-control" name="tax_no" value="<?= e($customer['tax_no'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Gerçek Kişi Alanları -->
            <div class="card mb-4" id="individualFields" style="display: <?= $customerType === 'individual' ? 'block' : 'none' ?>;">
                <div class="card-header"><i class="bi bi-person me-2"></i>Kişisel Bilgiler</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Ad <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="first_name" id="firstName" value="<?= e($customer['first_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Soyad <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="last_name" id="lastName" value="<?= e($customer['last_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">TC Kimlik No</label>
                            <input type="text" class="form-control" name="tc_no" maxlength="11" value="<?= e($customer['tc_no'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Ortak Alanlar -->
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-geo-alt me-2"></i>İletişim Bilgileri</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Adres</label>
                            <textarea class="form-control" name="address" rows="2"><?= e($customer['address'] ?? '') ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">İl</label>
                            <input type="text" class="form-control" name="city" value="<?= e($customer['city'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">İlçe</label>
                            <input type="text" class="form-control" name="district" value="<?= e($customer['district'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Telefon</label>
                            <input type="text" class="form-control" name="phone" value="<?= e($customer['phone'] ?? '') ?>">
                        </div>
                        <div class="col-md-12">
                            <label class="form-label">E-posta</label>
                            <input type="email" class="form-control" name="email" value="<?= e($customer['email'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Yetkili Kişiler -->
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <div><i class="bi bi-people me-2"></i>Yetkili Kişiler</div>
                    <?php if ($canManage): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addContactRow()"><i class="bi bi-plus-lg me-1"></i>Yeni Yetkili Ekle</button>
                    <?php endif; ?>
                </div>
                <div class="card-body" id="contactsContainer">
                    <?php if (empty($contacts)): ?>
                        <!-- Varsayılan 1 satır (Boş) -->
                        <div class="row g-3 contact-row mb-3 pb-3 border-bottom align-items-end">
                            <?php $uid = uniqid(); ?>
                            <input type="hidden" name="contacts[uid][]" value="<?= $uid ?>">
                            <div class="col-md-1 text-center pb-2">
                                <label class="form-label d-block small mb-2" title="Öncelikli Kişi">Öncelikli</label>
                                <div class="form-check d-flex justify-content-center mb-0">
                                    <input class="form-check-input" type="radio" name="primary_contact_uid" value="<?= $uid ?>" checked>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Adı Soyadı</label>
                                <input type="text" class="form-control" name="contacts[name_surname][]">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Görevi</label>
                                <input type="text" class="form-control" name="contacts[title][]">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Mail Adresi</label>
                                <input type="email" class="form-control" name="contacts[email][]">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Telefonu</label>
                                <input type="text" class="form-control" name="contacts[phone][]">
                            </div>
                            <?php if ($canManage): ?>
                            <div class="col-md-1">
                                <button type="button" class="btn btn-outline-danger btn-sm w-100" onclick="removeContactRow(this)"><i class="bi bi-trash"></i></button>
                            </div>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <?php foreach ($contacts as $contact): ?>
                            <?php $uid = uniqid(); ?>
                            <div class="row g-3 contact-row mb-3 pb-3 border-bottom align-items-end">
                                <input type="hidden" name="contacts[uid][]" value="<?= $uid ?>">
                                <div class="col-md-1 text-center pb-2">
                                    <label class="form-label d-block small mb-2" title="Öncelikli Kişi">Öncelikli</label>
                                    <div class="form-check d-flex justify-content-center mb-0">
                                        <input class="form-check-input" type="radio" name="primary_contact_uid" value="<?= $uid ?>" <?= $contact['is_primary'] ? 'checked' : '' ?>>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Adı Soyadı</label>
                                    <input type="text" class="form-control" name="contacts[name_surname][]" value="<?= e($contact['name_surname']) ?>">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Görevi</label>
                                    <input type="text" class="form-control" name="contacts[title][]" value="<?= e($contact['title'] ?? '') ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Mail Adresi</label>
                                    <input type="email" class="form-control" name="contacts[email][]" value="<?= e($contact['email'] ?? '') ?>">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Telefonu</label>
                                    <input type="text" class="form-control" name="contacts[phone][]" value="<?= e($contact['phone'] ?? '') ?>">
                                </div>
                                <?php if ($canManage): ?>
                                <div class="col-md-1">
                                    <button type="button" class="btn btn-outline-danger btn-sm w-100" onclick="removeContactRow(this)"><i class="bi bi-trash"></i></button>
                                </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Notlar -->
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-sticky me-2"></i>Notlar</div>
                <div class="card-body">
                    <textarea class="form-control" name="notes" rows="3" placeholder="Müşteri hakkında özel notlar..."><?= e($customer['notes'] ?? '') ?></textarea>
                </div>
            </div>

            <div class="text-end">
                <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
                <?php if ($canManage): ?>
                <button type="submit" class="btn btn-app btn-lg"><i class="bi bi-check-lg me-2"></i>Kaydet</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php
$pageScripts = <<<'JS'
<script>
function toggleCustomerType() {
    var isCorporate = document.getElementById('typeCorporate').checked;
    document.getElementById('corporateFields').style.display = isCorporate ? 'block' : 'none';
    document.getElementById('individualFields').style.display = isCorporate ? 'none' : 'block';
}
JS;
if ($canManage) {
$pageScripts .= <<<'JS'
function addContactRow() {
    var uid = 'u_' + Math.random().toString(36).substr(2, 9);
    var html = `
        <div class="row g-3 contact-row mb-3 pb-3 border-bottom align-items-end">
            <input type="hidden" name="contacts[uid][]" value="${uid}">
            <div class="col-md-1 text-center pb-2">
                <label class="form-label d-block small mb-2" title="Öncelikli Kişi">Öncelikli</label>
                <div class="form-check d-flex justify-content-center mb-0">
                    <input class="form-check-input" type="radio" name="primary_contact_uid" value="${uid}">
                </div>
            </div>
            <div class="col-md-3">
                <label class="form-label">Adı Soyadı</label>
                <input type="text" class="form-control" name="contacts[name_surname][]">
            </div>
            <div class="col-md-2">
                <label class="form-label">Görevi</label>
                <input type="text" class="form-control" name="contacts[title][]">
            </div>
            <div class="col-md-3">
                <label class="form-label">Mail Adresi</label>
                <input type="email" class="form-control" name="contacts[email][]">
            </div>
            <div class="col-md-2">
                <label class="form-label">Telefonu</label>
                <input type="text" class="form-control" name="contacts[phone][]">
            </div>
            <div class="col-md-1">
                <button type="button" class="btn btn-outline-danger btn-sm w-100" onclick="removeContactRow(this)"><i class="bi bi-trash"></i></button>
            </div>
        </div>
    `;
    document.getElementById('contactsContainer').insertAdjacentHTML('beforeend', html);
}

function removeContactRow(btn) {
    var row = btn.closest('.contact-row');
    row.remove();
}
JS;
}
$pageScripts .= "\n</script>";

require_once INCLUDES_PATH . 'footer.php';
?>
