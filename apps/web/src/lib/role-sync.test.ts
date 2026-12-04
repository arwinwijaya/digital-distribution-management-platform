import { createRoleSynchronizer, MAX_ME_ATTEMPTS, retryDelayMs } from './role-sync';
import type { MeOutcome } from './me';
import { useRbacStore } from '@/store/useRbacStore';
import { useDummyStore } from '@/dummy/store';

type Deferred = { resolve: (outcome: MeOutcome) => void };

let requests: Array<{ token: string } & Deferred>;
let role: string | null;
let resolved: boolean;
let active: boolean;

const fetchOutcome = (token: string) =>
  new Promise<MeOutcome>((resolve) => {
    requests.push({ token, resolve });
  });

const make = () => createRoleSynchronizer({ setRole: (r) => { role = r; }, setAuthResolved: (v) => { resolved = v; }, isActive: () => active, fetchOutcome });
const flush = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); };
const ok = (r: string, rbac: Record<string, 'none' | 'read' | 'edit'>): MeOutcome => ({ kind: 'ok', role: r, rbac });
const transient = (status = 503, retryAfterMs: number | null = null): MeOutcome => ({ kind: 'transient', status, retryAfterMs });
const status = () => useRbacStore.getState().status;
const levelFor = (key: string) => useRbacStore.getState().levelFor(key);

beforeEach(() => {
  jest.useFakeTimers();
  requests = []; role = null; resolved = false; active = true;
  useDummyStore.setState({ isDummy: false });
  useRbacStore.getState().reset();
});
afterEach(() => { jest.useRealTimers(); });

describe('createRoleSynchronizer: success and session change', () => {
  it('hydrates role and permissions from the server answer and marks the store ready', async () => {
    const sync = make();
    sync('tok-a');
    expect(status()).toBe('loading');
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(role).toBe('admin');
    expect(levelFor('admin_orders')).toBe('edit');
    expect(status()).toBe('ready');
    expect(resolved).toBe(true);
  });

  it('a different token never inherits the previous user permissions while its own answer is pending', async () => {
    const sync = make();
    sync('tok-admin');
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(levelFor('admin_orders')).toBe('edit');

    sync('tok-outlet');
    expect(levelFor('admin_orders')).toBe('none');
    expect(status()).toBe('loading');
  });

  it('a late answer for a superseded token cannot overwrite the newer session (login -> logout -> login race)', async () => {
    const sync = make();
    sync('tok-old');
    sync('tok-new');
    requests[1].resolve(ok('outlet', { kasir: 'read' }));
    await flush();
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(role).toBe('outlet');
    expect(levelFor('admin_orders')).toBe('none');
    expect(levelFor('kasir')).toBe('read');
  });

  it('logout (no token) clears role and permissions and drops any in-flight answer', async () => {
    const sync = make();
    sync('tok-a');
    sync(null);
    expect(role).toBeNull();
    expect(status()).toBe('idle');
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(role).toBeNull();
    expect(levelFor('admin_orders')).toBe('none');
  });

  it('an answer that arrives after unmount or cancel is ignored', async () => {
    const sync = make();
    sync('tok-a');
    sync.cancel();
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(role).toBeNull();
    expect(status()).toBe('loading');
  });
});

describe('createRoleSynchronizer: failed requests are not permission decisions', () => {
  it('401 clears everything and reports an unauthenticated session', async () => {
    const sync = make();
    sync('tok-a', 'admin');
    requests[0].resolve({ kind: 'unauthenticated' });
    await flush();
    expect(role).toBeNull();
    expect(status()).toBe('unauthenticated');
    expect(resolved).toBe(true);
  });

  it('HTTP 429 keeps the state "loading" (not denied) and retries after Retry-After, then recovers', async () => {
    const sync = make();
    sync('tok-a');
    requests[0].resolve(transient(429, 7000));
    await flush();
    expect(status()).toBe('loading');
    expect(requests).toHaveLength(1);

    jest.advanceTimersByTime(6999);
    await flush();
    expect(requests).toHaveLength(1);
    jest.advanceTimersByTime(1);
    await flush();
    expect(requests).toHaveLength(2);

    requests[1].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();
    expect(status()).toBe('ready');
    expect(levelFor('admin_orders')).toBe('edit');
  });

  it('gives up after a bounded number of attempts and reports a recoverable error, never "no access"', async () => {
    const sync = make();
    sync('tok-a');
    for (let i = 0; i < MAX_ME_ATTEMPTS; i++) {
      expect(requests).toHaveLength(i + 1);
      requests[i].resolve(transient());
      await flush();
      jest.advanceTimersByTime(20000);
      await flush();
    }
    expect(requests).toHaveLength(MAX_ME_ATTEMPTS);
    expect(status()).toBe('error');
    expect(resolved).toBe(true);
    expect(jest.getTimerCount()).toBe(0);
  });

  it('a transient failure after a successful hydration does not wipe the known permissions', async () => {
    const sync = make();
    sync('tok-a');
    requests[0].resolve(ok('admin', { admin_orders: 'edit' }));
    await flush();

    sync('tok-a'); // same session refresh
    for (let i = 1; i <= MAX_ME_ATTEMPTS; i++) {
      requests[i].resolve(transient(0));
      await flush();
      jest.advanceTimersByTime(20000);
      await flush();
    }
    expect(status()).toBe('ready');
    expect(levelFor('admin_orders')).toBe('edit');
    expect(role).toBe('admin');
  });

  it('a new sync cancels a pending retry (no stray request from an abandoned attempt)', async () => {
    const sync = make();
    sync('tok-a');
    requests[0].resolve(transient());
    await flush();
    sync(null);
    jest.advanceTimersByTime(60000);
    await flush();
    expect(requests).toHaveLength(1);
  });
});

describe('createRoleSynchronizer: Dummy and Live transitions', () => {
  it('hydrating while Dummy Mode is on uses the simulated matrix and never needs the network', () => {
    useDummyStore.setState({ isDummy: true });
    useRbacStore.getState().hydrateFromMe(null, 'admin');
    expect(useRbacStore.getState().status).toBe('ready');
    expect(requests).toHaveLength(0);
  });

  it('switching back to Live starts from an empty store for the live session and asks the server', async () => {
    useDummyStore.setState({ isDummy: true });
    useRbacStore.getState().hydrateFromMe(null, 'admin');
    useDummyStore.setState({ isDummy: false });
    const sync = make();
    sync('tok-live');
    expect(useRbacStore.getState().map).toBeNull();
    expect(requests).toHaveLength(1);
    requests[0].resolve(ok('outlet', { kasir: 'read' }));
    await flush();
    expect(levelFor('kasir')).toBe('read');
    expect(levelFor('admin_orders')).toBe('none');
  });
});

describe('retryDelayMs', () => {
  it('honours Retry-After (capped) and otherwise backs off exponentially up to a cap', () => {
    expect(retryDelayMs(0, 7000)).toBe(7000);
    expect(retryDelayMs(0, 600000)).toBe(15000);
    expect(retryDelayMs(0, null)).toBe(1000);
    expect(retryDelayMs(1, null)).toBe(2000);
    expect(retryDelayMs(10, null)).toBe(8000);
  });
});
