import { fetchMeOutcome, type MeOutcome } from '@/lib/me';
import { useRbacStore } from '@/store/useRbacStore';

/** Bounded retry for a transient `/auth/me` failure (429, 5xx, network). Total attempts, not retries. */
export const MAX_ME_ATTEMPTS = 4;
const BACKOFF_BASE_MS = 1000;
const BACKOFF_CAP_MS = 8000;
const RETRY_AFTER_CAP_MS = 15000;

export function retryDelayMs(attemptIndex: number, retryAfterMs: number | null): number {
  if (retryAfterMs != null) return Math.min(retryAfterMs, RETRY_AFTER_CAP_MS);
  return Math.min(BACKOFF_BASE_MS * 2 ** attemptIndex, BACKOFF_CAP_MS);
}

export interface RoleSyncDeps {
  setRole: (role: string | null) => void;
  setAuthResolved: (resolved: boolean) => void;
  isActive: () => boolean;
  fetchOutcome?: (token: string) => Promise<MeOutcome>;
}

export type RoleSynchronizer = ((token: string | null, hintedRole?: string | null) => void) & { cancel: () => void };

/**
 * Resolves the caller's role AND hydrates the RBAC store from `/auth/me`.
 *
 * Failure semantics (fail closed, but accurate):
 *  - A different token than the one last synced starts from an empty store, so a new session never inherits the previous
 *    user's permissions.
 *  - 401 = the session is invalid: role and permissions are cleared and the status is `unauthenticated`.
 *  - 429 / 5xx / network = the server could not be asked. That is NOT a permission decision. Nothing previously hydrated
 *    for this same session is wiped, the status stays `loading` while bounded retries run (honouring Retry-After), and
 *    becomes `error` only when they are exhausted. Pages then show a recoverable error, not "no access".
 *  - Only the newest request may write; superseded or cancelled attempts and pending retries are dropped.
 */
export function createRoleSynchronizer({ setRole, setAuthResolved, isActive, fetchOutcome = fetchMeOutcome }: RoleSyncDeps): RoleSynchronizer {
  let requestId = 0;
  let syncedToken: string | null = null;
  let timer: ReturnType<typeof setTimeout> | null = null;

  const clearTimer = () => {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  };

  const sync = (token: string | null, hintedRole?: string | null) => {
    const current = ++requestId;
    clearTimer();
    const rbac = useRbacStore.getState();

    if (!token) {
      syncedToken = null;
      setRole(null);
      rbac.reset();
      setAuthResolved(true);
      return;
    }

    const newSession = token !== syncedToken;
    if (newSession) {
      rbac.reset();
      syncedToken = token;
    }
    // Show the login response immediately, then let the server remain authoritative.
    if (newSession || hintedRole) {
      setRole(hintedRole ?? null);
      setAuthResolved(Boolean(hintedRole));
    }
    if (useRbacStore.getState().status !== 'ready') useRbacStore.getState().setStatus('loading');

    const attempt = async (index: number): Promise<void> => {
      const outcome = await fetchOutcome(token);
      if (!isActive() || current !== requestId) return;

      if (outcome.kind === 'ok') {
        setRole(outcome.role);
        useRbacStore.getState().hydrateFromMe(outcome.rbac, outcome.role);
        setAuthResolved(true);
        return;
      }
      if (outcome.kind === 'unauthenticated') {
        setRole(null);
        useRbacStore.getState().reset();
        useRbacStore.getState().setStatus('unauthenticated');
        setAuthResolved(true);
        return;
      }
      if (index + 1 < MAX_ME_ATTEMPTS) {
        timer = setTimeout(() => {
          timer = null;
          if (isActive() && current === requestId) void attempt(index + 1);
        }, retryDelayMs(index, outcome.retryAfterMs));
        return;
      }
      // Retries exhausted: the permission map is UNKNOWN, not empty.
      if (useRbacStore.getState().status !== 'ready') useRbacStore.getState().setStatus('error');
      setAuthResolved(true);
    };
    void attempt(0);
  };

  return Object.assign(sync, {
    cancel: () => {
      requestId += 1;
      clearTimer();
    },
  });
}
