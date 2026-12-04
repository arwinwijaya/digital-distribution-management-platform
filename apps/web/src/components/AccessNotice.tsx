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
  if (access.level !== 'none') return null;
  // `none` is only a permission decision once the server has answered. A pending or failed /auth/me says nothing about
  // the user's rights, so it must not be reported as "no access".
  switch (access.rbacStatus) {
    case 'ready':
      return `Peran Anda tidak memiliki akses ke ${moduleName}.`;
    case 'error':
      return 'Hak akses Anda belum dapat dimuat (server sibuk atau tidak terjangkau). Mencoba lagi otomatis; muat ulang halaman jika berlanjut.';
    case 'unauthenticated':
      return `Sesi Anda tidak valid atau telah berakhir. Masuk kembali untuk membuka ${moduleName}.`;
    default:
      return 'Memuat hak akses...';
  }
}

export default function AccessNotice({ message }: { message: string }) {
  return <p role="status" className="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">{message}</p>;
}
