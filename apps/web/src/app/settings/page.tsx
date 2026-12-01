'use client';

import Link from 'next/link';
import { Card, PageHeader } from '@/components/ui';
import { SETTINGS_HUB_LINKS } from '@/lib/navigation';
import { useRbacStore } from '@/store/useRbacStore';
import { useAdminAccess } from '@/lib/use-admin-access';
import SettingsPanels from './SettingsPanels';

/**
 * Pengaturan hub: one entry point to the existing administration tools that left
 * the sidebar. It holds no settings of its own (none are persisted yet).
 */
export default function SettingsPage() {
  const map = useRbacStore((state) => state.map);
  const access = useAdminAccess('kasir_settings');
  const links = SETTINGS_HUB_LINKS.filter(({ key }) => (map?.[key] ?? 'none') !== 'none');
  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title="Pengaturan" description="Akses ke pengelolaan pengguna, hak akses, dan alat administrasi sesuai izin Anda." />
      {access.token && <SettingsPanels token={access.token} />}
      {links.length === 0
        ? <Card className="p-6 text-sm text-gray-500">Tidak ada alat administrasi yang tersedia untuk peran Anda.</Card>
        : <ul className="grid gap-3 sm:grid-cols-2">
          {links.map(({ key, href, label }) => <li key={key}>
            <Link href={href} className="block rounded-xl border border-gray-200 bg-white p-4 text-sm font-medium text-gray-800 shadow-card hover:border-primary-300 hover:text-primary-700">{label}</Link>
          </li>)}
        </ul>}
      <p className="mt-6 text-xs text-gray-500">Konfigurasi printer dan perangkat scanner tidak disimpan di server: cetak memakai dialog cetak browser dan scanner HID bekerja sebagai input keyboard.</p>
    </div>
  );
}
