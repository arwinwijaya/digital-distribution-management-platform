import { expect, test } from '@playwright/test';
import { USERS, signIn } from './helpers';

test.describe('Scenario A - authentication and authorization', () => {
  test('rejects invalid credentials and accepts a valid one, then logs out', async ({ page }) => {
    await page.goto('/login');
    await page.getByTestId('login-email').fill(USERS.admin);
    await page.getByTestId('login-password').fill('wrong-password');
    await page.getByTestId('login-submit').click();
    await expect(page.getByTestId('login-error')).toBeVisible();

    await signIn(page, USERS.admin);
    await expect(page).not.toHaveURL(/\/login/);
    await expect(page.getByRole('link', { name: 'Kasir / POS' })).toBeVisible();
    await page.getByRole('button', { name: /keluar/i }).click();
    await expect(page).toHaveURL(/\/$/);
    expect(await page.evaluate(() => localStorage.getItem('ddp_token'))).toBeNull();
  });

  test('an outlet user does not get administrative navigation', async ({ page }) => {
    await signIn(page, USERS.outlet);
    await expect(page).not.toHaveURL(/\/login/);
    await expect(page.getByRole('link', { name: 'Persediaan' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Audit Log' })).toHaveCount(0);
  });
});
