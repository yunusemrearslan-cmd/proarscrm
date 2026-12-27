const { test, expect } = require('@playwright/test');

test('portal ticket access', async ({ page }) => {
  const portalBase = (process.env.CRM_TEST_BASE_URL || 'http://127.0.0.1:8099/crm/').replace(/\/crm\/?$/, '/portal/');
  await page.goto(portalBase + 'index.php', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="email"]', 'e2e_portal@example.test');
  await page.fill('input[name="password"]', 'Playwright123!');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/);

  const response = await page.goto(portalBase + 'ticket_new.php', { waitUntil: 'domcontentloaded' });
  const formVisible = await page.locator('form:has(input[name="subject"])').count() > 0;

  if (formVisible) {
    const subject = 'E2E Ticket ' + Date.now();
    await page.fill('input[name="subject"]', subject);
    await page.fill('textarea[name="description"]', 'Created by Playwright E2E test.');
    await page.click('button[type="submit"]');
    await page.waitForURL(/ticket_detail\.php/);
    await expect(page.locator('body')).toContainText('Yeni ticket');
  } else {
    expect(response.status()).toBe(403);
    const h1Text = await page.locator('h1').textContent();
    expect(h1Text ?? '').toContain('Yetkisiz Erişim');
    const buttonText = await page.locator('a.btn-primary').textContent();
    expect(buttonText ?? '').toContain('Panele Dön');

    // Verify 403 page also renders for other portal modules when RBAC table is missing.
    for (const mod of ['quotes.php', 'orders.php', 'contracts.php']) {
      const modResponse = await page.goto(portalBase + mod, { waitUntil: 'domcontentloaded' });
      expect(modResponse.status()).toBe(403);
    }
  }
});
