import { expect, type Page } from '@playwright/test';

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

/** Sign in through the real login form of any page that renders it. */
export async function signIn(page: Page, email: string, path = '/login'): Promise<void> {
  await page.goto(path);
  await page.getByTestId('login-email').fill(email);
  await page.getByTestId('login-password').fill(PASSWORD);
  await page.getByTestId('login-submit').click();
}

export async function expectNoPageOverflow(page: Page): Promise<void> {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, 'page must not scroll horizontally').toBeLessThanOrEqual(1);
}
