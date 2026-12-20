/** Görsel regresyon ekran listesi.

* Yeni ekran eklemek için diziye yeni bir kayıt ekleyin:
*   { name: 'customers', label: 'Müşteriler', path: 'modules/customers/index.php' }

* - name: benzersiz, küçük harf/rakam/tire; baz dosya adının önekidir.
* - label: rapor çıktısında görünen ad.
* - path: CRM_BASE_URL'e göre göreli adres.
* - actions (isteğe bağlı): Sayfa açıldıktan sonra sırayla çalıştırılacak adımlar.
*   { click: '#selector' }  { evaluate: 'JS code' }  { scrollTo: '#selector', block: 'center' }  { waitMs: 100 }
* - fixedDate (isteğe optionally): Takvim verisindeki bugün tarihini YYYY-MM-DD değerine sabitler.
* - mask (isteğe optionally): Ekran görüntüsinde maskelenecek CSS seçicileri.
*/

export const SCREENS = [
  {
    name: 'dashboard',
    label: 'Dashboard',
    path: 'dashboard.php',
  },
  { name: 'contracts', label: 'Sözleşmeler', path: 'modules/contracts/index.php' },
  { name: 'purchase', label: 'Satın Alma Talepleri', path: 'modules/purchase/index.php' },
  { name: 'purchase-analytics', label: 'Satın Alma Analitiği', path: 'modules/purchase/dashboard.php' },
  { name: 'vendors', label: 'Tedarikçi Yönetimi', path: 'modules/purchase/vendors.php' },
  { name: 'calendar', label: 'Takvim', path: 'modules/calendar/index.php' },
  {
    name: 'calendar-week',
    label: 'Takvim / Hafta',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "week"); });' },
    ],
  },
  {
    name: 'calendar-day',
    label: 'Takvim / Gün',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "day"); });' },
    ],
  },
  {
    name: 'calendar-agenda',
    label: 'Takvim / Ajanda',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "agenda"); });' },
      { waitMs: 500 },
    ],
  },
  { name: 'email-accounts', label: 'E-posta Hesap Ayarları', path: 'modules/email/accounts.php' },
  { name: 'role-admin-dashboard', label: 'Rol: Admin - Dashboard', path: 'dashboard.php' },
  { name: 'role-manager-dashboard', label: 'Rol: Manager - Dashboard', path: 'dashboard.php' },
  { name: 'role-user-dashboard', label: 'Rol: User - Dashboard', path: 'dashboard.php' },
  { name: 'role-admin-contracts', label: 'Rol: Admin - Contracts', path: 'modules/contracts/index.php' },
  { name: 'role-manager-contracts', label: 'Rol: Manager - Contracts', path: 'modules/contracts/index.php' },
  { name: 'role-user-contracts', label: 'Rol: User - Contracts', path: 'modules/contracts/index.php' },
  { name: 'role-portal-dashboard', label: 'Dashboard', path: 'dashboard.php' },
  { name: 'role-portal-contracts', label: 'Sözleşmeler', path: 'modules/contracts/index.php' },
  { name: 'role-portal-purchase', label: 'Satın Alma Talepleri', path: 'modules/purchase/index.php' },
  { name: 'role-portal-purchase-analytics', label: 'Satın Alma Analitiği', path: 'modules/purchase/dashboard.php' },
  { name: 'role-portal-vendors', label: 'Tedarikçi Yönetimi', path: 'modules/purchase/vendors.php' },
  { name: 'role-portal-calendar', label: 'Takvim', path: 'modules/calendar/index.php' },
  {
    name: 'role-portal-calendar-week',
    label: 'Takvim / Hafta',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "week"); });' },
    ],
  },
  {
    name: 'role-portal-calendar-day',
    label: 'Takvim / Gün',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "day"); });' },
    ],
  },
  {
    name: 'role-portal-calendar-agenda',
    label: 'Takvim / Ajanda',
    path: 'modules/calendar/index.php',
    actions: [
      { evaluate: 'var ps = ["month", "week", "day", "agenda", "form"].forEach(function(v) { var p = document.getElementById("panel-" + v); if (p) p.hidden = (v !== "agenda"); });' },
    ],
  },
  { name: 'role-portal-email-accounts', label: 'E-posta Hesap Ayarları', path: 'modules/email/accounts.php' },
  {
    name: 'email-index',
    label: 'E-posta Listesi',
    path: 'modules/email/index.php',
    actions: [
      { waitMs: 500 },
      { evaluate: "var buttons = document.querySelectorAll('[data-move-folder],[data-folder-action]'); if (buttons.length > 0) { buttons[0].scrollIntoView({block: 'center'}); }" }',
      { evaluate: "document.querySelector('input[name="search"]').scrollIntoView({block: 'center'});" }',
    ],
  },
  {
    name: 'email-compose',
    label: 'E-posta Yazdır',
    path: 'modules/email/compose.php',
    actions: [
      { waitMs: 500 },
      { evaluate: "document.querySelector('[data-attach-btn]').scrollIntoView({block: 'center'});" }',
    ],
  },
];