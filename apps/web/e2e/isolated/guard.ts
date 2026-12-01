/**
 * Safety guard for the isolated browser suite (QA-4). The suite mutates data, so it must only ever run against the
 * throw-away stack started by scripts/e2e-isolated.sh. Anything else (the live stack on :8080, a remote host, a missing
 * marker) aborts before the first browser opens.
 */
import type { FullConfig } from '@playwright/test';

const FORBIDDEN_PORTS = new Set(['80', '443', '8000', '8080']);

export function assertIsolatedTarget(baseUrl: string | undefined, apiUrl: string | undefined): void {
  if (process.env.E2E_ISOLATED !== '1') throw new Error('E2E refused: E2E_ISOLATED=1 is only set by scripts/e2e-isolated.sh.');
  for (const [label, value] of [['E2E_BASE_URL', baseUrl], ['E2E_API_URL', apiUrl]] as const) {
    if (!value) throw new Error(`E2E refused: ${label} is not set.`);
    const url = new URL(value);
    if (!['127.0.0.1', 'localhost'].includes(url.hostname)) throw new Error(`E2E refused: ${label} host '${url.hostname}' is not local.`);
    if (!url.port || FORBIDDEN_PORTS.has(url.port)) throw new Error(`E2E refused: ${label} port '${url.port}' looks like the live stack.`);
  }
}

export default async function globalSetup(_config: FullConfig): Promise<void> {
  assertIsolatedTarget(process.env.E2E_BASE_URL, process.env.E2E_API_URL);
  const health = await fetch(`${process.env.E2E_API_URL}/health`);
  if (!health.ok) throw new Error('E2E refused: isolated API is not healthy.');
}
