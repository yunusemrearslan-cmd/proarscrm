const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.goto('index.php');
  await page.waitForSelector('input[name="username"]', { state: 'visible', timeout: 10000 });
  await page.fill('input[name="username"]', 'e2e_admin');
  await page.fill('input[name="password"]', 'Playwright123!');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/i);
});

test('calls page loads', async ({ page }) => {
  await page.goto('modules/calls/index.php');
  await expect(page.locator('body')).toBeVisible();
});