import type { AdminAccess } from '@/lib/use-admin-access';

/**
 * Standard pre-conditions for admin modules. Returns a notice to render instead
 * of the page body, or null when the module can load live data.
 */
export function accessNotice(access: AdminAccess, moduleName: string): string | null {
  if (!access.ready) return 'Memuat...';
  if (!access.token) return `Masuk terlebih dahulu untuk membuka ${moduleName}.`;
  if (access.isDummy) return `Mode Dummy aktif: ${moduleName} belum memiliki simulasi dummy, jadi tidak ada data atau aksi yang ditampilkan. Matikan Mode Dummy untuk memakai data nyata.`;
  if (access.level === 'none') return `Peran Anda tidak memiliki akses ke ${moduleName}.`;
  return null;
}

export default function AccessNotice({ message }: { message: string }) {
  return <p role="status" className="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">{message}</p>;
}
