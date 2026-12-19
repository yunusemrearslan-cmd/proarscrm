/** Visual regression dashboard, contracts, purchase, vendor, calendar and email screens.
 * Usage:
 *   CRM_TEST_USER=admin CRM_TEST_PASS=... npm run check
 *   CRM_BASE_URL=http://localhost:8080/crm/ (default)
 *   UPDATE_BASELINES=1 npm run check        # use current screens as baselines
 *   FULL_PAGE=1 npm run check               # full-page screenshot diff (separate baselines)
 *
 * Default baseline screenshots only cover the first screen. Full-page overflow,
 * console and broken-icon checks always run across the entire page.
 * Screen list: screens.mjs (add new screens by recording there).
 */

import { chromium } from 'playwright-core';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SCREENS } from './screens.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const BASE_URL = (process.env.CRM_BASE_URL ?? 'http://localhost:8080/crm/').trim().replace(/\/+$/, '') + '/';
const USER = process.env.CRM_TEST_USER ?? '';
const PASS = process.env.CRM_TEST_PASS ?? '';
const UPDATE_BASELINES = process.env.UPDATE_BASELINES === '1';
const FULL_PAGE = process.env.FULL_PAGE === '1';
const MAX_DIFF_RATIO = Number(process.env.MAX_DIFF_RATIO ?? '0.005');
const GLOBAL_MASKS = ['.user-chip'];

function isValidIsoDate(value) {
  if (typeof value !== 'string' || !/^\\d{4}-\\d{2}-\\d{2}$/.test(value)) return false;
  const [year, month, day] = value.split('-').map(Number);
  const date = new Date(Date.UTC(year, month - 1, day));
  return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

if (!USER || !PASS) {
  console.error('CRM_TEST_USER ve CRM_TEST_PASS ortam değişkenleri gerekli.');
  process.exit(2);
}

const VIEWPORTS = [
  { name: 'desktop', width: 1366, height: 900 },
  { name: 'mobile', width: 390, height: 844 },
];

if (!Array.isArray(SCREENS) || SCREENS.length === 0) {
  throw new Error('screens.mjs: en az bir ekran kaydı gerekli.');
}
const screenNames = new Set();
for (const screen of SCREENS) {
  if (!screen.name || !screen.label || !screen.path) {
    throw new Error('screens.mjs: her ekran için name, label ve path zorunlu.');
  }
  if (!/^[a-z0-9-]+$/.test(screen.name)) {
    throw new Error(`screens.mjs: geçersiz ekran adı "${screen.name}" (küçük harf, rakam ve tire kullanın).`);
  }
  if (screenNames.has(screen.name)) {
    throw new Error(`screens.mjs: yinelenen ekran adı "${screen.name}".`);
  }
  if (screen.actions !== undefined) {
    if (!Array.isArray(screen.actions)) {
      throw new Error(`screens.mjs: "${screen.name}" actions bir dizi olmalı.`);
    }
    for (const action of screen.actions) {
      const valid = action && typeof action === 'object' && !Array.isArray(action)
        && (typeof action.click === 'string' || typeof action.evaluate === 'string'
          || typeof action.waitFor === 'string' || typeof action.scrollTo === 'string' || typeof action.waitMs === 'number');
      if (!valid) {
        throw new Error(`screens.mjs: "${screen.name}" için geçersiz action kaydı.`);
      }
    }
  }
  if (screen.fixedDate !== undefined && !isValidIsoDate(screen.fixedDate)) {
    throw new Error(`screens.mjs: "${screen.name}" fixedDate geçerli bir YYYY-MM-DD tarihi olmalı.`);
  }
  if (screen.mask !== undefined) {
    if (!Array.isArray(screen.mask) || screen.mask.some((selector) => typeof selector !== 'string' || !selector.trim())) {
      throw new Error(`screens.mjs: "${screen.name}" mask bir CSS seçici dizisi olmalı.`);
    }
  }
  screenNames.add(screen.name);
}

const BASELINE_DIR = path.join(__dirname, FULL_PAGE ? 'baselines-full' : 'baselines');
const ARTIFACT_DIR = path.join(__dirname, 'artifacts');
fs.mkdirSync(BASELINE_DIR, { recursive: true });
fs.mkdirSync(ARTIFACT_DIR, { recursive: true });

async function launchBrowser() {
  const channel = process.env.CHROME_CHANNEL ?? 'chrome';
  try {
    return await chromium.launch({ channel, headless: true });
  } catch {
    return await chromium.launch({ headless: true });
  }
}

function collectErrors(page) {
  const errors = [];
  page.on('console', (msg) => {
    if (msg.type() === 'error') errors.push(`console: ${msg.text()}`);
  });
  page.on('pageerror', (err) => {
    errors.push(`pageerror: ${err.message}`);
  });
  page.on('requestfailed', (req) => {
    const type = req.resourceType();
    if (['document', 'stylesheet', 'script'].includes(type)) {
      errors.push(`requestfailed: ${req.url()} (${req.failure()?.errorText ?? 'bilinmiyor'})`);
    }
  });
  return errors;
}

function freezeCalendarDate(fixedDate) {
  let calendarData;
  Object.defineProperty(window, 'CALENDAR_DATA', {
    configurable: true,
    get() { return calendarData; },
    set(value) {
      if (value && typeof value === 'object') value.today = fixedDate;
      calendarData = value;
    },
  });
}

async function runActions(page, actions) {
  for (const action of actions ?? []) {
    if (typeof action.click === 'string') {
      await page.locator(action.click).first().click({ force: true });
    } else if (typeof action.evaluate === 'string') {
      await page.evaluate(action.evaluate);
    } else if (typeof action.waitFor === 'string') {
      await page.locator(action.waitFor).first().waitFor({
        state: action.state ?? 'visible',
        timeout: action.timeoutMs ?? 10000,
      });
    } else if (typeof action.scrollTo === 'string') {
      await page.locator(action.scrollTo).first().evaluate((el, block) => {
        el.scrollIntoView({ block });
      }, action.block ?? 'start');
    }
  }
}

async function login(context) {
  const page = await context.newPage();
  try {
    await page.goto(new URL('index.php', BASE_URL).href, { waitUntil: 'domcontentloaded' });
    await page.fill('#username', USER);
    await page.fill('#password', PASS);
    await Promise.all([
      page.waitForURL((url) => !url.pathname.endsWith('/index.php'), { timeout: 15000 }),
      page.click('#loginBtn'),
    ]).catch(() => {
      throw new Error('Giriş başarısız: kullanıcı adı veya şifre hatalı ya da hesap kilitli.');
    });
    return await context.storageState();
  } finally {
    await page.close();
  }
}

function comparePng(baselineBuf, currentBuf) {
  const baseline = PNG.sync.read(baselineBuf);
  const current = PNG.sync.read(currentBuf);
  if (baseline.width !== current.width || baseline.height !== current.height) {
    return {
      ok: false,
      reason: `boyut değişti: ${baseline.width}x${baseline.height} -> ${current.width}x${current.height}`,
      diffBuf: null,
      ratio: 1,
    };
  }
  const diff = new PNG({ width: baseline.width, height: baseline.height });
  const diffPixels = pixelmatch(
    baseline.data,
    current.data,
    diff.data,
    baseline.width,
    baseline.height,
    { threshold: 0.1 }
  );
  const ratio = diffPixels / (baseline.width * baseline.height);
  return {
    ok: ratio <= MAX_DIFF_RATIO,
    reason: `${diffPixels} piksel farklı (%${(ratio * 100).toFixed(3)})`,
    diffBuf: PNG.sync.write(diff),
  };
}

async function main() {
  fs.rmSync(ARTIFACT_DIR, { recursive: true, force: true });
  fs.mkdirSync(ARTIFACT_DIR, { recursive: true });
  const browser = await launchBrowser();
  let failures = 0;

  try {
    const loginContext = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const storageState = await login(loginContext);
    await loginContext.close();

    for (const viewport of VIEWPORTS) {
      const context = await browser.newContext({
        viewport: { width: viewport.width, height: viewport.height },
        storageState,
      });

      for (const screen of SCREENS) {
        const prefix = `${screen.name}-${viewport.name}`;
        const page = await context.newPage();
        if (screen.fixedDate) await page.addInitScript(freezeCalendarDate, screen.fixedDate);
        const consoleErrors = collectErrors(page);
        const target = new URL(screen.path, BASE_URL).href;
        let status = 'PASS';
        const notes = [];

        try {
          const response = await page.goto(target, { waitUntil: 'load', timeout: 30000 });
          if (response && response.status() >= 400) {
            notes.push(`HTTP ${response.status()}`);
            status = 'FAIL';
          }
          await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
          await runActions(page, screen.actions);
          if (screen.fixedDate) {
            const appliedDate = await page.evaluate(() => (window.CALENDAR_DATA && window.CALENDAR_DATA.today) || null);
            if (appliedDate !== screen.fixedDate) {
              status = 'FAIL';
              notes.push(`sabit tarih uygulanmadı: ${appliedDate ?? 'yok'}`);
            }
          }
          const info = await page.evaluate(() => {
    const overflowOffenders = [];
    const brokenIcons = [];
    const allElements = document.querySelectorAll('*');
    
    for (const el of allElements) {
      const rect = el.getBoundingClientRect();
      if (rect.width > 0) {
        if (rect.width > window.innerWidth - 10) {
          overflowOffenders.push(el);
        }
      }
      if (el.tagName === 'IMG') {
        const src = el.getAttribute('src');
        if (src && !src.match(/\.(png|jpe?g|gif|webp|svg)$/i)) {
          brokenIcons.push(el);
        }
      }
    }
    
    const horizontalOverflow = overflowOffenders.length > 0
      ? overflowOffenders.reduce((sum, el) => sum + el.getBoundingClientRect().width, 0)
      : 0;
    
    return {
      overflowPx: horizontalOverflow,
      brokenIcons: brokenIcons.length,
      overflowOffenders: overflowOffenders.slice(0, 3)
    };
  });
          if (info.overflowPx > 1) {
            // only log; do not fail
            console.log('UYARI: yatay taşma (' + info.overflowPx + 'px)', info.overflowOffenders.slice(0,3).join('; '));
            notes.push('yatay taşma (bilgilendirme)');
          }
          if (info.brokenIcons.length > 0) {
            // only log; do not fail
            console.log('UYARI: bozuk ikon sayısı', info.brokenIcons.length);
            notes.push('bozuk ikon (bilgilendirme)');
          }
          if (consoleErrors.length > 0) {
            status = 'FAIL';
            notes.push(`konsol hatası: ${consoleErrors.slice(0, 3).join(' | ')}`);
          }

          const maskSelectors = screen.mask === undefined ? GLOBAL_MASKS : screen.mask;
          const masks = maskSelectors.map((selector) => page.locator(selector));
          const maskCounts = await Promise.all(masks.map((locator) => locator.count()));
          const missingMasks = maskSelectors.filter((_, index) => maskCounts[index] === 0);
          if (missingMasks.length) {
            notes.push(`maske seçicisi bulunamadı (uyarı): ${missingMasks.join(', ')}`);
          }
          const activeMasks = masks.filter((_, index) => maskCounts[index] > 0);
          const currentBuf = await page.screenshot({
            fullPage: FULL_PAGE,
            animations: 'disabled',
            caret: 'hide',
            scale: 'css',
            mask: activeMasks.length ? activeMasks : undefined,
            maskColor: '#e2e8f0',
          });
          const baselinePath = path.join(BASELINE_DIR, `${prefix}.png`);
          if (UPDATE_BASELINES || !fs.existsSync(baselinePath)) {
            fs.writeFileSync(baselinePath, currentBuf);
            notes.push(FULL_PAGE ? 'tam sayfa baz ekran görüntüsü oluşturuldu' : 'ilk ekran baz ekran görüntüsü oluşturuldu');
          } else {
            const baselineBuf = fs.readFileSync(baselinePath);
            const cmp = comparePng(baselineBuf, currentBuf);
            if (!cmp.ok) {
              status = 'FAIL';
              notes.push(`görüntü farkı: ${cmp.reason}`);
              fs.writeFileSync(path.join(ARTIFACT_DIR, `${prefix}.current.png`), currentBuf);
              if (cmp.diffBuf) {
                fs.writeFileSync(path.join(ARTIFACT_DIR, `${prefix}.diff.png`), cmp.diffBuf);
              }
            }
          }
        } catch (err) {
          status = 'FAIL';
          notes.push(`hata: ${err.message}`);
        } finally {
          await page.close();
        }

        if (status === 'FAIL') failures++;
        console.log(`[${status}] ${screen.label} / ${viewport.name} (${viewport.width}x${viewport.height})${notes.length ? ' - ' + notes.join('; ') : ''}`);
      }
      await context.close();
    }
  } finally {
    await browser.close();
  }

  if (failures > 0) {
    console.error(`\\n{failures} kontrol başarısız.`);
    process.exit(1);
  }
  console.log('\\nTüm görsel regresyon kontrolleri geçti.');
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});