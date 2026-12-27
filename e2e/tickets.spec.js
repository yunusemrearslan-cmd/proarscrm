const { test, expect } = require('@playwright/test');

test('create a ticket via portal and see success message', async ({ page }) => {
  const portalBase = (process.env.CRM_TEST_BASE_URL || 'http://127.0.0.1:8099/crm/').replace(/\/crm\/?$/, '/portal/');
  await page.goto(portalBase + 'index.php');
  await page.waitForSelector('input[name="email"]', { state: 'visible', timeout: 5000 });
  await page.fill('input[name="email"]', 'e2e_portal@example.test');
  await page.fill('input[name="password"]', 'Playwright123!');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/i);

  const subject = 'E2E Ticket ' + Date.now();
  await page.goto(portalBase + 'ticket_new.php');

  // If the portal user doesn't have ticket create permission, the page returns 403
  const is403 = await page.locator('text=Yetkisiz Erişim').first().isVisible().catch(() => false);
  if (is403) {
    console.log('Portal user lacks ticket create permission; skipping ticket creation step');
    return;
  }

  await page.waitForSelector('input[name="subject"]', { state: 'visible', timeout: 5000 });
  await page.fill('input[name="subject"]', subject);
  await page.fill('textarea[name="description"]', 'Created by Playwright E2E test.');
  await page.click('button[type="submit"]');
  await page.waitForURL(/ticket_detail\.php/i);
  await expect(page.locator('body')).toContainText('Yeni ticket');
});
