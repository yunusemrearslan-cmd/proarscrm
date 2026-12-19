#!/usr/bin/env node
/**
 * E-posta bildirim dedupe Playwright tarayıcı testi
 *
 * İki e-posta sekmesi açar, iki sekmede aynı anda yeni mail bildirimi tetikler
 * ve iki sekme genelinde yalnızca bir tarayıcı bildirimi ile bir uygulama içi
 * toast gösterildiğini doğrular.
 *
 * Kullanım:
 *   CRM_BASE_URL=http://127.0.0.1:8080/crm/ npm run check:notifications
 *
 * Test geçici bir kullanıcı ve mail oluşturur; yalnızca test/QA veritabanına
 * karşı çalıştırılmalıdır.
 */

import { chromium } from 'playwright-core';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const FIXTURE_SCRIPT = path.join(__dirname, 'mail-notifications-fixtures.php');

const normalizeBase = (value) => value.trim().replace(/\/+$/, '') + '/';
const CRM_BASE_URL = normalizeBase(process.env.CRM_BASE_URL || 'http://localhost:8080/crm/');
const ORIGIN = new URL(CRM_BASE_URL).origin;
const LOG_KEY = '__qaMailNotifyLog';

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
    if (response.status() < 500) return;
    const url = response.url();
    if (url.startsWith(CRM_BASE_URL)) {
      pageErrors.push(`${label}: HTTP ${response.status()} ${url}`);
    }
  });
}

function installNotificationProbe() {
  const KEY = '__qaMailNotifyLog';
  const empty = JSON.stringify({ notifications: [], toasts: [] });
  try {
    if (!sessionStorage.getItem(KEY)) sessionStorage.setItem(KEY, empty);
  } catch (e) {
    return;
  }
  const read = () => {
    try { return JSON.parse(sessionStorage.getItem(KEY) || '{}'); } catch (e) { return {}; }
  };
  const write = (data) => {
    try { sessionStorage.setItem(KEY, JSON.stringify(data)); } catch (e) {}
  };
  try {
    const Native = window.Notification;
    if (Native) {
      window.Notification = new Proxy(Native, {
        construct(target, args) {
          const notification = Reflect.construct(target, args);
          const data = read();
          data.notifications = data.notifications || [];
          data.notifications.push({
            title: String(args[0] == null ? '' : args[0]),
            body: String((args[1] || {}).body || ''),
          });
          write(data);
          return notification;
        },
      });
    }
  } catch (e) {}
  const seen = new WeakSet();
  const recordToast = (node) => {
    if (!node || seen.has(node)) return;
    seen.add(node);
    const data = read();
    data.toasts = data.toasts || [];
    data.toasts.push({ text: (node.textContent || '').trim() });
    write(data);
  };
  new MutationObserver((mutations) => {
    for (const mutation of mutations) {
      for (const node of mutation.addedNodes) {
        if (node.nodeType !== 1) continue;
        if (node.matches && node.matches('.mail-notify-toast')) recordToast(node);
        if (node.querySelectorAll) node.querySelectorAll('.mail-notify-toast').forEach(recordToast);
      }
    }
  }).observe(document.documentElement || document, { childList: true, subtree: true });
}

async function readProbe(pages) {
  const logs = await Promise.all(pages.map((page) => page.evaluate((key) => {
    try { return JSON.parse(sessionStorage.getItem(key) || '{}'); } catch (e) { return {}; }
  }, LOG_KEY)));
  const notifications = logs.flatMap((log) => log.notifications || []);
  const toasts = logs.flatMap((log) => log.toasts || []);
  const perTab = logs.map((log, index) => ({
    tab: index + 1,
    notifications: (log.notifications || []).length,
    toasts: (log.toasts || []).length,
  }));
  return { notifications, toasts, perTab };
}

async function main() {
  let fixture = null;
  let browser = null;

  try {
    fixture = runFixture('setup');
    console.log(`Fixture: user=${fixture.username} (id=${fixture.userId})`);

    browser = await launchBrowser();
    const context = await browser.newContext({
      viewport: { width: 1366, height: 900 },
      locale: 'tr-TR',
    });
    await context.grantPermissions(['notifications'], { origin: ORIGIN });
    await context.addInitScript(installNotificationProbe);

    const page1 = await context.newPage();
    watchPage(page1, 'tab1');
    await page1.goto(new URL('index.php', CRM_BASE_URL).href, { waitUntil: 'domcontentloaded' });
    await page1.fill('#username', fixture.username);
    await page1.fill('#password', fixture.password);
    await Promise.all([
      page1.waitForURL((url) => /\/dashboard\.php$/.test(url.pathname), { timeout: 15000 }),
      page1.click('#loginBtn'),
    ]);

    const emailUrl = new URL('modules/email/index.php?folder=inbox', CRM_BASE_URL).href;
    await page1.goto(emailUrl, { waitUntil: 'load' });
    const page2 = await context.newPage();
    watchPage(page2, 'tab2');
    await page2.goto(emailUrl, { waitUntil: 'load' });
    const pages = [page1, page2];
    const lastKey = `proars_mail_last_id_${fixture.userId}`;

    for (let index = 0; index < pages.length; index++) {
      const page = pages[index];
      const label = `tab${index + 1}`;
      await page.waitForFunction((key) => localStorage.getItem(key) !== null, lastKey, { timeout: 15000 });
      const ready = await page.evaluate((key) => ({
        permission: 'Notification' in window ? Notification.permission : 'unsupported',
        hasRefresh: !!(window.proarsMailNotify && typeof window.proarsMailNotify.refresh === 'function'),
        stored: localStorage.getItem(key),
      }), lastKey);
      check(`${label}: bildirim izni açık`, ready.permission === 'granted', ready.permission);
      check(`${label}: bildirim yenileme köprüsü hazır`, ready.hasRefresh && ready.stored === '0', JSON.stringify(ready));
      await page.evaluate((key) => sessionStorage.setItem(key, JSON.stringify({ notifications: [], toasts: [] })), LOG_KEY);
    }

    const newMail = runFixture('newmail', fixture);
    console.log(`Yeni mail: id=${newMail.message_id} konu=${newMail.subject}`);

    // İki sekmeden de aynı anda yenileme tetikle (poll / görünürlük / sync yarışını temsil eder).
    await Promise.all(pages.flatMap((page) => [
      page.evaluate(() => window.proarsMailNotify.refresh()),
      page.evaluate(() => window.proarsMailNotify.refresh()),
    ]));
    await page1.waitForTimeout(200);

    const probe = await readProbe(pages);
    const detail = `sekmeler=${JSON.stringify(probe.perTab)}`;
    check(
      'İki sekme genelinde tek tarayıcı bildirimi oluşur',
      probe.notifications.length === 1,
      `toplam=${probe.notifications.length} ${detail}`
    );
    check(
      'İki sekme genelinde tek uygulama içi toast gösterilir',
      probe.toasts.length === 1,
      `toplam=${probe.toasts.length} ${detail}`
    );
    check(
      'Bildirim ve toast yeni maili gösterir',
      probe.notifications[0].title === 'Yeni mail'
        && probe.notifications[0].body.includes(newMail.subject)
        && probe.toasts[0].text.includes(newMail.subject),
      JSON.stringify({ notification: probe.notifications[0], toast: probe.toasts[0] })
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

  console.log('\n=== E-POSTA BİLDİRİM TESTİ ÖZETİ ===');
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
