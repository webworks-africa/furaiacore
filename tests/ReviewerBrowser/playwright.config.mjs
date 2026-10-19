import { defineConfig } from '@playwright/test';
export default defineConfig({
  testDir: '.',
  testMatch: 'reviewer.spec.mjs',
  timeout: 20000,
  expect: { timeout: 5000 },
  globalTimeout: 180000,
  workers: 1,
  retries: 0,
  forbidOnly: true,
  reporter: [['list'], ['./acceptance-reporter.mjs']],
  use: {
    browserName: 'chromium',
    headless: true,
    serviceWorkers: 'block',
    trace: 'off',
    screenshot: 'off',
    video: 'off',
    actionTimeout: 5000,
    navigationTimeout: 10000,
  },
});
