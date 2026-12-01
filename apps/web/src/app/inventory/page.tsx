import FeatureUnavailable from '@/components/FeatureUnavailable';

export default function InventoryPage() {
  return <FeatureUnavailable
    title="Persediaan"
    description="Saldo stok dan riwayat pergerakan stok."
    blocker="Belum ada model stok (saldo, stok masuk/keluar, ledger). Saldo awal dan aturan pengurangan stok (saat checkout atau saat pengiriman) belum diputuskan, sehingga tidak ada saldo atau pengurangan otomatis yang dibuat agar tidak menghasilkan angka stok fiktif."
    alternatives={[{ href: '/products', label: 'Produk' }, { href: '/delivery', label: 'Pengiriman' }]}
  />;
}
