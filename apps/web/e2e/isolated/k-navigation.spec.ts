import { expect, test, type Page } from '@playwright/test';
import { USERS, expectNoPageOverflow, signIn } from './helpers';

/**
 * Approved sidebar contract (apps/web/src/lib/navigation.ts): 6 groups, 15 items, fixed order and labels.
 * This is a rendered-DOM check in a real browser; the unit tests only check the data.
 */
const GROUPS: Array<[string, string[]]> = [
  ['OVERVIEW', ['Dasbor']],
  ['MASTER DATA', ['Produk', 'Sales Channel', 'Outlet / Customer']],
  ['TRANSAKSI', ['Kasir / POS', 'Pesanan', 'Invoice', 'Pembayaran']],
  ['DISTRIBUSI', ['Persediaan', 'Pengiriman']],
  ['OPERASIONAL', ['Sales', 'Worktree', 'Operasi Lapangan']],
  ['SYSTEM', ['Pengaturan', 'Audit Log']],
];

async function renderedMenu(page: Page) {
  return page.locator('aside nav[aria-label="Menu utama"] [data-menu-group]').evaluateAll((groups) =>
    groups.map((g) => ({
      id: g.getAttribute('data-menu-group'),
      labels: Array.from(g.querySelectorAll('a[data-menu-id]')).map((a) => (a.textContent ?? '').trim()),
      hrefs: Array.from(g.querySelectorAll('a[data-menu-id]')).map((a) => a.getAttribute('href')),
    })),
  );
}

test.describe('Sidebar contract in a real browser', () => {
  test('platform owner sees exactly 6 groups / 15 items in the approved order, with no duplicate Marketplace', async ({ page }) => {
    await signIn(page, USERS.owner);
    await expect(page).not.toHaveURL(/\/login/);
    await page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]').first().waitFor();
    const menu = await renderedMenu(page);
    expect(menu).toHaveLength(6);
    expect(menu.flatMap((g) => g.labels)).toHaveLength(15);
    menu.forEach((group, i) => expect(group.labels, `group ${i}`).toEqual(GROUPS[i][1]));
    const text = await page.locator('aside').innerText();
    GROUPS.forEach(([title]) => expect(text).toContain(title));
    expect(text).not.toMatch(/marketplace/i);
    await page.screenshot({ path: 'test-results/isolated-screens/sidebar-desktop-owner.png', fullPage: false });
  });

  test('every sidebar link resolves to a real page (no 404, no redirect to login) and marks the active item', async ({ page }) => {
    await signIn(page, USERS.owner);
    await page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]').first().waitFor();
    const hrefs = (await renderedMenu(page)).flatMap((g) => g.hrefs) as string[];
    expect(new Set(hrefs).size, 'no duplicated destinations').toBe(15);
    for (const href of hrefs) {
      const response = await page.goto(href);
      expect(response?.status(), href).toBeLessThan(400);
      await expect(page, href).not.toHaveURL(/\/login/);
      await expect(page.getByText(/404|This page could not be found/i), `${href} must not be a 404`).toHaveCount(0);
      const current = page.locator('aside a[aria-current="page"]');
      await expect(current, `${href} active item`).toHaveCount(1);
    }
  });

  test('legacy /marketplace redirects to /sales-channels and highlights Sales Channel', async ({ page }) => {
    await signIn(page, USERS.owner);
    await page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]').first().waitFor();
    await page.goto('/marketplace');
    await expect(page).toHaveURL(/\/sales-channels$/);
    await expect(page.locator('aside a[aria-current="page"]')).toContainText('Sales Channel');
  });

  test('an outlet user sees a role-limited menu that is a subset of the approved contract', async ({ page }) => {
    await signIn(page, USERS.outlet);
    await expect(page).not.toHaveURL(/\/login/);
    await page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]').first().waitFor();
    const labels = (await renderedMenu(page)).flatMap((g) => g.labels);
    const approved = GROUPS.flatMap(([, l]) => l);
    labels.forEach((l) => expect(approved).toContain(l));
    expect(labels.length).toBeLessThan(15);
    expect(labels).not.toContain('Audit Log');
    expect(labels).not.toContain('Persediaan');
  });

  test('desktop and narrow viewports render the menu without horizontal page overflow', async ({ page }) => {
    await signIn(page, USERS.owner, '/dashboard');
    await page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]').first().waitFor();
    await expectNoPageOverflow(page);
    for (const [name, size] of [['tablet', { width: 820, height: 1000 }], ['mobile', { width: 390, height: 844 }]] as const) {
      await page.setViewportSize(size);
      await page.goto('/dashboard');
      await expectNoPageOverflow(page);
      await page.screenshot({ path: `test-results/isolated-screens/sidebar-${name}.png` });
    }
  });
});

test.describe('Unauthorized access', () => {
  test('an unauthenticated visitor is sent to login for protected pages', async ({ page }) => {
    await page.goto('/audit-logs');
    await expect(page.getByTestId('login-email')).toBeVisible();
  });

  test('an outlet user cannot read admin APIs through the browser session', async ({ page }) => {
    await signIn(page, USERS.outlet);
    await expect(page).not.toHaveURL(/\/login/);
    const status = await page.evaluate(async (api) => {
      const token = localStorage.getItem('ddp_token');
      const res = await fetch(`${api}/admin/audit-logs`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
      return res.status;
    }, process.env.E2E_API_URL as string);
    expect([401, 403]).toContain(status);
  });
});
