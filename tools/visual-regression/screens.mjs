/** Görsel regresyon ekran listesi.

* Yeni ekran eklemek için diziye yeni bir kayıt ekleyin:
*   { name: 'customers', label: 'Müşteriler', path: 'modules/customers/index.php' }

* - name: benzersiz, küçük harf/rakam/tire; baz dosya adının önekidir.
* - label: rapor çıktısında görünen ad.
* - path: CRM_BASE_URL'e göre göreli adres.
* - actions (isteğe bağlı): Sayfa açıldıktan sonra sırayla çalıştırılacak adımlar.
*   { click: '#selector' }  { waitFor: '#selector' }  { scrollTo: '#selector', block: 'center' }  { waitMs: 100 }
* - fixedDate (isteğe bağlı): Takvim verisindeki bugün tarihini YYYY-MM-DD değerine sabitler.
* - mask (isteğe bağlı): Ekran görüntüsünde maskelenecek CSS seçicileri.
*/
const CALENDAR_FIXED_DATE = '2026-12-18';

/**
 * Portal rol bazlı erişim testleri.
 * - admin: tüm modüller manage
 * - manager: çekirdek CRM modülleri manage, diğerleri view
 * - user: çekirdek CRM modülleri manage, diğerleri view (rapor/ayar/kullanıcı hariç)
 * - adminOnly: crm.reports, crm.users, crm.settings, crm.audit, crm.integrations, crm.commission, crm.kvkk
 * Her ekran, CRM_TEST_USER ortam değişkeniyle login olur.
 * Test, sayfa status'u (200/403) ve role-göre görünen UI elemanlarını kontrol eder.
*/
export const SCREENS = [
  {
    name: 'dashboard',
    label: 'Dashboard',
    path: 'dashboard.php',
    mask: [
      '.page-header .page-subtitle',
      '.kpi-card[data-dash-card="kpi-total"] .kpi-top .chip',
      '[data-dash-card="chart-volume"] .chart-sub',
    ],
  },
  { name: 'contracts', label: 'Sözleşmeler', path: 'modules/contracts/index.php' },
  { name: 'purchase', label: 'Satın Alma Talepleri', path: 'modules/purchase/index.php' },
  { name: 'purchase-analytics', label: 'Satın Alma Analitiği', path: 'modules/purchase/dashboard.php' },
  { name: 'vendors', label: 'Tedarikçi Yönetimi', path: 'modules/purchase/vendors.php' },
  { name: 'calendar', label: 'Takvim', path: 'modules/calendar/index.php', fixedDate: CALENDAR_FIXED_DATE },
  {
    name: 'calendar-week',
    label: 'Takvim / Hafta',
    path: 'modules/calendar/index.php',
    fixedDate: CALENDAR_FIXED_DATE,
    actions: [
      { click: 'button[data-view="week"]' },
      { click: '#btnPrev' },
      { waitFor: '#panel-week:not([hidden]) .week-col' },
    ],
  },
  {
    name: 'calendar-day',
    label: 'Takvim / Gün',
    path: 'modules/calendar/index.php',
    fixedDate: CALENDAR_FIXED_DATE,
    actions: [
      { click: 'button[data-view="week"]' },
      { click: '#btnPrev' },
      { click: 'button[data-view="day"]' },
      { waitFor: '#panel-day:not([hidden]) .day-grid-card' },
    ],
  },
  {
    name: 'calendar-agenda',
    label: 'Takvim / Ajanda',
    path: 'modules/calendar/index.php',
    fixedDate: CALENDAR_FIXED_DATE,
    actions: [
      { click: 'button[data-view="agenda"]' },
      { waitFor: '#panel-agenda:not([hidden]) #agendaBody tr' },
    ],
  },
  {
    name: 'email-accounts',
    label: 'E-posta Hesap Ayarları',
    path: 'modules/email/accounts.php',
    mask: [
      '.email-account-card .email-account-meta .row-line[data-field="last-check"]',
      '.email-account-card .email-account-meta .row-line[data-field="status"]',
    ],
  },

  /** Rol bazlı erişim testleri. */
  {
    name: 'role-admin-dashboard',
    label: 'Rol: Admin - Dashboard',
    path: 'dashboard.php',
    mask: [
      '.page-header .page-subtitle',
      '.kpi-card[data-dash-card="kpi-total"] .kpi-top .chip',
    ],
    actions: [
      { waitFor: '.page-header .page-subtitle' },
    ],
  },
  {
    name: 'role-manager-dashboard',
    label: 'Rol: Manager - Dashboard',
    path: 'dashboard.php',
    mask: [
      '.page-header .page-subtitle',
    ],
    actions: [
      { waitFor: '.page-header .page-subtitle' },
    ],
  },
  {
    name: 'role-user-dashboard',
    label: 'Rol: User - Dashboard',
    path: 'dashboard.php',
    mask: [],
    actions: [
      { waitFor: '.page-header .page-subtitle' },
    ],
  },
  {
    name: 'role-admin-contracts',
    label: 'Rol: Admin - Contracts',
    path: 'modules/contracts/index.php',
    mask: [],
    actions: [
      { waitFor: 'table' },
    ],
  },
  {
    name: 'role-manager-contracts',
    label: 'Rol: Manager - Contracts',
    path: 'modules/contracts/index.php',
    mask: [],
    actions: [
      { waitFor: 'table' },
    ],
  },
  {
    name: 'role-user-contracts',
    label: 'Rol: User - Contracts',
    path: 'modules/contracts/index.php',
    mask: [],
    actions: [
      { waitFor: 'table' },
    ],
  },
];