const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.goto('index.php');
  await page.fill('input[name="username"]', process.env.CRM_TEST_USER || 'admin');
  await page.fill('input[name="password"]', process.env.CRM_TEST_PASS || 'admin');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/i);
});

test('calls page loads', async ({ page }) => {
  await page.goto('modules/calls/index.php');
  await expect(page.locator('body')).toBeVisible();
});