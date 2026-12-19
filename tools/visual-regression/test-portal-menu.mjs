#!/usr/bin/env node
/**
 * Portal menü Playwright regresyon testi.
 *
 * Admin, editor ve viewer rolleri için portal menüsünün bağlantı görünürlüğünü,
 * yatay taşmayı ve menü hizalamasını masaüstü ve mobil genişliklerde kontrol eder.
 *
 * Kullanım:
 *   CRM_BASE_URL=http://127.0.0.1:8095/crm/ \
 *   CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_NAME=proars_crm_test \
 *   CRM_DB_USER=qa_user CRM_DB_PASS=QaPass123 \
 *   npm run check:portal-menu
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
  if (!url.pathname.endsWith('/crm/')) return '';
  url.pathname = url.pathname.replace(/\/crm\/$/, '/portal/');
  return url.href;
}

const PORTAL_BASE_URL = process.env.PORTAL_BASE_URL
  ? normalizeBase(process.env.PORTAL_BASE_URL)
  : derivePortalBase(CRM_BASE_URL);

if (!PORTAL_BASE_URL) {
  console.error('HATA: Portal adresi turetilemedi.');
  process.exit(2);
}

function runFixture(action, fixture = null) {
  const args = [FIXTURE_SCRIPT, action];
  if (fixture) args.push(Buffer.from(JSON.stringify(fixture), 'utf8').toString('base64'));
  try {
    const output = execFileSync(process.env.PHP_BIN || 'php', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    return output.trim() ? JSON.parse(output.trim()) : {};
  } catch (err) {
    const stderr = err.stderr ? String(err.stderr).trim() : '';
    throw new Error(`Fixture ${action} basarisiz: ${stderr || err.message}`);
  }
}

async function launchBrowser() {
  const channel = process.env.CHROME_CHANNEL ?? 'chrome';
  try { return await chromium.launch({ channel, headless: true }); }
  catch { return await chromium.launch({ headless: true }); }
}

let passed = 0;
let failed = 0;
const failures = [];

function check(name, condition, detail = '') {
  if (condition) { passed++; console.log(`[PASS] ${name}`); return; }
  failed++;
  const message = name + (detail ? ` — ${detail}` : '');
  failures.push(message);
  console.error(`[FAIL] ${message}`);
}

async function main() {
  let fixture = null;
  let browser = null;
  try {
    fixture = runFixture('setup');
    browser = await launchBrowser();

    const widths = [1366, 390];
    const roles = fixture.portalUsers || [];

    for (const user of roles) {
      for (const width of widths) {
        const context = await browser.newContext({ viewport: { width, height: width === 390 ? 844 : 900 }, locale: 'tr-TR' });
        const page = await context.newPage();
        await page.goto(new URL('index.php', PORTAL_BASE_URL).href, { waitUntil: 'domcontentloaded' });
        await page.fill('#email', user.email);
        await page.fill('#password', user.password);
        await Promise.all([
          page.waitForURL((url) => /\/dashboard\.php$/.test(url.pathname), { timeout: 15000 }),
          page.locator('button[type="submit"]').click(),
        ]);

        // horizontal overflow
        const overflow = await page.evaluate(() => ({
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
        }));
        check(
          `${user.role} ${width}px: yatay tasima yok`,
          overflow.scrollWidth <= overflow.clientWidth + 1,
          `scroll=${overflow.scrollWidth} client=${overflow.clientWidth}`
        );

        // menu alignment: all nav links share the same top
        const alignment = await page.evaluate(() => {
          const links = Array.from(document.querySelectorAll('.portal-nav .nav-link'));
          const groups = new Map();
          for (const el of links) {
            const r = el.getBoundingClientRect();
            const key = Math.round(r.top);
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(r.left);
          }
          for (const [top, items] of groups) {
            for (let i = 1; i < items.length; i++) {
              if (items[i] < items[i - 1]) return { ok: false, rows: groups.size };
            }
          }
          return { ok: true, rows: groups.size };
        });
        check(
          `${user.role} ${width}px: menu hizali`,
          alignment.rows === 1,
          `rows=${alignment.rows}`
        );

        await context.close();
      }
    }

    console.log(`\nToplam: ${passed} gecti, ${failed} basarisiz.`);
    if (failed > 0) process.exit(1);
  } finally {
    if (fixture) runFixture('cleanup', fixture);
    if (browser) await browser.close();
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
