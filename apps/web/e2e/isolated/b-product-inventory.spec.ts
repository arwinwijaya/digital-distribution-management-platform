import { expect, test } from '@playwright/test';
import { USERS, signIn } from './helpers';

test.describe('Scenarios B and C - product, barcode, inventory', () => {
  test('creates a product with a leading-zero barcode, finds it by barcode, moves stock, and sees it in POS and the audit log', async ({ page }) => {
    await signIn(page, USERS.admin, '/admin/products');
    await page.getByRole('button', { name: 'Tambah produk' }).click();
    await page.getByLabel('Nama produk').fill('Gula Pasir E2E');
    await page.getByLabel('SKU').fill('E2E-GULA');
    await page.getByLabel('Barcode (opsional)').fill('000123456');
    // The label preview renders without clipping: the svg stays inside its container.
    const svg = page.getByLabel('Barcode 000123456');
    await expect(svg).toBeVisible();
    const fit = await svg.evaluate((el) => {
      const box = el.getBoundingClientRect();
      const parent = (el.parentElement as HTMLElement).getBoundingClientRect();
      return box.right <= parent.right + 1 && box.left >= parent.left - 1;
    });
    expect(fit, 'barcode label must not be clipped').toBe(true);
    await page.getByLabel('Harga awal (Rp)').fill('12000');
    await page.getByLabel('Stok', { exact: true }).fill('0');
    await page.getByRole('button', { name: 'Simpan produk' }).click();
    await expect(page.getByText('Gula Pasir E2E').first()).toBeVisible();

    // Reopen and verify the barcode was preserved with its leading zeros.
    await page.getByRole('button', { name: 'Edit produk Gula Pasir E2E' }).click();
    await expect(page.getByLabel('Barcode (opsional)')).toHaveValue('000123456');
    await page.getByRole('button', { name: 'Batal' }).first().click();

    // Inventory: search by barcode, record stock in.
    await page.goto('/inventory');
    const search = page.getByLabel('Cari produk (nama / SKU / barcode)');
    await search.fill('000123456');
    await search.press('Enter');
    const row = page.getByRole('row', { name: /Gula Pasir E2E/ });
    await expect(row).toContainText('000123456');
    await row.getByRole('button', { name: 'Catat pergerakan' }).click();
    await page.getByLabel('Jumlah').fill('15');
    await page.getByLabel('Alasan / referensi').fill('Penerimaan awal E2E');
    await page.getByRole('button', { name: 'Simpan', exact: true }).click();
    await expect(page.getByRole('row', { name: /Gula Pasir E2E/ }).first()).toContainText('15');
    await expect(page.getByText('Penerimaan awal E2E').first()).toBeVisible();

    // POS can sell it by its barcode (lookup keeps the leading zeros).
    await page.goto('/pos');
    const scanner = page.getByLabel(/Barcode \/ SKU/);
    await scanner.fill('000123456');
    await scanner.press('Enter');
    await expect(page.getByText('Gula Pasir E2E').first()).toBeVisible();

    // The audit log records the stock movement.
    await page.goto('/audit-logs');
    await expect(page.getByText('stock.movement').first()).toBeVisible();
  });
});
