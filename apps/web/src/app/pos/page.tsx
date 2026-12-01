import FeatureUnavailable from '@/components/FeatureUnavailable';

export default function PosPage() {
  return <FeatureUnavailable
    title="Kasir / POS"
    description="Antarmuka kasir terpusat."
    blocker="Penulisan transaksi POS dinonaktifkan secara sengaja (POS_WRITES_ENABLED = off) sampai audit independen modul Kasir selesai dan aktivasi disetujui. Pencarian barcode di backend (GET /pos/lookup) sudah ada, tetapi checkout, invoice, pembayaran, dan fulfillment POS belum dapat dijalankan dari antarmuka ini."
    alternatives={[{ href: '/orders', label: 'Pesanan — buat dan kelola pesanan outlet' }, { href: '/products', label: 'Produk — master produk' }]}
  />;
}
