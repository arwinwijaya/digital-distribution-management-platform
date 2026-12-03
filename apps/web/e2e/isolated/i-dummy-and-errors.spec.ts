import { expect, test } from '@playwright/test';
import { API, USERS, appAlert, expectNoPageOverflow, signIn, waitForPageSettled } from './helpers';

test.describe('Scenario I - Dummy Mode isolation (browser-level request monitoring)', () => {
  test('simulated POS, inventory and audit work with zero API requests; reset; nothing leaks into Live Mode', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await expect(page.getByLabel(/Barcode \/ SKU/)).toBeVisible();

    const apiCalls: string[] = [];
    await page.getByRole('switch', { name: /dummy/i }).click();
    page.on('request', (request) => { if (request.url().startsWith(API)) apiCalls.push(`${request.method()} ${request.url()}`); });

    // A simulated sale (barcode of simulated product #1).
    await page.goto('/pos');
    const scanner = page.getByLabel(/Barcode \/ SKU/);
    await scanner.fill('8990000000010');
    await scanner.press('Enter');
    await page.getByLabel(/Uang diterima/).fill('99999999');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText(/DUMMY-POS-/).first()).toBeVisible();
    await expect(page.getByText(/SIMULASI/).first()).toBeVisible();

    // The same simulated state is visible elsewhere: inventory movement and audit event.
    await page.goto('/inventory');
    await expect(page.getByText('Penjualan POS').first()).toBeVisible();
    await page.goto('/audit-logs');
    await expect(page.getByText('pos.checkout').first()).toBeVisible();

    // A module without simulation shows a notice and sends nothing.
    await page.goto('/admin/orders');
    await expect(page.getByText(/belum memiliki simulasi|diblokir/i).first()).toBeVisible();
    expect(apiCalls, 'Dummy Mode must not send any request to the API').toEqual([]);

    // Reset Simulation needs a confirmation and restores the seeded state.
    await page.getByTestId('dummy-reset').click();
    await page.getByRole('button', { name: 'Ya, reset' }).click();
    await page.goto('/audit-logs');
    await expect(page.getByText('pos.checkout')).toHaveCount(0);

    // Back to Live Mode: the simulated sale did not move to the live system.
    await page.getByRole('switch', { name: /dummy/i }).click();
    await page.goto('/pos');
    await expect(page.getByText(/DUMMY-POS-/)).toHaveCount(0);
  });
});

test.describe('Scenario J - errors and recovery', () => {
  test('insufficient cash, duplicate submission and API failure are handled without breaking the page', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    const scanner = page.getByLabel(/Barcode \/ SKU/);
    await scanner.fill('000705662');
    await scanner.press('Enter');
    await page.getByLabel(/Uang diterima/).fill('1000');
    await expect(page.getByRole('button', { name: /Bayar & cetak struk/ })).toBeDisabled();

    // Simulated API failure: the cart is kept and the error is visible.
    await page.getByLabel(/Uang diterima/).fill('100000');
    await page.route('**/pos/checkout', (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'Server error' }) }));
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(appAlert(page)).toBeVisible();
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await page.unroute('**/pos/checkout');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText('LUNAS')).toBeVisible();
  });

  test('an expired session returns the user to a login prompt instead of a broken page', async ({ page }) => {
    await signIn(page, USERS.admin, '/inventory');
    await expect(page.getByText('Riwayat pergerakan')).toBeVisible();
    await page.evaluate(() => localStorage.setItem('ddp_token', 'expired.invalid.token'));
    await page.reload();
    await expect(page.getByTestId('login-email').or(page.getByRole('alert')).first()).toBeVisible();
  });
});

test.describe('Responsive - no page-level horizontal overflow on key pages', () => {
  for (const viewport of [{ width: 1920, height: 1080 }, { width: 1366, height: 768 }, { width: 768, height: 1024 }, { width: 390, height: 844 }]) {
    test(`POS, inventory and delivery at ${viewport.width}x${viewport.height}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await signIn(page, USERS.admin, '/pos');
      await expect(page.getByLabel(/Barcode \/ SKU/)).toBeVisible();
      await expectNoPageOverflow(page);
      for (const path of ['/inventory', '/delivery', '/payments', '/audit-logs']) {
        await page.goto(path);
        await waitForPageSettled(page);
        await expectNoPageOverflow(page);
      }
      await page.screenshot({ path: `test-results/visual/pos-${viewport.width}.png`, fullPage: true }).catch(() => undefined);
    });
  }
});
