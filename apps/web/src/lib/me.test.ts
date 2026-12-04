import { fetchMe, fetchMeOutcome, ME_REQUEST_TIMEOUT_MS } from './me';

type Deferred = { resolve: (body: unknown, status?: number) => void; reject: (error: Error) => void };

let calls: Array<{ url: string; auth: string | undefined }>;
let pending: Deferred[];
let originalFetch: typeof fetch | undefined;

function installFetch() {
  calls = [];
  pending = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn((url: unknown, init?: { headers?: Record<string, string> }) => {
    calls.push({ url: String(url), auth: init?.headers?.Authorization });
    return new Promise<Response>((resolve, reject) => {
      pending.push({
        resolve: (body, status = 200) => resolve({ ok: status < 400, status, json: async () => body } as Response),
        reject,
      });
    });
  });
}

const ME = { status: 'success', data: { id: 1, role: 'admin', rbac: { admin_pos: 'edit' } } };

beforeEach(installFetch);
afterEach(() => {
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
});

describe('fetchMe (single-flight GET /auth/me)', () => {
  it('shares ONE request between concurrent callers with the same token and gives each the same answer', async () => {
    const results = [fetchMe('t1'), fetchMe('t1'), fetchMe('t1'), fetchMe('t1'), fetchMe('t1')];
    expect(calls).toHaveLength(1);
    expect(calls[0].url).toMatch(/\/auth\/me$/);
    pending[0].resolve(ME);
    const resolved = await Promise.all(results);
    resolved.forEach((me) => expect(me).toEqual({ role: 'admin', rbac: { admin_pos: 'edit' } }));
  });

  it('never shares a request across different tokens (the answer is per session)', async () => {
    const a = fetchMe('token-a');
    const b = fetchMe('token-b');
    expect(calls.map((c) => c.auth)).toEqual(['Bearer token-a', 'Bearer token-b']);
    pending[0].resolve({ data: { role: 'admin', rbac: null } });
    pending[1].resolve({ data: { role: 'outlet', rbac: null } });
    expect((await a).role).toBe('admin');
    expect((await b).role).toBe('outlet');
  });

  it('does NOT cache: once settled, the next call asks the server again (the server stays authoritative)', async () => {
    const first = fetchMe('t1');
    pending[0].resolve(ME);
    await first;
    const second = fetchMe('t1');
    expect(calls).toHaveLength(2);
    pending[1].resolve({ data: { role: 'outlet', rbac: null } });
    expect((await second).role).toBe('outlet');
  });

  it('maps a rejected session (non-2xx) to no role and no rbac, for every sharing caller', async () => {
    const results = [fetchMe('expired'), fetchMe('expired')];
    pending[0].resolve({ message: 'Unauthenticated.' }, 401);
    for (const me of await Promise.all(results)) expect(me).toEqual({ role: null, rbac: null });
  });

  it('propagates a network failure to every sharing caller and then allows a fresh attempt', async () => {
    const results = [fetchMe('t1'), fetchMe('t1')];
    pending[0].reject(new Error('network down'));
    await expect(results[0]).rejects.toThrow('network down');
    await expect(results[1]).rejects.toThrow('network down');
    const retry = fetchMe('t1');
    expect(calls).toHaveLength(2);
    pending[1].resolve(ME);
    expect((await retry).role).toBe('admin');
  });
});

describe('fetchMeOutcome (typed result: a failed request is never a permission decision)', () => {
  it('reports ok with role and rbac on 200', async () => {
    const result = fetchMeOutcome('t1');
    pending[0].resolve(ME);
    expect(await result).toEqual({ kind: 'ok', role: 'admin', rbac: { admin_pos: 'edit' } });
  });

  it('reports an invalid session (401) as unauthenticated, not as a transient failure', async () => {
    const result = fetchMeOutcome('expired');
    pending[0].resolve({ message: 'Unauthenticated.' }, 401);
    expect(await result).toEqual({ kind: 'unauthenticated' });
  });

  it('reports 429 as transient and carries Retry-After (seconds) so the caller can wait, not give up', async () => {
    (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async () => ({ ok: false, status: 429, headers: { get: (n: string) => (n.toLowerCase() === 'retry-after' ? '7' : null) }, json: async () => ({}) }) as unknown as Response);
    expect(await fetchMeOutcome('t429')).toEqual({ kind: 'transient', status: 429, retryAfterMs: 7000 });
  });

  it('reports 5xx and network failures as transient (never as "no role")', async () => {
    const serverError = fetchMeOutcome('t500');
    pending[0].resolve({ message: 'boom' }, 503);
    expect(await serverError).toEqual({ kind: 'transient', status: 503, retryAfterMs: null });
    const offline = fetchMeOutcome('toffline');
    pending[1].reject(new Error('network down'));
    expect(await offline).toEqual({ kind: 'transient', status: 0, retryAfterMs: null });
  });

  it('shares ONE request between fetchMe and fetchMeOutcome callers with the same token', async () => {
    const a = fetchMe('t1');
    const b = fetchMeOutcome('t1');
    expect(calls).toHaveLength(1);
    pending[0].resolve(ME);
    expect((await a).role).toBe('admin');
    expect((await b).kind).toBe('ok');
  });
});

describe('fetchMeOutcome: a hung request is bounded (timeout), never an endless "loading"', () => {
  afterEach(() => jest.useRealTimers());

  it('aborts a request that never answers after the timeout and reports it as transient', async () => {
    jest.useFakeTimers();
    let aborted = false;
    (globalThis as unknown as { fetch: unknown }).fetch = jest.fn((_url: unknown, init?: { signal?: AbortSignal }) =>
      new Promise<Response>((_resolve, reject) => {
        init?.signal?.addEventListener('abort', () => {
          aborted = true;
          reject(new Error('aborted'));
        });
      }));

    const outcome = fetchMeOutcome('t-hung');
    await jest.advanceTimersByTimeAsync(ME_REQUEST_TIMEOUT_MS + 1);

    await expect(outcome).resolves.toEqual({ kind: 'transient', status: 0, retryAfterMs: null });
    expect(aborted).toBe(true);
  });

  it('a request that answers in time is not aborted and leaves no timer behind', async () => {
    jest.useFakeTimers();
    (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async () => ({ ok: true, status: 200, json: async () => ME }) as Response);

    await expect(fetchMeOutcome('t-fast')).resolves.toMatchObject({ kind: 'ok', role: 'admin' });
    expect(jest.getTimerCount()).toBe(0);
  });
});
