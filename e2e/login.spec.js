const { test, expect } = require('@playwright/test');

test('login with valid credentials reaches dashboard', async ({ page }) => {
  await page.goto('index.php');
  await page.waitForSelector('input[name="username"]', { state: 'visible', timeout: 10000 });
  await page.fill('input[name="username"]', 'e2e_admin');
  await page.fill('input[name="password"]', 'Playwright123!');
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(/dashboard/i, { timeout: 10000 });
});
