const { test, expect } = require('@playwright/test');

test.beforeEach(async ({ page }) => {
  await page.goto('index.php');
  await page.fill('input[name="username"]', process.env.CRM_TEST_USER || 'admin');
  await page.fill('input[name="password"]', process.env.CRM_TEST_PASS || 'admin');
  await page.click('button[type="submit"]');
  await page.waitForURL(/dashboard/i);
});

test('tickets page loads and create form is visible', async ({ page }) => {
  await page.goto('modules/itsm/tickets.php');
  await expect(page.locator('form, .btn-primary, button').first()).toBeVisible();
});