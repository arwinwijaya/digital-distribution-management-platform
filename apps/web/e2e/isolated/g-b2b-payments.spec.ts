import { expect, test } from '@playwright/test';
import { USERS, api, apiLogin, signIn } from './helpers';

test.describe('Scenario G - B2B payment lifecycle with independent users', () => {
  test('pending payment has no effect, an independent admin verifies, the verifier cannot reverse, the owner can', async ({ page }) => {
    // Preparation through the API (order, approval, delivery); the payment decisions are made in the browser.
    const outlet = await apiLogin(USERS.outlet);
    const admin = await apiLogin(USERS.admin);
    const products = await api(admin, 'GET', '/admin/inventory?search=E2E-MIE');
    const order = await api(outlet, 'POST', '/orders', { items: [{ product_id: products.json.data[0].id, quantity: 10 }], idempotency_key: `e2e-b2b-${Date.now()}` });
    expect(order.status).toBe(201);
    const orderId = order.json.data.id as number;
    expect((await api(admin, 'PUT', `/orders/${orderId}/approve`)).status).toBe(200);
    const queue = await api(admin, 'GET', '/deliveries/pos-pending');
    const delivery = await api(admin, 'POST', '/deliveries', { order_id: orderId, driver_id: queue.json.data.drivers[0].id });
    expect(delivery.status).toBe(201);
    expect((await api(admin, 'PATCH', `/deliveries/${delivery.json.data.id}/status`, { status: 'in_progress' })).status).toBe(200);
    const done = await api(admin, 'PATCH', `/deliveries/${delivery.json.data.id}/status`, { status: 'delivered', recipient_name: 'Budi', proof_of_delivery_url: 'https://example.com/p.jpg' });
    expect(done.status).toBe(200);

    // The outlet submits a transfer; it is pending and has no financial effect.
    const pay = await api(outlet, 'POST', '/payments', { order_id: orderId, amount: '20000.00', payment_method: 'bank_transfer', idempotency_key: `e2e-pay-${Date.now()}` });
    expect(pay.status).toBe(201);
    expect(pay.json.data.status).toBe('pending_verification');
    const id = pay.json.data.id as number;

    // An independent admin verifies in the browser.
    await signIn(page, USERS.admin2, '/payments');
    await page.getByTestId(`payment-verify-${id}`).click();
    await page.getByTestId('payment-action-confirm').click();
    await expect(page.getByTestId(`payment-reverse-${id}`)).toBeVisible();

    // The verifier cannot reverse it (maker-checker); the platform owner can, in the browser.
    const blocked = await api(await apiLogin(USERS.admin2), 'POST', `/payments/${id}/reverse`, { reason: 'Salah transfer', idempotency_key: `rv-${Date.now()}` });
    expect(blocked.status).toBe(403);
    await page.getByRole('button', { name: /keluar/i }).click();
    await signIn(page, USERS.owner, '/payments');
    await page.getByTestId(`payment-reverse-${id}`).click();
    await page.getByTestId('payment-action-reason').fill('Salah transfer');
    await page.getByTestId('payment-action-confirm').click();
    await expect(page.getByTestId(`payment-reverse-${id}`)).toHaveCount(0);
  });
});
