import { expect, test, type Page } from '@playwright/test';
import { USERS, api, apiLogin, signIn } from './helpers';

/**
 * D3 (walk-in buyer metadata) in a real browser against the isolated PostgreSQL stack.
 * Every UI assertion is followed by a read of the persisted record through the API, so a UI that merely
 * *displays* the value without the server storing it cannot pass.
 */
async function scan(page: Page, code: string) {
  const input = page.getByLabel(/Barcode \/ SKU/);
  await input.fill(code);
  await input.press('Enter');
}

async function latestReceipt(): Promise<{ buyer: { type: string; name: string; phone?: string | null; id?: number }; order_id: string; total: number }> {
  const token = await apiLogin(USERS.admin);
  const history = await api(token, 'GET', '/pos/transactions');
  const id = history.json.data[0].id;
  const receipt = await api(token, 'GET', `/pos/transactions/${id}/receipt`);
  expect(receipt.status).toBe(200);
  return receipt.json.data;
}

test.describe.serial('D3 - POS buyer identity (walk-in metadata and outlet buyer)', () => {
  test('walk-in name and phone are stored with the sale and the receipt prints the name only', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await scan(page, 'E2E-TEH');
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await expect(page.getByTestId('pos-walkin-form')).toBeVisible();
    await page.getByTestId('pos-walkin-name').fill('Budi Pembeli E2E');
    await page.getByTestId('pos-walkin-phone').fill('081234567890');
    await page.getByLabel(/Uang diterima/).fill('100000');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText('LUNAS')).toBeVisible();

    // Receipt: name printed, phone never printed.
    await expect(page.getByText('Pembeli: Budi Pembeli E2E')).toBeVisible();
    await expect(page.getByText('081234567890')).toHaveCount(0);

    // Persisted: the server returns the stored identity for this sale.
    const receipt = await latestReceipt();
    expect(receipt.buyer).toMatchObject({ type: 'walk_in', name: 'Budi Pembeli E2E', phone: '081234567890' });

    // The audit trail records only that identity was captured, never the value.
    const token = await apiLogin(USERS.owner);
    const audit = await api(token, 'GET', '/admin/audit-logs?action=pos.checkout');
    const serialised = JSON.stringify(audit.json);
    expect(serialised).not.toContain('Budi Pembeli E2E');
    expect(serialised).not.toContain('081234567890');
  });

  test('an invalid walk-in phone blocks payment in the UI', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await scan(page, 'E2E-TEH');
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await page.getByTestId('pos-walkin-phone').fill('abc!!');
    await page.getByLabel(/Uang diterima/).fill('100000');
    await expect(page.getByText(/Gunakan angka, spasi/)).toBeVisible();
    await expect(page.getByRole('button', { name: /Bayar & cetak struk/ })).toBeDisabled();
  });

  test('a walk-in sale without any identity still succeeds (D3 is optional)', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await scan(page, 'E2E-TEH');
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await page.getByLabel(/Uang diterima/).fill('100000');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText('LUNAS')).toBeVisible();
    const receipt = await latestReceipt();
    expect(receipt.buyer.type).toBe('walk_in');
    expect(receipt.buyer.phone ?? null).toBeNull();
  });

  test('choosing an outlet buyer hides the walk-in fields and stores the outlet, not walk-in data', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await scan(page, 'E2E-TEH');
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await page.getByTestId('pos-walkin-name').fill('Seharusnya Tidak Tersimpan');
    await page.getByLabel('Pembeli', { exact: true }).selectOption({ index: 1 });
    await expect(page.getByTestId('pos-walkin-form')).toHaveCount(0);
    await page.getByLabel(/Uang diterima/).fill('100000');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText('LUNAS')).toBeVisible();
    const receipt = await latestReceipt();
    expect(receipt.buyer.type).toBe('outlet');
    expect(receipt.buyer.id).toBeGreaterThan(0);
    expect(JSON.stringify(receipt)).not.toContain('Seharusnya Tidak Tersimpan');
  });

  test('the API itself refuses walk-in data together with an outlet buyer', async () => {
    const token = await apiLogin(USERS.admin);
    const options = await api(token, 'GET', '/pos/options');
    const outletId = options.json.data.outlets?.[0]?.id;
    expect(outletId, 'seeded buyer outlet').toBeTruthy();
    const lookup = await api(token, 'GET', '/pos/lookup?code=E2E-TEH');
    const productId = lookup.json.data.product?.id;
    expect(productId, 'seeded product').toBeTruthy();
    const res = await api(token, 'POST', '/pos/checkout', {
      items: [{ product_id: productId, quantity: 1 }], payment_method: 'cash', amount_received: '100000', fulfillment: 'handover',
      idempotency_key: `e2e-d3-${Date.now()}`, buyer_outlet_id: outletId, walk_in_name: 'Konflik',
    });
    expect(res.status).toBe(422);
  });
});
