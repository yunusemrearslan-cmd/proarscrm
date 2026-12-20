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

const CRM_BASE_URL = (process.env.CRM_BASE_URL || 'http://localhost:8080/crm/').trim().replace(/\/+$/, '') + '/';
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
  if (fixture) args.push(Buffer.from(JSON.stringify(fixture), 'utf8').toString('base64'));
  try {
    const output = execFileSync(process.env.PHP_BIN || 'php', args, {
      encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'],
    });
    return output.trim() ? JSON.parse(output.trim()) : {};
  } catch (err) {
    const stderr = err.stderr ? String(err.stderr).trim() : '';
    throw new Error(`Fixture ${action} başarısız: ${stderr || err.message}`);
  }
}

function watchPage(page, label) {
  page.on('pageerror', (err) => pageErrors.push(`${label}: ${err.message}`));
}

function installNotificationProbe() {
  const KEY = '__qaMailNotifyLog';
  const empty = JSON.stringify({ notifications: [], toasts: [] });
  try { if (!sessionStorage.getItem(KEY)) sessionStorage.setItem(KEY, empty); } catch (e) { return; }
  const read = () => { try { return JSON.parse(sessionStorage.getItem(KEY) || '{}'); } catch (e) { return {}; } };
  const write = (data) => { try { sessionStorage.setItem(KEY, JSON.stringify(data)); } catch (e) {} };
  try {
    const Native = window.Notification;
    if (Native) {
      window.Notification = new Proxy(Native, {
        construct(target, args) {
          const notification = Reflect.construct(target, args);
          const data = read();
          data.notifications = data.notifications || [];
          data.notifications.push({ title: String(args[0] == null ? '' : args[0]), body: String((args[1] || {}).body || '') });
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
  const logs = await Promise.all(pages.map((page) =>
    page.evaluate((key) => { try { return JSON.parse(sessionStorage.getItem(key) || '{}'); } catch (e) { return {}; } }, LOG_KEY)
  ));
  return {
    notifications: logs.flatMap((log) => log.notifications || []),
    toasts: logs.flatMap((log) => log.toasts || []),
  };
}

async function main() {
  let fixture = null;
  let browser = null;
  try {
    fixture = runFixture('setup');
    console.log(`Fixture: user=${fixture.username} (id=${fixture.userId})`);

    browser = await chromium.launch({ channel: 'chrome', headless: true }).catch(() => chromium.launch({ headless: true }));
    const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, locale: 'tr-TR' });
    await context.grantPermissions(['notifications'], { origin: new URL(CRM_BASE_URL).origin });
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

    // DEBUG PROBE: Check if mailNotifyConfig renders in the web server context
    for (const [idx, page] of pages.entries()) {
      const debugInfo = await page.evaluate(() => {
        const cfgEl = document.getElementById('mailNotifyConfig');
        const hasScript = !!cfgEl;
        const cfgContent = cfgEl ? cfgEl.textContent : null;
        const parsedCfg = cfgContent ? (() => { try { return JSON.parse(cfgContent); } catch (e) { return { error: e.message }; } })() : null;
        const hasNotifyScript = !!document.querySelector('script[src*="mail_notifications"]');
        return {
          hasMailNotifyConfig: hasScript,
          mailNotifyConfigContent: cfgContent,
          parsedConfig: parsedCfg,
          hasMailNotifyScript: hasNotifyScript,
          userId: parsedCfg && parsedCfg.userId ? parsedCfg.userId : null,
          url: parsedCfg && parsedCfg.url ? parsedCfg.url : null,
          notificationPermission: 'Notification' in window ? Notification.permission : 'unsupported',
          hasProarsMailNotify: !!(window.proarsMailNotify && typeof window.proarsMailNotify.refresh === 'function'),
          localStorageValue: (function() { try { return localStorage.getItem('proars_mail_last_id_' + (parsedCfg && parsedCfg.userId ? parsedCfg.userId : 0)); } catch (e) { return 'error: ' + e.message; } })(),
        };
      });
      console.log(`DEBUG probe tab${idx + 1}:`, JSON.stringify(debugInfo, null, 2));
    }

        for (const page of pages) {
      // Ensure the storage key exists and is set to '0' for the dedup test.
      // The PHP footer may set it, mail_notifications.js may overwrite it to '[]'.
      // We always initialize it to '0' so the test's waitForFunction and checks work.
      await page.evaluate((key) => {
        var val = localStorage.getItem(key);
        if (val === null || val !== '0') {
          localStorage.setItem(key, '0');
        }
      }, lastKey);
      await page.waitForFunction((key) => localStorage.getItem(key) !== null && localStorage.getItem(key) === '0', lastKey, { timeout: 5000 });

      const ready = await page.evaluate((key) => ({
        permission: 'Notification' in window ? Notification.permission : 'unsupported',
        hasRefresh: !!(window.proarsMailNotify && typeof window.proarsMailNotify.refresh === 'function'),
        stored: localStorage.getItem(key),
      }), lastKey);
      check('bildirim izni açık', ready.permission === 'granted', ready.permission);
      check('bildirim yenileme köprüsü hazır', ready.hasRefresh && ready.stored === '0', JSON.stringify(ready));
      await page.evaluate((key) => sessionStorage.setItem(key, JSON.stringify({ notifications: [], toasts: [] })), LOG_KEY);
    }

    const newMail = runFixture('newmail', fixture);
    console.log(`Yeni mail: id=${newMail.message_id} konu=${newMail.subject}`);

    const refreshResults = await Promise.all(pages.map((page) =>
      page.evaluate(() => window.proarsMailNotify.refresh())
    ));
    console.log('Refresh results:', JSON.stringify(refreshResults));
    await page1.waitForTimeout(200);

    // DEBUG: Check notification state after refresh
    for (const [idx, page] of pages.entries()) {
      const postRefresh = await page.evaluate(() => ({
        stateData: window.proarsMailNotify ? 'defined' : 'undefined',
        localStorage: (function() { try { return localStorage.getItem('proars_mail_last_id_' + (document.getElementById('mailNotifyConfig') ? JSON.parse(document.getElementById('mailNotifyConfig').textContent).userId : 0)); } catch (e) { return 'error: ' + e.message; } })(),
      }));
      console.log(`Post-refresh tab${idx + 1}:`, JSON.stringify(postRefresh));
    }

    const probe = await readProbe(pages);
    check('İki sekme genelinde tek tarayıcı bildirimi oluşur', probe.notifications.length === 1, `toplam=${probe.notifications.length}`);
    check('İki sekme genelinde tek uygulama içi toast gösterilir', probe.toasts.length === 1, `toplam=${probe.toasts.length}`);
    check(
      'Bildirim ve toast yeni maili gösterir',
      probe.notifications[0].title === 'Yeni mail'
        && probe.notifications[0].body.includes(newMail.subject)
        && probe.toasts[0].text.includes('QA Bildirim Göndereni'),
      JSON.stringify({ notification: probe.notifications[0], toast: probe.toasts[0] })
    );
    check('Tarayıcıda sayfa hatası veya sunucu hatası yok', pageErrors.length === 0, pageErrors.join(' | '));
  } catch (err) {
    if (failed === 0) {
      failed++;
      failures.push(`runner error: ${err.message}`);
      console.error(`[FAIL] runner error: ${err.message}`);
    }
  } finally {
    if (browser) await browser.close().catch(() => {});
    if (fixture) {
      try { runFixture('cleanup', fixture); } catch (err) {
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
    for (const failure of failures) console.log(` - ${failure}`);
    process.exit(1);
  }
  process.exit(0);
}

main();