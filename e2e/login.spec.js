const { test, expect } = require('@playwright/test');

test('login with valid credentials reaches dashboard', async ({ page }) => {
  await page.goto('index.php');
  await page.fill('input[name="username"]', process.env.CRM_TEST_USER || 'admin');
  await page.fill('input[name="password"]', process.env.CRM_TEST_PASS || 'admin');
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(/dashboard/i, { timeout: 10000 });
});
