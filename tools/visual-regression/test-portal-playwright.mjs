#!/usr/bin/env node
/**
 * Müşteri portalı Playwright tarayıcı testi
 *
 * Akış: portal girişi -> profil güncelleme -> ticket listesi/detayı/not ekleme
 * -> CRM'den portal rolü kaydetme -> rol geçmişini geri alma.
 * Geçici CRM yöneticisi, müşteri, portal kullanıcısı ve ticket fixture'ı
 * portal-playwright-fixtures.php ile oluşturulur ve sonunda silinir.
 *
 * Kullanım:
 *   CRM_BASE_URL=http://127.0.0.1:8095/crm/ \
 *   CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_test \
 *   CRM_DB_USER=qa_user CRM_DB_PASS=QaPass123 \
 *   npm run check:portal
 */

import { chromium } from 'playwright-core';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const FIXTURE_SCRIPT = path.join(__dirname, 'portal-playwright-fixtures.php');

const normalizeBase = (value) => value.trim().replace(/\/+$/, '') + '/';
const CRM_BASE_URL = normalizeBase(process.env.CRM_BASE_URL || 'http://localhost:8080/crm/');

function derivePortalBase(crmBase) {
  const url = new URL(crmBase);
  if (!url.pathname.endsWith('/crm/')) {
    return '';
  }
  url.pathname = url.pathname.replace(/\/crm\/$/, '/portal/');
  return url.href;
}

const PORTAL_BASE_URL = process.env.PORTAL_BASE_URL
  ? normalizeBase(process.env.PORTAL_BASE_URL)
  : derivePortalBase(CRM_BASE_URL);

if (!PORTAL_BASE_URL) {
  console.error('HATA: Portal adresi türetilemedi. CRM_BASE_URL /crm/ ile bitmeli veya PORTAL_BASE_URL verilmeli.');
  process.exit(2);
}

let passed = 0;
let failed = 0;
const failures = [];
const pageErrors = [];

function check(name, condition, detail = '') {
  if (condition) {
    passed++;
    console.log(`[PASS] ${name}`);
    return;
  }
  failed++;
  const message = name + (detail ? ` — ${detail}` : '');
  failures.push(message);
  console.error(`[FAIL] ${message}`);
  throw new Error(message);
}

function runFixture(action, fixture = null) {
  const args = [FIXTURE_SCRIPT, action];
  if (fixture) {
    args.push(Buffer.from(JSON.stringify(fixture), 'utf8').toString('base64'));
  }
  try {
    const output = execFileSync(process.env.PHP_BIN || 'php', args, {
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    return output.trim() ? JSON.parse(output.trim()) : {};
  } catch (err) {
    const stderr = err.stderr ? String(err.stderr).trim() : '';
    throw new Error(`Fixture ${action} başarısız: ${stderr || err.message}`);
  }
}

async function launchBrowser() {
  const channel = process.env.CHROME_CHANNEL ?? 'chrome';
  try {
    return await chromium.launch({ channel, headless: true });
  } catch {
    return await chromium.launch({ headless: true });
  }
}

function watchPage(page, label) {
  page.on('pageerror', (err) => pageErrors.push(`${label}: ${err.message}`));
  page.on('response', (response) => {
    if (response.status() < 500) {
      return;
    }
    const url = response.url();
    if (url.startsWith(CRM_BASE_URL) || url.startsWith(PORTAL_BASE_URL)) {
      pageErrors.push(`${label}: HTTP ${response.status()} ${url}`);
    }
  });
}

async function submitForm(page, locator) {
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15000 }),
    locator.click(),
  ]);
}

async function main() {
  let fixture = null;
  let browser = null;

  try {
    fixture = runFixture('setup');
    console.log(`Fixture: customer=${fixture.customerId} portal=${fixture.portalEmail} admin=${fixture.adminUsername}`);

    browser = await launchBrowser();
    const portalContext = await browser.newContext({
      viewport: { width: 1366, height: 900 },
      locale: 'tr-TR',
    });
    const portalPage = await portalContext.newPage();
    watchPage(portalPage, 'portal');

    // 1) Portal girişi
    await portalPage.goto(new URL('index.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    await portalPage.fill('#email', fixture.portalEmail);
    await portalPage.fill('#password', fixture.portalPassword);
    await Promise.all([
      portalPage.waitForURL((url) => /\/dashboard\.php$/.test(url.pathname), { timeout: 15000 }),
      portalPage.locator('button[type="submit"]').click(),
    ]);
    check(
      'Portal girişi dashboard sayfasını açar',
      (await portalPage.content()).includes(`Hoş geldiniz, ${fixture.customerName}`),
      portalPage.url()
    );

    // 2) Profil güncelleme
    const updatedName = `${fixture.portalFullName} Updated`;
    const updatedCompany = `${fixture.customerName} Updated`;
    await portalPage.goto(new URL('profile.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    await portalPage.fill('input[name="full_name"]', updatedName);
    await portalPage.fill('input[name="company_name"]', updatedCompany);
    await submitForm(portalPage, portalPage.locator('form button', { hasText: 'Kaydet' }).first());
    check(
      'Portal profili güncellenir',
      (await portalPage.content()).includes('Profil bilgileriniz güncellendi.')
        && (await portalPage.inputValue('input[name="full_name"]')) === updatedName
        && (await portalPage.inputValue('input[name="company_name"]')) === updatedCompany
    );

    // 3) Ticket listesi, detayı ve not ekleme
    const noteText = `QA PW note ${fixture.suffix}`;
    await portalPage.goto(new URL('tickets.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    const ticketsBody = await portalPage.content();
    check(
      'Portal ticket listesi fixture ticket kaydını gösterir',
      ticketsBody.includes(fixture.ticketNo) && ticketsBody.includes(fixture.ticketSubject)
    );
    await Promise.all([
      portalPage.waitForURL(
        (url) => url.pathname.endsWith('/ticket_detail.php') && url.searchParams.get('id') === String(fixture.ticketId),
        { timeout: 15000 }
      ),
      portalPage.locator(`a[href="ticket_detail.php?id=${fixture.ticketId}"]`).first().click(),
    ]);
    const detailBody = await portalPage.content();
    check(
      'Ticket detayı açılır',
      detailBody.includes(fixture.ticketNo) && detailBody.includes(fixture.ticketSubject)
    );
    await portalPage.fill('textarea[name="message"]', noteText);
    await submitForm(portalPage, portalPage.getByRole('button', { name: 'Not Ekle' }));
    check(
      'Ticket detayına not eklenir',
      (await portalPage.content()).includes('Not eklendi.')
        && (await portalPage.content()).includes(noteText)
    );

    // 4) CRM admin ile portal rolü kaydetme
    const crmContext = await browser.newContext({
      viewport: { width: 1366, height: 900 },
      locale: 'tr-TR',
    });
    const crmPage = await crmContext.newPage();
    watchPage(crmPage, 'crm');

    await crmPage.goto(new URL('index.php', CRM_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    await crmPage.fill('#username', fixture.adminUsername);
    await crmPage.fill('#password', fixture.adminPassword);
    await Promise.all([
      crmPage.waitForURL((url) => /\/dashboard\.php$/.test(url.pathname), { timeout: 15000 }),
      crmPage.click('#loginBtn'),
    ]);
    check('CRM admin girişi dashboard sayfasını açar', (await crmPage.content()).includes('Kontrol Paneli'));

    const portalAdminUrl = new URL(
      `modules/customers/portal.php?customer_id=${fixture.customerId}`,
      CRM_BASE_URL
    ).href;
    await crmPage.goto(portalAdminUrl, { waitUntil: 'domcontentloaded' });
    const roleSelect = crmPage.locator('select[name="role"]');
    check('Portal rol seçimi mevcut editor rolünü gösterir', (await roleSelect.inputValue()) === 'editor');
    await roleSelect.selectOption('viewer');
    await submitForm(crmPage, crmPage.getByRole('button', { name: 'Güncelle' }));
    check(
      'Portal rolü viewer olarak kaydedilir',
      (await crmPage.content()).includes('Portal hesabı güncellendi.')
        && (await crmPage.locator('select[name="role"]').inputValue()) === 'viewer'
    );

    await portalPage.goto(new URL('profile.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    check(
      'Viewer rolü portal profilini salt okunur yapar',
      (await portalPage.content()).includes('Rolünüz profil bilgilerini değiştirmeye izin vermiyor.')
        && !(await portalPage.locator('input[name="full_name"]').isEditable())
    );

    // 5) Rol geçmişini geri alma
    await crmPage.goto(new URL('modules/settings/portal_roles.php', CRM_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    const historyRow = crmPage.locator('tbody tr')
      .filter({ hasText: fixture.portalEmail })
      .filter({ hasText: 'Kullanıcı rolü' })
      .first();
    await historyRow.waitFor({ state: 'visible', timeout: 15000 });
    const historyText = await historyRow.innerText();
    check(
      'user_role geçmiş kaydı Portal Rolleri sayfasında görünür',
      historyText.includes('Yetkili Kullanıcı → Görüntüleyici') && historyText.includes('Aktif'),
      historyText
    );

    crmPage.once('dialog', (dialog) => dialog.accept());
    await Promise.all([
      crmPage.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15000 }),
      historyRow.getByRole('button', { name: 'Geri al' }).click(),
    ]);
    const revertedRow = crmPage.locator('tbody tr')
      .filter({ hasText: fixture.portalEmail })
      .filter({ hasText: 'Kullanıcı rolü' })
      .first();
    const revertedBody = await crmPage.content();
    const revertedText = await revertedRow.innerText();
    check(
      'user_role geçmiş kaydı geri alınır',
      revertedBody.includes('Kullanıcı rolü önceki hâline döndürüldü.') && revertedText.includes('Geri alındı')
    );

    await crmPage.goto(portalAdminUrl, { waitUntil: 'domcontentloaded' });
    check(
      'Geri alma portal rolünü editor yapar',
      (await crmPage.locator('select[name="role"]').inputValue()) === 'editor'
    );

    await portalPage.goto(new URL('profile.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    check(
      'Geri alma sonrası portal profili yeniden düzenlenebilir',
      (await portalPage.locator('input[name="full_name"]').isEditable())
        && (await portalPage.getByRole('button', { name: 'Kaydet' }).count()) === 1
    );

    check('Tarayıcıda sayfa hatası veya sunucu hatası yok', pageErrors.length === 0, pageErrors.join(' | '));
  } catch (err) {
    if (failed === 0) {
      failed++;
      const message = `runner error: ${err.message}`;
      failures.push(message);
      console.error(`[FAIL] ${message}`);
    }
  } finally {
    if (browser) {
      await browser.close().catch(() => {});
    }
    if (fixture) {
      try {
        runFixture('cleanup', fixture);
      } catch (err) {
        failed++;
        failures.push(err.message);
        console.error(`[FAIL] ${err.message}`);
      }
    }
  }

  console.log('\n=== PORTAL PLAYWRIGHT TESTİ ÖZETİ ===');
  console.log(`Geçen: ${passed}`);
  console.log(`Başarısız: ${failed}`);
  console.log(`Toplam: ${passed + failed}`);
  if (failed > 0) {
    console.log('Başarısız kontroller:');
    for (const failure of failures) {
      console.log(` - ${failure}`);
    }
    process.exit(1);
  }
  process.exit(0);
}

main();
