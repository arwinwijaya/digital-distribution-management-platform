import { expect, test, type Page } from '@playwright/test';
import { USERS, api, apiLogin, expectNoPageOverflow, signIn } from './helpers';

async function scan(page: Page, code: string) {
  const input = page.getByLabel(/Barcode \/ SKU/);
  await input.fill(code);
  await input.press('Enter');
}

async function stockOf(sku: string): Promise<number> {
  const token = await apiLogin(USERS.admin);
  const res = await api(token, 'GET', `/admin/inventory?search=${sku}`);
  return res.json.data[0].stock_quantity as number;
}

const orderIdOf = async (page: Page) => ((await page.getByText(/Pesanan: ORD-/).first().textContent()) ?? '').replace('Pesanan: ', '').trim();

test.describe.serial('Scenarios D, E, F - POS pickup, non-cash delivery, failed delivery and refund', () => {
  test('D: cash pickup deducts stock, shows change and a paid receipt', async ({ page }) => {
    const before = await stockOf('E2E-TEH');
    await signIn(page, USERS.admin, '/pos');
    await scan(page, '000705662');
    await expect(page.getByText('Teh Botol E2E').first()).toBeVisible();
    await page.getByLabel(/Uang diterima/).fill('100000');
    await expect(page.getByTestId('pos-total')).toContainText('30.000');
    await expect(page.getByTestId('pos-change')).toContainText('70.000');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByText('LUNAS')).toBeVisible();
    expect(await stockOf('E2E-TEH')).toBe(before - 1);
    await expectNoPageOverflow(page);
  });

  test('D: an unknown barcode shows a clear error', async ({ page }) => {
    await signIn(page, USERS.admin, '/pos');
    await scan(page, '9999999999');
    await expect(page.getByRole('alert')).toBeVisible();
  });

  test('E: non-cash delivery covers the fee, a driver delivers it, the sale stays paid and stock is deducted once', async ({ page }) => {
    const before = await stockOf('E2E-MIE');
    await signIn(page, USERS.admin, '/pos');
    await scan(page, '8999999000011');
    await expect(page.getByText('Mie Instan E2E').first()).toBeVisible();
    await page.getByTestId('pos-fulfillment').selectOption('delivery');
    await page.getByTestId('pos-method').selectOption('bank_transfer');
    await page.getByTestId('pos-reference').fill('BNK-E2E-001');
    await page.getByTestId('pos-delivery-recipient').fill('Ibu Sari');
    await page.getByTestId('pos-delivery-phone').fill('081234567');
    await page.getByTestId('pos-delivery-address').fill('Jl. Melati 5, Bandung');
    await expect(page.getByTestId('pos-delivery-fee')).toContainText('15.000');
    await expect(page.getByTestId('pos-total')).toContainText('19.500');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByTestId('receipt-delivery')).toContainText('Menunggu driver');
    const order = await orderIdOf(page);
    expect(await stockOf('E2E-MIE')).toBe(before - 1);

    await page.goto('/delivery');
    const row = page.getByTestId(/pos-delivery-row-/).filter({ hasText: order });
    await expect(row).toBeVisible();
    await row.getByRole('combobox').first().selectOption({ index: 1 });
    await row.getByRole('button', { name: 'Tugaskan driver' }).click();
    await expect(row).toContainText('Driver ditugaskan');
    await row.getByRole('button', { name: 'Mulai antar' }).click();
    await expect(row).toContainText('Dalam pengiriman');
    await row.getByLabel('Nama penerima').fill('Ibu Sari');
    await row.getByLabel('URL bukti').fill('https://example.com/proof.jpg');
    await row.getByRole('button', { name: 'Tandai terkirim' }).click();
    await expect(row).toContainText('Terkirim');
    expect(await stockOf('E2E-MIE')).toBe(before - 1);
    await page.goto('/pos');
    await expect(page.getByText('Terkirim').first()).toBeVisible();
  });

  test('F: failed delivery, returned goods, authorized refund restocks only the saleable unit once', async ({ page }) => {
    const before = await stockOf('E2E-KOPI');
    await signIn(page, USERS.admin, '/pos');
    await scan(page, 'E2E-KOPI');
    await expect(page.getByText('Kopi Sachet E2E').first()).toBeVisible();
    await page.getByTestId('pos-fulfillment').selectOption('delivery');
    await page.getByTestId('pos-delivery-recipient').fill('Pak Budi');
    await page.getByTestId('pos-delivery-phone').fill('081298765');
    await page.getByTestId('pos-delivery-address').fill('Jl. Kenanga 9, Jakarta');
    await page.getByLabel(/Uang diterima/).fill('100000');
    await page.getByRole('button', { name: /Bayar & cetak struk/ }).click();
    await expect(page.getByTestId('receipt-delivery')).toBeVisible();
    const order = await orderIdOf(page);
    const afterSale = await stockOf('E2E-KOPI');
    expect(afterSale).toBe(before - 1);

    await page.goto('/delivery');
    const row = page.getByTestId(/pos-delivery-row-/).filter({ hasText: order });
    await row.getByRole('combobox').first().selectOption({ index: 1 });
    await row.getByRole('button', { name: 'Tugaskan driver' }).click();
    await row.getByRole('button', { name: 'Mulai antar' }).click();
    await row.getByLabel(/Alasan gagal kirim/).fill('Penerima menolak paket');
    await row.getByRole('button', { name: 'Tandai gagal kirim' }).click();
    await expect(row).toContainText('Gagal kirim');
    expect(await stockOf('E2E-KOPI')).toBe(afterSale);

    await row.getByLabel(/^Kembali /).fill('1');
    await row.getByLabel(/^Layak jual /).fill('1');
    await row.getByRole('button', { name: 'Simpan pencatatan barang kembali' }).click();
    await expect(row.getByText(/kembali 1, layak jual 1/)).toBeVisible();
    expect(await stockOf('E2E-KOPI')).toBe(afterSale);

    await page.goto('/pos');
    await page.getByRole('row', { name: new RegExp(order) }).getByRole('button', { name: 'Refund' }).click();
    await expect(page.getByLabel(/Kembali layak jual/)).toHaveValue('1');
    await page.getByTestId('refund-reason').fill('Pengiriman gagal');
    await page.getByTestId('refund-reference').fill('Tunai dikembalikan');
    await page.getByTestId('refund-confirm').click();
    await expect(page.getByTestId('receipt-refund')).toContainText('Stok kembali: 1 unit');
    expect(await stockOf('E2E-KOPI')).toBe(afterSale + 1);
    await expect(page.getByRole('row', { name: new RegExp(order) }).getByRole('button', { name: 'Refund' })).toHaveCount(0);

    await page.goto('/audit-logs');
    await expect(page.getByText('pos.refund').first()).toBeVisible();
  });
});
