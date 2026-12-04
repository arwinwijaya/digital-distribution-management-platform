import { expect, test, type Page } from '@playwright/test';

export const API = process.env.E2E_API_URL as string;
export const PASSWORD = 'password123';
export const USERS = {
  owner: 'ahmad.wijaya@ddp.test',
  admin: 'ratna.sari@ddp.test',
  admin2: 'dimas.pratama@ddp.test',
  outlet: 'siti.nurhaliza@ddp.test',
};

/** Token for API-side fixture preparation (fictional accounts of the isolated stack only). */
export async function apiLogin(email: string): Promise<string> {
  const res = await fetch(`${API}/auth/login`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: PASSWORD }) });
  const body = await res.json();
  return (body.data?.token ?? body.token) as string;
}

export async function api(token: string, method: string, path: string, body?: unknown) {
  const res = await fetch(`${API}${path}`, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` }, body: body === undefined ? undefined : JSON.stringify(body) });
  return { status: res.status, json: await res.json().catch(() => null) };
}

/**
 * Sign in through the real login form. The form lives on /login only (protected pages such as /pos show a sign-in
 * notice, not a form), so authentication always happens there and the browser is then sent to `path`.
 */
export async function signIn(page: Page, email: string, path = '/login'): Promise<void> {
  await page.goto('/login');
  await page.getByTestId('login-email').fill(email);
  await page.getByTestId('login-password').fill(PASSWORD);
  await page.getByTestId('login-submit').click();
  if (path === '/login') return;
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 60_000 });
  await page.goto(path);
}

export async function expectNoPageOverflow(page: Page): Promise<void> {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, 'page must not scroll horizontally').toBeLessThanOrEqual(1);
}

/**
 * Deterministic readiness for the authenticated shell: the sidebar renders only after the session and the RBAC menu
 * access have been fetched from the API. Waits for the first menu link (bounded, not a blanket timeout increase) and
 * records the elapsed time on the test so slow-readiness regressions stay visible in the report.
 */
export async function waitForMenu(page: Page, timeout = 60_000): Promise<number> {
  const started = Date.now();
  // `:visible` matters: the desktop sidebar stays in the DOM (display:none) below the lg breakpoint, next to the drawer.
  const firstLink = page.locator('aside nav[aria-label="Menu utama"] a[data-menu-id]:visible').first();
  // Below the lg breakpoint the sidebar is an off-canvas drawer opened from the top bar, as a user would do.
  const hamburger = page.getByRole('button', { name: 'Buka menu' });
  if (await hamburger.isVisible() && !(await firstLink.isVisible())) await hamburger.click();
  await firstLink.waitFor({ state: 'visible', timeout });
  const elapsed = Date.now() - started;
  test.info().annotations.push({ type: 'menu-ready-ms', description: String(elapsed) });
  return elapsed;
}

/**
 * Navigate the way a user does: click a sidebar item (client-side routing, no page load). Needed wherever in-memory
 * state must survive the navigation, e.g. Dummy Mode simulation (never serialized by design).
 */
export async function openFromMenu(page: Page, menuId: string, url: RegExp): Promise<void> {
  const hamburger = page.getByRole('button', { name: 'Buka menu' });
  const link = page.locator(`aside nav[aria-label="Menu utama"] a[data-menu-id="${menuId}"]:visible`);
  if (await hamburger.isVisible() && !(await link.isVisible())) await hamburger.click();
  await link.click();
  await expect(page).toHaveURL(url);
}

const sessionTokens = new Map<string, string>();

/**
 * Start an authenticated browser session with a real API-issued token (the same `ddp_token` the login form stores), then
 * open `path`. Used by route-level checks so they do not repeat the UI login (covered in a-auth / k-navigation) and do not
 * consume the login rate limit. One API login per account per run.
 */
export async function signInWithToken(page: Page, email: string, path: string): Promise<void> {
  let token = sessionTokens.get(email);
  if (!token) {
    token = await apiLogin(email);
    sessionTokens.set(email, token);
  }
  await page.addInitScript((value) => window.localStorage.setItem('ddp_token', value), token);
  await page.goto(path);
}

/** The application's own error banner, excluding Next.js's always-present route announcer (also role="alert"). */
export const appAlert = (page: Page) => page.locator('[role="alert"]:not(#__next-route-announcer__)');

/**
 * Deterministic "page finished loading" check for layout assertions. `networkidle` is not usable here: the dev server
 * keeps connections open, so it never settles under load.
 */
export async function waitForPageSettled(page: Page, timeout = 60_000): Promise<void> {
  await page.locator('header').first().waitFor({ state: 'visible', timeout });
  await expect(page.getByText(/^Memuat/)).toHaveCount(0, { timeout });
}
