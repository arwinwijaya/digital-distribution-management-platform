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
  // scripts/e2e-isolated.sh sets E2E_RUN_DIR so every run writes its OWN reports next to its manifest; a report left by an
  // earlier run can then never be mistaken for the current one. Without it (manual use) the legacy location is kept.
  reporter: process.env.E2E_RUN_DIR
    ? [['list'], ['json', { outputFile: `${process.env.E2E_RUN_DIR}/results.json` }], ['junit', { outputFile: `${process.env.E2E_RUN_DIR}/junit.xml` }]]
    : [['list'], ['json', { outputFile: 'test-results/e2e-isolated.json' }]],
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
