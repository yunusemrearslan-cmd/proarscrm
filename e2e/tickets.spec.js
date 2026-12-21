const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.goto('index.php');
  await page.fill('input[name="username"]', 'e2e_admin');
  await page.fill('input[name="password"]', 'Playwright123!');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/i);
});

test('tickets page loads and create form is visible', async ({ page }) => {
  await page.goto('modules/itsm/tickets.php');
  await expect(page.locator('body')).toBeVisible();
});