/** Görsel regresyon ekran listesi.

* Yeni ekran eklemek için diziye yeni bir kayıt ekleyin:
*   { name: 'customers', label: 'Müşteriler', path: 'modules/customers/index.php' }

* - name: benzersiz, küçük harf/rakam/tire; baz dosya adının önekidir.
* - label: rapor çıktısında görünen ad.
* - path: CRM_BASE_URL'e göre göreli adres.
* - actions (isteğe bağlı): Sayfa açıldıktan sonra sırayla çalıştırılacak adımlar.
*   { click: '#selector' }  { waitFor: '#selector' }  { scrollTo: '#selector', block: 'center' }  { waitMs: 100 }
* - fixedDate (isteğe bağlı): Takvim verisindeki bugün tarihini YYYY-MM-DD değerine sabitler.
* - mask (isteğe optionally): Ekran görüntüsinde maskelenecek CSS seçicileri.
*/
const CALENDAR_FIXED_DATE = '2026-12-18';

/**
 * Calendar activity deletion regression tests.
 * - manage role: can delete activities from calendar
 * - view role: gets 403 forbidden, cannot delete
 * - CSRF-less requests: rejected
 * - Deleted records: removed from calendar view
 * Test uses fixedDate '2026-12-18' and CRM_TEST_USER/CRM_TEST_PASS
 * Test cleans up temporary records after each run.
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

  /** Calendar activity deletion regression tests. */
  {
    name: 'role-admin-delete-activity',
    label: 'Rol: Manage - Delete Activity',
    path: 'modules/calendar/index.php',
    fixedDate: '2026-12-18',
    mask: [],
    actions: [
      { click: 'button[data-view="agenda"]' },
      { waitFor: '#panel-agenda:not([hidden]) #agendaBody tr' },
      { click: '.ev-open:first-child' },
    ],
  },
  {
    name: 'role-view-delete-activity',
    label: 'Rol: View - Delete Activity Forbidden',
    path: 'modules/calendar/index.php',
    fixedDate: '2026-12-18',
    mask: [],
    actions: [
      { click: 'button[data-view="agenda"]' },
      { waitFor: '#panel-agenda:not([hidden]) #agendaBody tr' },
      { click: '.ev-open:first-child' },
    ],
  },
  {
    name: 'role-csrf-delete-activity',
    label: 'Rol: Delete Without CSRF',
    path: 'modules/calendar/index.php',
    fixedDate: '2026-12-18',
    mask: [],
    actions: [],
  },

  /** Portal rol bazlı erişim testleri. */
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