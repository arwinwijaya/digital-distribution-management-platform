# Penutupan tindak lanjut audit P0 non-POS

**Status: DONE dalam cakupan yang disetujui.** Implementasi ada di `main` lokal pada `2e05325`, hasil cherry-pick dari commit P0 `3f731f8`. Tidak ada push, deployment, maupun perubahan pada plan POS/T4.

## Perubahan yang ditutup

- Dummy Mode memeriksa status saat pengiriman untuk approval order, perubahan template invoice, registrasi outlet, pelacakan discovery, dan antrean order offline. Antrean dijeda tanpa mencatat kegagalan dan dilanjutkan tanpa pengiriman ganda pada skenario toggle yang diuji. Guard berada di sisi klien dan tidak membatalkan atau me-rollback request yang sudah dikirim.
- Fingerprint order baru mengikat `promotion_id` (termasuk `null`) dengan item. Public `OrderCreationService::payloadFingerprint(array $items)` dan key implisit tetap sama. Retry order lama tetap didukung; promo legacy yang sudah terhapus tidak selalu dapat direkonstruksi. Perilaku stok tidak diubah.

## Bukti verifikasi

Sebelum commit implementasi, 58 tes PHP terarah (295 assertions), 586 tes Jest (64 suites), TypeScript (`tsc --noEmit -p .`), dan pemeriksaan `git diff --check` lulus. Ini bukan verifikasi full-suite, concurrency PostgreSQL, browser E2E, produksi, deployment, atau hardware.

## Tindak lanjut terpisah — RBAC daftar order

**Status: OPEN. Bukan blocker penutupan P0.** Pada verifikasi sebelumnya, [`PrePilotCompatibilityTest.php`](../../apps/api/tests/Feature/PrePilotCompatibilityTest.php#L340) mengharapkan `403` untuk `GET /api/orders` sebagai outlet, tetapi menerima `200` (7 tes lulus, 1 gagal). Hasil yang sama direproduksi pada baseline bersih `d438978`. Ini menunjukkan perbedaan antara ekspektasi tes dan perilaku yang diamati, bukan bukti bahwa outlet dapat melihat order milik outlet lain.

**Rekomendasi langkah berikutnya:** konfirmasi kontrak akses outlet yang dimaksud: `403`, atau `200` dengan hasil terbatas pada outlet sendiri. Setelah kontrak disepakati, tambahkan atau perbarui tes yang mengunci status yang benar dan memastikan order outlet lain tidak terlihat. Jangan sekadar mengubah ekspektasi tes menjadi `200`. Tidak ada perubahan RBAC atau tiket eksternal yang dibuat dalam penutupan ini.
