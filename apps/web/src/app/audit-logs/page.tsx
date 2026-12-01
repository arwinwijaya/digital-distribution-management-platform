import FeatureUnavailable from '@/components/FeatureUnavailable';

export default function AuditLogsPage() {
  return <FeatureUnavailable
    title="Audit Log"
    description="Riwayat perubahan data bisnis."
    blocker="Belum ada penyimpanan audit terpusat. Saat ini hanya perubahan peran yang tercatat (RoleAssignmentAudit) dan riwayat status per entitas (pesanan, pengiriman). Tidak ada catatan historis yang dibuat ulang untuk kejadian yang tidak pernah direkam."
    alternatives={[{ href: '/admin/rbac', label: 'Kelola Akses — perubahan peran' }]}
  />;
}
