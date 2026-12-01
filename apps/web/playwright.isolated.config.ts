import { defineConfig } from '@playwright/test';

/** Isolated browser suite. Run through scripts/e2e-isolated.sh only; guard.ts aborts for any non-isolated target. */
export default defineConfig({
  testDir: 'e2e/isolated',
  testMatch: /.*\.spec\.ts/,
  globalSetup: './e2e/isolated/guard.ts',
  fullyParallel: false,
  workers: 1,
  timeout: 90_000,
  expect: { timeout: 15_000 },
  reporter: [['list'], ['json', { outputFile: 'test-results/e2e-isolated.json' }]],
  outputDir: 'test-results/isolated-artifacts',
  use: {
    baseURL: process.env.E2E_BASE_URL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    viewport: { width: 1366, height: 768 },
  },
  // Uses an installed browser channel (default Microsoft Edge); set PLAYWRIGHT_CHANNEL=chrome to use Chrome instead.
  projects: [{ name: 'chromium', use: { browserName: 'chromium', channel: process.env.PLAYWRIGHT_CHANNEL ?? 'msedge' } }],
});
