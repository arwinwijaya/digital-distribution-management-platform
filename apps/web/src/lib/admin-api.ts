import { apiUrl, authHeaders } from '@/lib/api';
import { ApiError } from '@/lib/api-error';
import { dummyTransport } from '@/dummy/transport';
import { useDummyStore } from '@/dummy/store';

export type ListMeta = { page: number; limit: number; total: number; has_more: boolean };
export type Envelope<T> = { data: T; meta?: ListMeta; message?: string };

function messageFrom(body: unknown, fallback: string): string {
  const b = body as { message?: string; errors?: Record<string, string[]> } | null;
  const firstError = b?.errors ? Object.values(b.errors)[0]?.[0] : undefined;
  return firstError ?? b?.message ?? fallback;
}

/** GET a JSON envelope. Reads must be gated by the caller with `withDummyRead`/dummy checks. */
export async function adminGet<T>(token: string, path: string): Promise<Envelope<T>> {
  // Dummy Mode (DM-2): answered from the simulation or refused locally; never a network call.
  if (useDummyStore.getState().isDummy) return dummyTransport('GET', path) as Envelope<T>;
  const response = await fetch(apiUrl(path), { headers: authHeaders(token) });
  const body = await response.json().catch(() => null);
  if (!response.ok) throw new ApiError(response.status, messageFrom(body, 'Data tidak dapat dimuat.'));
  return body as Envelope<T>;
}

/** Mutating request. In Dummy Mode it is simulated in memory (or refused); it never reaches the network. */
export async function adminWrite<T>(token: string, method: 'POST' | 'PATCH' | 'DELETE', path: string, payload?: unknown): Promise<Envelope<T>> {
  if (useDummyStore.getState().isDummy) return dummyTransport(method, path, payload) as Envelope<T>;
  const response = await fetch(apiUrl(path), {
    method,
    headers: authHeaders(token),
    body: payload === undefined ? undefined : JSON.stringify(payload),
  });
  const body = await response.json().catch(() => null);
  if (!response.ok) throw new ApiError(response.status, messageFrom(body, 'Aksi gagal diproses.'));
  return body as Envelope<T>;
}

/** Idempotency key (<= 64 chars). `crypto.randomUUID` is absent on plain-HTTP origins and in jsdom. */
export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `k-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}${Math.random().toString(36).slice(2, 12)}`;
}

export const rupiah = (value: string | number | null | undefined): string => {
  const amount = Number(value ?? 0);
  // Whole rupiah stay compact; fractional amounts always show two decimals (7.500,50).
  const digits = Number.isInteger(amount) ? 0 : 2;
  return `Rp ${amount.toLocaleString('id-ID', { minimumFractionDigits: digits, maximumFractionDigits: digits })}`;
};
