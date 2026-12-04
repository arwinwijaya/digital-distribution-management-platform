import { apiUrl, authHeaders } from '@/lib/api';
import type { RbacLevel } from '@/dummy/rbac';

export interface Me {
  role: string | null;
  rbac: Record<string, RbacLevel> | null;
}

/**
 * `GET /auth/me` with single-flight de-duplication.
 *
 * Several independent pieces of the authenticated shell (the sidebar, the access hook, the RBAC page, and React's
 * double-invoked effects in development) ask "who am I and what may I do" at the same moment on every page load. The
 * browser E2E trace showed five identical in-flight requests per navigation. Callers with the SAME token now share the
 * one request that is already running.
 *
 * This is deliberately NOT a cache: nothing is kept after the request settles, so the next call asks the server again
 * and the server stays the only authority for role and permissions. Different tokens never share a request. A rejected
 * session (non-2xx) resolves to no role and no rbac, exactly as the previous per-caller implementations did, and a
 * network failure rejects every caller that shared the request.
 *
 * `fetchMeOutcome` is the typed variant used by the authenticated shell. It distinguishes "the server answered" from
 * "the server could not be asked": 401 is an invalid session, while 429, 5xx and network failures are TRANSIENT. A
 * transient failure carries no information about the user's permissions, so callers must never treat it as "no access".
 * Both functions share the same single in-flight request per token.
 */
export type MeOutcome =
  | { kind: 'ok'; role: string | null; rbac: Record<string, RbacLevel> | null }
  | { kind: 'unauthenticated' }
  | { kind: 'transient'; status: number; retryAfterMs: number | null };

function parseRetryAfter(value: string | null | undefined): number | null {
  if (!value) return null;
  const seconds = Number(value);
  return Number.isFinite(seconds) && seconds >= 0 ? Math.round(seconds * 1000) : null;
}

/**
 * A request that never answers (hung connection, black-holed proxy) must not leave the shell in "loading" forever: it is
 * aborted after this long and reported as TRANSIENT, so the bounded retry in `role-sync.ts` takes over.
 */
export const ME_REQUEST_TIMEOUT_MS = 15000;

const inFlight = new Map<string, Promise<MeOutcome>>();

/** Single-flight request. Resolves with an outcome for any HTTP answer; rejects only when no answer was received. */
function requestMe(token: string): Promise<MeOutcome> {
  const existing = inFlight.get(token);
  if (existing) return existing;

  const request = (async (): Promise<MeOutcome> => {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), ME_REQUEST_TIMEOUT_MS);
    let response: Response;
    try {
      response = await fetch(apiUrl('/auth/me'), { headers: authHeaders(token), signal: controller.signal });
    } finally {
      clearTimeout(timer);
    }
    if (response.status === 401) return { kind: 'unauthenticated' };
    if (!response.ok) {
      return { kind: 'transient', status: response.status, retryAfterMs: parseRetryAfter(response.headers?.get?.('Retry-After')) };
    }
    const body = await response.json();
    return { kind: 'ok', role: body?.data?.role ?? null, rbac: body?.data?.rbac ?? null };
  })().finally(() => {
    inFlight.delete(token);
  });

  inFlight.set(token, request);
  return request;
}

export async function fetchMeOutcome(token: string): Promise<MeOutcome> {
  try {
    return await requestMe(token);
  } catch {
    return { kind: 'transient', status: 0, retryAfterMs: null };
  }
}

export async function fetchMe(token: string): Promise<Me> {
  const outcome = await requestMe(token);
  return outcome.kind === 'ok' ? { role: outcome.role, rbac: outcome.rbac } : { role: null, rbac: null };
}
