const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './e2e',
  timeout: 30000,
  workers: 1,
  globalSetup: './e2e/global-setup.js',
  use: {
    baseURL: process.env.CRM_TEST_BASE_URL || 'http://127.0.0.1:8099/crm/',
    headless: true,
  },
  projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});