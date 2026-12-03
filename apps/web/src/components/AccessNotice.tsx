import type { AdminAccess } from '@/lib/use-admin-access';

/**
 * Standard pre-conditions for admin modules. Returns a notice to render instead
 * of the page body, or null when the module can load its data.
 *
 * Dummy Mode is deliberately NOT handled here: whether a module is simulated is decided per request by the Dummy
 * transport (`dummy/transport.ts`: simulated modules are answered locally, the rest show DUMMY_READ_BLOCKED_MESSAGE), and
 * `dummy/network-guard.ts` refuses any live API call while Dummy Mode is on. A blanket notice here made POS, Persediaan
 * and Audit Log unusable in Dummy Mode even though all three are simulated.
 */
export function accessNotice(access: AdminAccess, moduleName: string): string | null {
  if (!access.ready) return 'Memuat...';
  if (!access.token) return `Masuk terlebih dahulu untuk membuka ${moduleName}.`;
  if (access.level === 'none') return `Peran Anda tidak memiliki akses ke ${moduleName}.`;
  return null;
}

export default function AccessNotice({ message }: { message: string }) {
  return <p role="status" className="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">{message}</p>;
}
