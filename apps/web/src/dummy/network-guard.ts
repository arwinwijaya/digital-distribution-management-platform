/**
 * Central Dummy Mode network guard (DM-2). While Dummy Mode is ON, no request may reach the live API, whichever module,
 * library or stale code path issues it: `fetch` is wrapped once and any call that targets the API base URL is refused
 * locally with a 503 response (no socket is opened) and recorded for diagnostics/tests.
 *
 * This is the backstop behind the per-module simulations: a page with no simulation shows the module notice instead of
 * silently reading operational data, and a write can never be sent. Non-API URLs (static assets, the Next.js runtime) pass
 * through untouched.
 */
import { API_URL } from '@/lib/api';
import { useDummyStore } from './store';

export const DUMMY_NETWORK_BLOCKED_MESSAGE = 'Mode Dummy aktif: permintaan ke server diblokir. Matikan Dummy Mode untuk memakai data nyata.';

export type BlockedRequest = { method: string; url: string; at: string };
const blocked: BlockedRequest[] = [];
let installed = false;

/** Requests refused since the page loaded (test/diagnostic aid; never sent anywhere). */
export const blockedDummyRequests = (): readonly BlockedRequest[] => blocked;
export const clearBlockedDummyRequests = (): void => { blocked.length = 0; };

function describe(input: RequestInfo | URL, init?: RequestInit): { url: string; method: string } {
  if (typeof input === 'string') return { url: input, method: (init?.method ?? 'GET').toUpperCase() };
  if (input instanceof URL) return { url: input.toString(), method: (init?.method ?? 'GET').toUpperCase() };
  return { url: input.url, method: (init?.method ?? input.method ?? 'GET').toUpperCase() };
}

/** Idempotent. Safe to call on every bootstrap. */
export function installDummyNetworkGuard(): void {
  if (installed || typeof globalThis.fetch !== 'function') return;
  installed = true;
  const original = globalThis.fetch.bind(globalThis);
  globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const { url, method } = describe(input, init);
    if (useDummyStore.getState().isDummy && url.startsWith(API_URL)) {
      blocked.push({ method, url, at: new Date().toISOString() });
      const payload = { status: 'error', message: DUMMY_NETWORK_BLOCKED_MESSAGE };
      // Test runners without the Fetch Response class get a structurally equivalent local object.
      if (typeof Response === 'undefined') return { ok: false, status: 503, json: async () => payload, text: async () => JSON.stringify(payload) } as unknown as Response;
      return new Response(JSON.stringify(payload), { status: 503, headers: { 'Content-Type': 'application/json' } });
    }
    return original(input, init);
  }) as typeof fetch;
}

/** Test seam: forget the install marker so a test can wrap a fresh fetch mock. */
export function resetDummyNetworkGuardForTests(): void {
  installed = false;
  blocked.length = 0;
}
