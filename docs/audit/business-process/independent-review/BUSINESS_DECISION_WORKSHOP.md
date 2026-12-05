# Lokakarya Keputusan Bisnis - Digital Distribution Management Platform

Tanggal penyusunan: 2026-12-04. Bahasa: Indonesia. Status dokumen: **bahan lokakarya (DRAF)**.

**Aturan utama dokumen ini: tidak ada satu pun keputusan di sini yang berstatus disetujui.** Status setiap keputusan disalin dari `docs/audit/business-process/12_BUSINESS_DECISION_REGISTER.md` (sumber resmi). Semua yang berlabel **USULAN** adalah saran untuk dipertimbangkan pemilik; bukan kebijakan akuntansi, persediaan, atau keamanan yang sudah berlaku. Status baru di register hanya berubah setelah pemilik yang berwenang menandatangani blok "Keputusan pemilik" pada kartu terkait dan penanggung jawab register mencatatnya.

Sumber: register keputusan (dokumen 12), rekomendasi tinjauan independen (`07_BUSINESS_DECISION_RECOMMENDATIONS.md`) beserta dokumen 03, 04, 08, 10 dan folder `evidence/`, `docs/operations/BACKUP_DR_RUNBOOK.md`, `13_REMEDIATION_BACKLOG.md`, `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md`, `SYSTEM_DESIGN.md`. Bagian "Perilaku Sistem Saat Ini" sudah dicocokkan dengan kode pada 2026-12-04 (pembacaan kode saja; tidak ada uji atau server yang dijalankan untuk dokumen ini).

---

## 1. Panduan menjalankan lokakarya

### 1.1 Tujuan dan hasil yang diharapkan
Lokakarya ini membantu pemilik, keuangan, dan manajer operasional memutuskan hal-hal yang **tidak boleh diputuskan oleh tim teknis sendiri**: kebijakan kredit, aturan pembatalan dan pengiriman gagal, pengakuan penjualan, penyimpanan data pribadi, tujuan pemulihan data, dan proses rilis. Hasil yang diharapkan: untuk setiap kartu keputusan, salah satu dari "Setuju opsi __", "Setuju dengan perubahan", atau "Tunda" - ditandatangani pemilik yang berwenang.

### 1.2 Peserta dan peran
| Peran | Tugas di lokakarya |
|---|---|
| Pemilik bisnis (pemilik platform) | Pemutus akhir untuk keputusan lintas fungsi, rilis, dan penerimaan risiko. |
| Keuangan | Pemutus kebijakan kredit, pengakuan penjualan, rekonsiliasi pembayaran, penyesuaian piutang. |
| Manajer operasional (gudang, pengiriman, sales, kasir) | Pemutus aturan stok, pengiriman, kunjungan sales, pembagian tugas kasir. |
| Hukum/kepatuhan (hadir untuk BD-03, BD-09) | Menilai penyimpanan data pribadi dan masa simpan cadangan. |
| Tim teknis | Menjelaskan perilaku sistem dan biaya perubahan; **tidak memutuskan** kebijakan bisnis. |
| Pencatat | Mengisi blok keputusan dan daftar pertanyaan terbuka; memastikan tidak ada status yang diubah sebelum tanda tangan. |

### 1.3 Cara menjalankan (disarankan 2 sesi x 3 jam)
1. **Pembukaan (10 menit):** pastikan peserta yang berwenang hadir; baca aturan utama di atas; sepakati bahwa tujuan adalah memutus, bukan merancang ulang.
2. **Per kartu (10-15 menit):** teknis membacakan "Perilaku Sistem Saat Ini" (2 menit); peserta membahas opsi dan trade-off; pemilik memilih; pencatat mengisi blok keputusan. Jika belum cukup informasi, pilih "Tunda" dan catat pertanyaan terbukanya di Lampiran A.
3. **Urutan:** ikuti Bagian 4 (keputusan sebelum UAT dahulu, lalu sebelum produksi, lalu yang tidak menghambat).
4. **Aturan keputusan:** satu keputusan pada satu waktu; opsi yang direkomendasikan bukan keputusan; "Setuju dengan perubahan" harus menuliskan perubahannya; angka (batas, hari, nilai uang) harus diisi pemilik, bukan ditebak tim teknis.
5. **Penutup (15 menit):** bacakan ulang hasil; daftar kartu yang ditunda dengan penanggung jawab dan tanggal; jadwalkan sesi lanjutan.
6. **Setelah lokakarya:** penanggung jawab register memperbarui `12_BUSINESS_DECISION_REGISTER.md` hanya untuk kartu yang sudah ditandatangani; tim teknis baru boleh mengubah perilaku sistem setelah itu.

### 1.4 Jenis keputusan (legenda)
| Jenis | Arti singkat | Siapa yang memutuskan |
|---|---|---|
| **Keputusan Arsitektur/Teknis** | Cara sistem dibangun atau dioperasikan (batas laju permintaan, upgrade kerangka kerja, keamanan browser, proses rilis). Bisnis memutuskan karena menyangkut biaya/risiko, teknis memberi masukan. | Pemilik platform + pimpinan teknis |
| **Keputusan Pemilik Bisnis** | Pilihan tentang bagaimana bisnis ingin beroperasi atau menerima risiko (otorisasi, data pribadi, tujuan pemulihan, penamaan). | Pemilik bisnis |
| **Keputusan Kebijakan Keuangan** | Aturan uang: kredit, pengakuan penjualan, piutang, rekonsiliasi, diskon. | Pemilik keuangan |
| **Keputusan Kebijakan Operasional** | Aturan kerja lapangan: pesanan, stok, pengiriman, pembagian tugas kasir, wilayah sales. | Manajer operasional (dengan keuangan bila menyentuh uang) |
| **Peningkatan Produk yang Ditunda** | Fitur yang sengaja belum dibangun sampai ada kebijakan atau kebutuhan nyata. | Pemilik bisnis (kapan dibuka kembali) |

### 1.5 Kelas penghambat rilis
| Kelas | Arti |
|---|---|
| **Menghambat UAT** | Harus diputuskan (atau diterima sebagai "celah yang diketahui" tertulis) sebelum Uji Penerimaan Pengguna (UAT) bisnis agar hasil UAT bermakna. |
| **Menghambat Produksi** | Harus diputuskan, atau risikonya diterima tertulis oleh pemilik, sebelum keputusan rilis produksi. |
| **Tidak menghambat dengan risiko terdokumentasi** | Rilis boleh jalan; risiko dan penanganan sementara dicatat. |
| **Ditunda** | Sengaja tidak dikerjakan sekarang; dibuka kembali bila ada kebutuhan atau kebijakan. |

Catatan: ini bukan persetujuan rilis. Persetujuan produksi **belum diberikan** (`10_FINAL_BUSINESS_PROCESS_REVIEW.md`, bagian 7). Rekomendasi tinjauan independen untuk UAT adalah "CONDITIONAL GO" pada lingkungan UAT terpisah dengan data fiktif; ini juga bukan keputusan.

### 1.6 Istilah teknis (penjelasan singkat)
- **UAT**: uji penerimaan oleh pengguna bisnis memakai skenario nyata di lingkungan terpisah dengan data fiktif.
- **RPO** (batas kehilangan data): selisih waktu terbesar antara data terakhir yang bisa dipulihkan dan saat gangguan. RPO 24 jam berarti sampai satu hari data terakhir bisa hilang.
- **RTO** (batas waktu pemulihan): berapa lama sistem boleh mati sebelum kembali beroperasi.
- **PITR / WAL archiving**: pencadangan terus-menerus yang memungkinkan memulihkan ke menit tertentu, bukan hanya ke cadangan harian.
- **P95**: 95% permintaan selesai lebih cepat dari angka itu (mis. P95 500 ms = 19 dari 20 permintaan selesai di bawah setengah detik).
- **Batas laju (rate limit)**: batas jumlah permintaan per menit per pengguna; di atasnya sistem menjawab "terlalu banyak permintaan" (kode 429).
- **CI**: pemeriksaan kualitas otomatis (tes, build) yang berjalan setiap ada perubahan kode. **Deploy**: memasang versi baru ke server.
- **CSP / HSTS**: pengaman browser. CSP membatasi skrip yang boleh jalan; HSTS memaksa browser selalu memakai HTTPS (sulit dibatalkan bila salah).
- **Token login (JWT)**: "kunci sesi" pengguna; saat ini disimpan di penyimpanan browser.
- **Ledger / catatan mutasi stok**: buku catatan setiap pergerakan stok; saldo stok harus selalu sama dengan jumlah mutasi.
- **Faktur (invoice)**, **piutang**: tagihan ke outlet dan sisa yang belum dibayar.
- **Kompensasi pembatalan (BD-08)**: saat pesanan B2B dibatalkan, stok yang dipotong dikembalikan lewat catatan mutasi baru (bukan menghapus catatan lama).
- **POS/Kasir**: penjualan langsung di kasir; **B2B**: pesanan dari outlet pelanggan ke distributor.

### 1.7 Keputusan teknis yang sudah disetujui (bukan kartu)
**Kebijakan runtime basis data (arah teknis disetujui):**
- **PostgreSQL** adalah basis data yang didukung untuk **staging dan produksi**.
- **SQLite** hanya diizinkan untuk **pengembangan dan pengujian otomatis**; tidak boleh dipakai sebagai basis data staging atau produksi.
- **PostgreSQL adalah otoritas** untuk verifikasi konkurensi (dua operasi bersamaan pada data yang sama, mis. dua pembatalan serentak). Tes konkurensi SQLite diperlakukan sebagai pemeriksaan awal saja.

Catatan pencatatan: pada tanggal dokumen ini, register keputusan, laporan eksekusi uji, dan `00_AUDIT_STATUS.md` masih menulis bahwa "apakah SQLite runtime yang didukung" belum diputuskan (butir roadmap 10). Penanggung jawab register perlu mencatat kebijakan di atas dan menutup butir itu. Ini tidak mengubah status BD apa pun.

---

## 2. Ikhtisar seluruh keputusan BD-01 sampai BD-24

Status di kolom "Status register" disalin dari register keputusan. "Pemilik yang memutuskan": untuk BD-01 sampai BD-12 sesuai register; untuk BD-13 sampai BD-24 adalah **USULAN** penanggung jawab (register belum menetapkan pemilik). "Kartu" = ada kartu keputusan pada Bagian 3.

| ID | Judul singkat | Jenis | Status register | Kelas penghambat rilis | Pemilik yang memutuskan | Kartu |
|---|---|---|---|---|---|---|
| D1-D8 | Rancangan POS (stok pusat, kunci menu `kasir`, pembeli walk-in, outlet penjual teknis, POS terpisah dari piutang, verifikasi non-tunai, void/refund penuh, restatement periode) | Keputusan Pemilik Bisnis | **APPROVED** (disetujui 2026-11-29) dan diimplementasikan; tinjauan independen tidak menemukan konflik | Tidak menghambat | Sudah diputuskan | - |
| BD-01 | Diskon transaksi POS | Peningkatan Produk yang Ditunda | **DEFERRED** (ditunda; belum diimplementasikan, aturan belum disetujui) | Ditunda | Pemilik bisnis / keuangan | Ya |
| BD-02 | Rekonsiliasi non-tunai ("terverifikasi di luar tetapi checkout gagal") | Keputusan Kebijakan Keuangan | **PENDING** (menunggu kebijakan keuangan akhir) | Tidak menghambat dengan risiko terdokumentasi (prosedur manual didokumentasikan) | Keuangan + operasional | Ya |
| BD-03 | Retensi, akses, anonimisasi nama/telepon pembeli walk-in | Keputusan Pemilik Bisnis | **PENDING** (menunggu kebijakan retensi) | Menghambat Produksi bila data walk-in dikumpulkan sebelum ada kebijakan; selain itu tidak menghambat | Pemilik bisnis + hukum | Ya |
| BD-04 | Pemilik platform dapat memakai fitur faktur sesuai izin RBAC dan cakupan data | Keputusan Pemilik Bisnis | **APPROVED** arah, **diimplementasikan** (2026-12-04) | Tidak menghambat | Sudah diputuskan | - |
| BD-05 | Batas laju API (60 per menit tetap; kategori opsional) | Keputusan Arsitektur/Teknis | **PENDING** - arah disetujui; **nilai produksi menunggu persetujuan** | Menghambat Produksi (nilai) | Pemilik platform / pimpinan teknis | Ya |
| BD-06 | Anggaran waktu respons P95 | Keputusan Arsitektur/Teknis | **PENDING** - arah disetujui; **anggaran masih usulan, belum ada yang terverifikasi** | Menghambat Produksi | Pemilik platform / pimpinan teknis | Ya |
| BD-07 | Wewenang tulis `platform_owner` berbasis izin | Keputusan Pemilik Bisnis | **APPROVED WITH RESTRICTIONS**, diimplementasikan | Tidak menghambat | Sudah diputuskan | - |
| BD-08 | Kompensasi stok saat pembatalan pesanan B2B | Keputusan Kebijakan Operasional | **APPROVED**, diimplementasikan | Tidak menghambat | Sudah diputuskan | - |
| BD-09 | Kebijakan cadangan data (RPO, RTO, retensi, lokasi di luar server) | Keputusan Pemilik Bisnis | **PENDING** | Menghambat Produksi | Pemilik bisnis (masukan teknis dan hukum) | Ya |
| BD-10 | Upgrade Laravel 11 ke versi didukung | Keputusan Arsitektur/Teknis | **PENDING** | Tidak menghambat dengan penerimaan risiko tertulis; menghambat jika pemilik tidak menerima risikonya | Pemilik platform / pimpinan teknis | Ya |
| BD-11 | CSP, HSTS, penyimpanan token login | Keputusan Arsitektur/Teknis | **PENDING** | Tidak menghambat dengan risiko terdokumentasi | Pemilik platform / pimpinan teknis | Ya |
| BD-12 | Deploy bergantung pada pemeriksaan CI; tata kelola rilis | Keputusan Arsitektur/Teknis | **PENDING** | Menghambat Produksi | Pemilik platform (otorisasi pengaturan repositori) | Ya |
| BD-13 | Arti "outlet nonaktif"; tata kelola pendaftaran outlet | Keputusan Kebijakan Operasional | **PROPOSED** (hanya usulan) | Menghambat UAT dan Produksi (penjaga pesanan); persetujuan pendaftaran tidak menghambat | Manajer operasional + pemilik bisnis | Ya |
| BD-14 | Kredit default, penahanan kredit, audit termin | Keputusan Kebijakan Keuangan | **PROPOSED** | Tampilan eksposur: tidak menghambat; default: Menghambat UAT bila UAT memuat skenario kredit, Menghambat Produksi | Keuangan | Ya |
| BD-15 | Penyelesaian pesanan B2B: pengiriman gagal, ambil sendiri, retur, batal sendiri | Keputusan Kebijakan Operasional | **PROPOSED** | Menghambat UAT dan Produksi (pengiriman gagal); lainnya bergantung keputusan | Manajer operasional + keuangan | Ya |
| BD-16 | Pengakuan penjualan, definisi piutang, dasar termin | Keputusan Kebijakan Keuangan | **PROPOSED** | Tidak menghambat UAT; Produksi: tidak menghambat bila diberi label jelas, menghambat bila pemilik mengambil keputusan dari dasbor | Keuangan + pemilik bisnis | Ya |
| BD-17 | Reservasi vs pemotongan stok; kedaluwarsa pesanan belum disetujui | Keputusan Kebijakan Operasional | **PROPOSED** | Tidak menghambat dengan risiko terdokumentasi | Manajer operasional | Ya |
| BD-18 | Kontrol penyesuaian stok manual dan stock opname | Keputusan Kebijakan Operasional | **PROPOSED** | Tidak menghambat dengan risiko terdokumentasi | Manajer gudang + keuangan | Ya |
| BD-19 | Pembagian tugas di kasir (tidak membuka kembali D6/D7) | Keputusan Kebijakan Operasional | **PROPOSED** | Tidak menghambat, dengan penerimaan tertulis atas risiko saat ini | Pemilik bisnis + manajer kasir | Ya |
| BD-20 | Faktur POS pada daftar faktur B2B | Keputusan Kebijakan Keuangan | **PROPOSED** | Tidak menghambat dengan risiko terdokumentasi | Keuangan | Ya |
| BD-21 | Penyesuaian piutang (nota kredit, penghapusan, kelebihan bayar, uang muka) | Keputusan Kebijakan Keuangan | **PROPOSED** (usulan penundaan) | Ditunda (penanganan manual didokumentasikan) | Keuangan | Ya |
| BD-22 | Model wilayah sales dan kunjungan | Keputusan Kebijakan Operasional | **PROPOSED** | Menghambat UAT bila menu Sales masuk cakupan UAT; Menghambat Produksi bila Sales dirilis | Manajer sales + pemilik bisnis | Ya |
| BD-23 | Persetujuan perubahan izin kritis; penanganan kegagalan catatan audit | Keputusan Pemilik Bisnis | **PROPOSED** | Tidak menghambat dengan risiko terdokumentasi | Pemilik bisnis | Ya |
| BD-24 | Penamaan dan tujuan menu (saluran vs marketplace, Worktree, Operasi Lapangan, identitas perusahaan, pemasok) | Keputusan Pemilik Bisnis | **PROPOSED** | Tidak menghambat dengan risiko terdokumentasi | Pemilik bisnis | Ya |

Jumlah kartu keputusan pada Bagian 3: **21** (BD-01, 02, 03, 05, 06, 09, 10, 11, 12, dan BD-13 sampai BD-24).

### 2.1 Enam temuan P1 dan keputusan yang menyelesaikannya
Tinjauan independen menemukan 0 temuan P0 dan 6 temuan P1 (celah kritis pada alur atau kontrol bisnis). Keenamnya tidak bisa ditutup tanpa keputusan pemilik.

| Temuan P1 | Ringkasan dalam bahasa bisnis | Keputusan |
|---|---|---|
| C-01 | Pengiriman B2B yang gagal membuat pesanan "macet": stok, kredit, dan faktur tetap terikat, dan tagihan jatuh tempo untuk barang yang tidak pernah sampai. | BD-15 |
| C-02 | Tidak ada jalur "ambil sendiri" untuk pesanan B2B; pesanan hanya bisa dibayar bila ada catatan pengiriman. | BD-15 |
| A-08 | Outlet yang dinonaktifkan masih bisa membuat pesanan baru. | BD-13 |
| A-13 | Outlet baru tidak punya batas kredit sama sekali (tak terbatas) sampai admin menetapkannya. | BD-14 |
| R-SALES-01 | Sales tidak bisa ditugaskan ke wilayah, sehingga tidak bisa memasukkan pesanan. | BD-22 |
| R-SALES-03 | Check-in GPS kunjungan sales gagal untuk kunjungan yang dibuat dari layar. | BD-22 |

---

## 3. Kartu keputusan (hanya keputusan yang belum selesai)

Setiap kartu memuat dua belas bagian tetap. "Upaya" memakai skala S (kurang dari 2 hari), M (kurang dari 2 minggu), L (lebih lama); ini estimasi teknis kasar, bukan pengukuran. Semua hasil uji otomatis yang disebut berasal dari catatan proyek; tidak dijalankan ulang untuk dokumen ini.

---

### KARTU BD-01 - Diskon transaksi di kasir (POS)

1. **ID Keputusan:** BD-01
2. **Pertanyaan Bisnis:** Apakah kasir boleh memberi diskon pada transaksi POS? Jika ya, dengan aturan apa (nominal atau persen, alasan wajib, siapa boleh, batas)?
3. **Perilaku Sistem Saat Ini:** Tidak ada diskon. Setiap transaksi POS dicatat dengan nilai diskon 0 (terverifikasi di kode checkout POS). Izin "Diskon Kasir" (`kasir_discount`) sudah tersedia di daftar menu tetapi tidak dipakai oleh apa pun, jadi memberikan izin itu tidak berefek. Aturan harga/diskon pada spesifikasi POS masih berstatus asumsi, bukan keputusan.
4. **Pilihan yang Tersedia:**
   - **A.** Tidak ada diskon di POS (tetap seperti sekarang); keputusan tetap ditunda.
   - **B.** Diskon sesuai asumsi spesifikasi (USULAN dari spesifikasi): nominal atau persen, alasan wajib, hanya pemegang izin `kasir_discount`, pembulatan setengah-ke-atas, dibatasi agar total bayar tetap positif.
   - **C.** Diskon terbatas (USULAN variasi): hanya persen dengan batas maksimum yang ditetapkan pemilik; di atas batas perlu persetujuan penyelia.
5. **Opsi yang Direkomendasikan:** **A** (tetap ditunda). Tinjauan independen menilai penundaan masih tepat.
6. **Alasan Bisnis:** Diskon tanpa kebijakan harga yang disetujui adalah risiko integritas harga dan kebocoran; belum ada kebutuhan UAT yang membutuhkannya.
7. **Trade-off:** A: kasir tidak bisa memberi potongan harga (bisa dirasakan di toko; penjualan lewat harga resmi). B/C: fleksibel tetapi butuh aturan persetujuan, laporan diskon, dan pengujian tambahan.
8. **Risiko Jika Ditunda:** Rendah. UAT harus menganggap diskon di luar cakupan.
9. **Alur Kerja yang Terdampak:** Checkout POS, struk, laporan penjualan dan pembayaran, izin `kasir_discount`.
10. **Estimasi Upaya Implementasi:** A: tidak ada. B/C: M (aturan, izin, pengujian positif dan negatif).
11. **Status Penghambat Rilis:** Ditunda. Tidak menghambat UAT maupun produksi.
12. **Kriteria Penerimaan:** Bila A: dokumen cakupan UAT menyatakan diskon di luar cakupan. Bila B/C: kebijakan tertulis disetujui keuangan, izin ditegakkan di sisi server, ada uji untuk pengguna dengan dan tanpa izin, total tidak pernah nol atau negatif.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-01 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-02 - Rekonsiliasi pembayaran non-tunai yang "terverifikasi di luar tetapi checkout gagal"

1. **ID Keputusan:** BD-02
2. **Pertanyaan Bisnis:** Jika uang transfer/e-wallet sudah diterima dan diverifikasi kasir tetapi pencatatan transaksi di sistem gagal, bagaimana prosedur resmi untuk mencocokkan, mengembalikan, atau menghapusbukukan dana itu, dan siapa yang berhak menyelesaikannya?
3. **Perilaku Sistem Saat Ini:** Sistem menolak transaksi dengan aman (tidak ada pesanan, faktur, pembayaran, atau pemotongan stok) dan menulis catatan audit bahwa dana mungkin sudah diterima dan perlu direkonsiliasi manual. Tidak ada pengembalian dana otomatis dan tidak ada status rekonsiliasi di sistem. Tidak ada penutupan kas/shift harian maupun status "sudah direkonsiliasi".
4. **Pilihan yang Tersedia:**
   - **A.** Tetap manual: keuangan menulis prosedur tertulis di luar sistem (siapa mencocokkan, ke mana dicatat), tanpa perubahan sistem.
   - **B.** Catatan rekonsiliasi di sistem (USULAN dari backlog): kunci = referensi verifikasi + ID korelasi; status: terbuka / dicocokkan dengan percobaan ulang / dikembalikan di luar sistem / dihapusbukukan; pihak yang berwenang menyelesaikan; pengaman agar percobaan ulang tidak membayar dua kali.
   - **C.** B diperluas menjadi penutupan harian minimal per kasir dan metode pembayaran (USULAN tinjauan independen; butuh kebijakan keuangan terlebih dahulu).
5. **Opsi yang Direkomendasikan:** **A sekarang**, lalu bahas B (dan perluasan C) bersama keuangan sebelum dibangun.
6. **Alasan Bisnis:** Kejadian ini jarang tetapi melibatkan uang pelanggan; tidak boleh ada dana "tanpa pemilik". Kebijakan keuangan belum ada, dan sistem tidak boleh mengarang status gateway atau pengembalian dana.
7. **Trade-off:** A murah tetapi bergantung disiplin manusia dan tidak bisa diaudit di sistem. B/C lebih tertib tetapi perlu perubahan basis data dan kebijakan hapus-buku.
8. **Risiko Jika Ditunda:** Dana pelanggan yang tertahan bisa terlewat; selisih kas tidak terlihat.
9. **Alur Kerja yang Terdampak:** Checkout non-tunai POS (D6), kasir, keuangan, laporan pembayaran.
10. **Estimasi Upaya Implementasi:** A: S (dokumen). B: M. C: M-L.
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi, asalkan prosedur manual sementara ditulis.
12. **Kriteria Penerimaan:** Prosedur tertulis disetujui keuangan; bila B/C, ada laporan yang mereproduksi prosedur itu, status hanya diubah oleh pihak berwenang, dan percobaan ulang tidak menggandakan pembayaran.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-02 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-03 - Penyimpanan data pribadi pembeli walk-in (nama dan telepon)

1. **ID Keputusan:** BD-03
2. **Pertanyaan Bisnis:** Berapa lama nama dan nomor telepon pembeli walk-in boleh disimpan, siapa boleh melihatnya, dan kapan dianonimkan atau dihapus? Perlu ditinjau bersama penasihat hukum sesuai peraturan pelindungan data pribadi Indonesia.
3. **Perilaku Sistem Saat Ini:** Nama/telepon bersifat opsional dan disimpan di tabel terpisah yang menempel pada pesanan (tidak bisa dihapus selama pesanan ada). Hanya terlihat lewat struk POS bagi pengguna berwenang; tidak muncul di riwayat, catatan audit, atau analitik; struk mencetak nama saja. Tidak ada batas waktu simpan maupun fitur penghapusan/anonimisasi.
4. **Pilihan yang Tersedia:**
   - **A.** Tetap opsional dengan akses terbatas seperti sekarang sampai kebijakan disetujui.
   - **B.** Jangan kumpulkan nomor telepon di produksi sampai kebijakan ada (bidang dimatikan atau dikosongkan lewat prosedur kasir).
   - **C.** Kebijakan retensi dengan anonimisasi otomatis setelah N hari (USULAN; N, dasar hukum, dan perlakuan di cadangan ditetapkan pemilik dan hukum).
5. **Opsi yang Direkomendasikan:** **A** untuk UAT; sebelum produksi pilih **C** (atau **B** bila kebijakan belum rampung).
6. **Alasan Bisnis:** Data pribadi tanpa masa simpan adalah risiko hukum dan reputasi yang tumbuh seiring waktu; tinjauan independen menilai ini menghambat produksi bila data walk-in dikumpulkan tanpa kebijakan.
7. **Trade-off:** B menghilangkan risiko tetapi kehilangan kemampuan menghubungi pelanggan walk-in. C memerlukan fitur baru dan keputusan tentang cadangan lama.
8. **Risiko Jika Ditunda:** Data pribadi menumpuk tanpa aturan; kewajiban hukum bisa terlanggar. Berinteraksi dengan masa simpan cadangan (BD-09).
9. **Alur Kerja yang Terdampak:** Checkout POS pembeli walk-in, struk, cadangan data, kepatuhan.
10. **Estimasi Upaya Implementasi:** A: tidak ada. B: S. C: M.
11. **Status Penghambat Rilis:** Menghambat Produksi bila data walk-in dikumpulkan di produksi sebelum kebijakan ada; tidak menghambat UAT.
12. **Kriteria Penerimaan:** Kebijakan tertulis ditinjau hukum dan disetujui pemilik; implementasi mematuhi masa simpan; akses tetap terbatas; masa simpan cadangan selaras dengan kebijakan ini.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-03 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-05 - Nilai batas laju permintaan (rate limit) di produksi

1. **ID Keputusan:** BD-05 (arah sudah disetujui; yang diputuskan sekarang adalah **nilai produksi**)
2. **Pertanyaan Bisnis:** Berapa jumlah permintaan per menit per pengguna yang diizinkan di produksi, dan untuk jenis aksi apa saja dibuat batas khusus?
3. **Perilaku Sistem Saat Ini:** Batas umum 60 permintaan per menit per pengguna tidak diubah. Batas per kategori (pencarian cepat, laporan, checkout POS, verifikasi pembayaran, pembalikan pembayaran) sudah ada tetapi **tidak aktif** (default tanpa batas tambahan). Batas login ditinjau dan tidak diubah. Pada pengukuran lokal, satu pengguna beruntun dapat terkena kode 429 pada separuh sampai hampir semua permintaan karena satu halaman memanggil beberapa data sekaligus.
4. **Pilihan yang Tersedia:**
   - **A.** Tetap 60 per menit dan kategori nonaktif.
   - **B.** Aktifkan kategori dengan nilai usulan (**USULAN, target validasi, bukan kebijakan produksi**): umum 120, pencarian 180, laporan 30, checkout POS 30, verifikasi pembayaran 20, refund/pembalikan 10 per menit.
   - **C.** Naikkan hanya batas umum (mis. 120) tanpa kategori.
5. **Opsi yang Direkomendasikan:** **B**, diterapkan **setelah** pengukuran beban kerja yang mewakili produksi; sampai itu **A**.
6. **Alasan Bisnis:** Batas yang terlalu ketat membuat pengguna melihat galat saat memakai aplikasi normal; batas yang terlalu longgar membuka penyalahgunaan. Angka yang tepat butuh data nyata.
7. **Trade-off:** B lebih tepat sasaran tetapi lebih banyak pengaturan; C sederhana tetapi tidak melindungi aksi mahal.
8. **Risiko Jika Ditunda:** Pengguna kasir/admin dapat melihat galat 429 pada pemakaian ramai; angka produksi belum teruji.
9. **Alur Kerja yang Terdampak:** Semua halaman (pemuatan data), checkout POS, verifikasi pembayaran, laporan.
10. **Estimasi Upaya Implementasi:** S (konfigurasi) setelah pengukuran; pengukurannya sendiri M.
11. **Status Penghambat Rilis:** Menghambat Produksi (nilai).
12. **Kriteria Penerimaan:** Nilai disetujui tertulis; dibuktikan dengan pengukuran pada lingkungan mirip produksi (topologi proxy diverifikasi); penggunaan normal tidak memicu 429; nilai login tidak melemah.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-05 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-06 - Anggaran waktu respons (P95)

1. **ID Keputusan:** BD-06 (arah sudah disetujui: angka diperlakukan sebagai target teknis, bukan standar industri)
2. **Pertanyaan Bisnis:** Setujukah tabel target waktu respons berikut dijadikan ukuran lulus/gagal setelah pengukuran dilakukan?
3. **Perilaku Sistem Saat Ini:** Tidak ada anggaran yang ditegakkan dan **tidak ada anggaran yang terverifikasi**. Hanya ada pengukuran lokal non-produksi (server pengembangan, data kecil, satu klien); contohnya `GET /api/health` P95 sekitar 77 ms dengan OPcache aktif vs 3.487 ms tanpa OPcache; dasbor lokal P95 325 ms. Pengukuran pada data berukuran produksi, php-fpm, dan konkurensi belum ada.
4. **Pilihan yang Tersedia:**
   - **A.** Setujui tabel usulan (di bawah) sebagai target, dengan protokol ukur di `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md`; "lulus" hanya bila protokol dijalankan.
   - **B.** Setujui dengan perubahan angka (pemilik menyebut operasi dan angkanya).
   - **C.** Tidak menetapkan anggaran; hanya pantau dan laporkan.
5. **Opsi yang Direkomendasikan:** **A**, lalu jalankan pengukuran sebelum produksi.
6. **Alasan Bisnis:** Tanpa target, "cepat" tidak punya arti dan regresi kinerja tidak terdeteksi.
7. **Trade-off:** Target terlalu ketat memicu pekerjaan yang tidak perlu; terlalu longgar tidak melindungi pengalaman kasir. Beberapa kontrol keamanan (hash kata sandi, penguncian data, audit) sengaja tidak boleh dikorbankan demi angka.
8. **Risiko Jika Ditunda:** Kinerja produksi tetap **NOT VERIFIED**; hal ini menghambat keputusan rilis.
9. **Alur Kerja yang Terdampak:** Login, sesi, pencarian produk, scan barcode, checkout POS, verifikasi pembayaran, detail faktur, pembaruan pengiriman, dasbor.
10. **Estimasi Upaya Implementasi:** Persetujuan: S. Pengukuran pada data produksi dan php-fpm: M.
11. **Status Penghambat Rilis:** Menghambat Produksi.
12. **Kriteria Penerimaan:** Tabel disetujui; protokol (lingkungan acuan, ukuran data, konkurensi, pemanasan, metode) dijalankan; hasil LULUS/GAGAL/BELUM DIJALANKAN dicatat per operasi tanpa menaikkan batas waktu untuk menutupi latensi.

**Tabel target P95 yang diusulkan (USULAN, milidetik):** login 1500; sesi pengguna 300; scan barcode 300; pencarian produk 500; checkout POS 1000; verifikasi pembayaran 1000; detail faktur 500; pembaruan pengiriman 1000; dasbor 1500. (Operasi lain, mis. membuat pesanan, belum punya target.)

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-06 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-09 - Kebijakan cadangan data dan pemulihan (RPO, RTO, retensi)

1. **ID Keputusan:** BD-09
2. **Pertanyaan Bisnis:** Berapa banyak data (waktu) yang boleh hilang jika terjadi bencana (RPO), berapa lama sistem boleh mati (RTO), berapa lama cadangan disimpan, di mana disimpan di luar server, siapa memegang kunci enkripsi, dan apakah perlu pemulihan ke titik waktu tertentu (PITR)?
3. **Perilaku Sistem Saat Ini:** Ada **runbook dan skrip latihan pemulihan yang diusulkan**. Latihan sudah dijalankan satu kali pada kontainer uji sekali pakai dengan data fiktif kecil dan **LULUS** (dump, enkripsi, checksum, pulihkan ke basis data baru, cek jumlah baris, batasan, pemicu audit, rekonsiliasi stok). Itu **bukan bukti waktu pemulihan produksi**. **Belum ada** cadangan terjadwal di produksi, salinan di luar server, peringatan jika cadangan gagal, maupun PITR. Tidak ada klaim bahwa RPO atau RTO apa pun telah dicapai.
4. **Pilihan yang Tersedia:**
   - **A.** Cadangan malam terenkripsi ke luar server + latihan pulih triwulanan; RPO 24 jam, RTO 4 jam, retensi 7 harian/4 mingguan/6 bulanan (semua **USULAN**).
   - **B.** A ditambah WAL archiving/PITR (RPO sekitar 1 jam, USULAN; biaya dan operasi lebih besar).
   - **C.** Cadangan manual berkala tanpa otomasi dan tanpa peringatan (tidak direkomendasikan).
5. **Opsi yang Direkomendasikan:** **A**; tambahkan B hanya bila bisnis membutuhkan RPO di bawah 24 jam.
6. **Alasan Bisnis:** Basis data memuat riwayat keuangan dan stok; kehilangannya tidak dapat dibangun ulang. Cadangan yang hanya ada di server yang sama bukan cadangan.
7. **Trade-off:** A: sampai satu hari transaksi dapat hilang. B: kehilangan jauh lebih kecil tetapi butuh infrastruktur dan keahlian tambahan. Retensi lebih panjang menambah biaya dan memperpanjang masa data pribadi (terkait BD-03).
8. **Risiko Jika Ditunda:** Tidak ada pemulihan terjamin bila server rusak; cadangan yang gagal diam-diam adalah mode kegagalan paling umum.
9. **Alur Kerja yang Terdampak:** Seluruh data transaksi (pesanan, pembayaran, stok, audit), operasi infrastruktur, kepatuhan retensi.
10. **Estimasi Upaya Implementasi:** A: M (jadwal, lokasi luar server, kunci, peringatan, latihan pada data produksi). B: L.
11. **Status Penghambat Rilis:** Menghambat Produksi.
12. **Kriteria Penerimaan:** RPO, RTO, retensi, lokasi, dan pemegang kunci tertulis dan disetujui; cadangan terjadwal berjalan dengan peringatan gagal; latihan pulih pada data berukuran produksi mencatat waktu nyata dan dibandingkan dengan RTO; ulang tiap triwulan.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-09 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-10 - Upgrade kerangka kerja Laravel

1. **ID Keputusan:** BD-10
2. **Pertanyaan Bisnis:** Apakah bisnis akan meng-upgrade Laravel 11.56.1 ke versi mayor yang masih didukung (12.x atau 13.x) sebelum produksi, atau menerima secara tertulis risiko versi sekarang untuk jangka waktu tertentu?
3. **Perilaku Sistem Saat Ini:** Aplikasi memakai Laravel 11. Pemeriksaan dependensi melaporkan **27 advisori keamanan** yang perbaikannya hanya ada di versi 12.x/13.x. **Keberlakuan advisori itu pada aplikasi ini sedang dianalisis terpisah**; dokumen ini tidak menyimpulkan bahwa semuanya dapat dieksploitasi. Mitigasi yang ada: nginx sebagai batas kepercayaan, otorisasi per permintaan (RBAC), pembatasan login. Dependensi lain (dompdf, symfony, Next.js) sudah di-patch.
4. **Pilihan yang Tersedia:**
   - **A.** Upgrade sebagai pekerjaan tersendiri sebelum produksi, dengan tes paritas PostgreSQL dan tes konkurensi sebagai jaring pengaman.
   - **B.** Produksi tetap di Laravel 11 dengan penerimaan risiko tertulis oleh pemilik, mitigasi dicatat, dan upgrade dijadwalkan setelah rilis.
   - **C.** Tunda tanpa jadwal (tidak direkomendasikan).
5. **Opsi yang Direkomendasikan:** **A** direncanakan; **B** hanya sebagai jembatan bila rilis lebih dulu, dengan penerimaan tertulis dan tanggal upgrade.
6. **Alasan Bisnis:** Versi tanpa dukungan penuh meningkatkan risiko keamanan seiring waktu; tetapi upgrade mayor berisiko regresi dan memengaruhi penjadwalan.
7. **Trade-off:** A: menunda tanggal rilis, ada biaya uji ulang. B: rilis lebih cepat dengan paparan risiko yang diterima.
8. **Risiko Jika Ditunda:** Paparan advisori tetap terbuka; analisis keberlakuan menentukan seberapa serius.
9. **Alur Kerja yang Terdampak:** Seluruh aplikasi API (pesanan, pembayaran, stok, penjadwalan), pipeline rilis.
10. **Estimasi Upaya Implementasi:** L (proyek kompatibilitas dan regresi, bukan tambalan).
11. **Status Penghambat Rilis:** Tidak menghambat dengan penerimaan risiko tertulis; menghambat Produksi bila pemilik tidak menerima risikonya.
12. **Kriteria Penerimaan:** Keputusan A atau B tertulis; bila A: suite tes SQLite, PostgreSQL (paritas dan konkurensi), frontend, dan E2E lulus pada versi baru dan pemeriksaan dependensi tidak lagi melaporkan advisori yang diketahui; bila B: penerimaan risiko bertanda tangan dengan tanggal upgrade dan hasil analisis keberlakuan terlampir.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-10 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-11 - Pengaman browser (CSP, HSTS) dan penyimpanan token login

1. **ID Keputusan:** BD-11
2. **Pertanyaan Bisnis:** Apakah bisnis ingin menambah pengaman browser (CSP bertahap dan HSTS), dan apakah token login perlu dipindah dari penyimpanan browser ke cookie yang tidak bisa dibaca skrip (httpOnly)?
3. **Perilaku Sistem Saat Ini:** Aplikasi web belum punya CSP maupun HSTS. Token login disimpan di penyimpanan browser sehingga celah skrip (XSS) berarti pengambilalihan sesi. Mitigasi tidak langsung: unggah logo SVG kini hanya menerima SVG pasif, dan folder unggahan dilindungi CSP sandbox di nginx (konfigurasi di repositori, **belum diuji pada proxy produksi**).
4. **Pilihan yang Tersedia:**
   - **A.** CSP mode lapor-saja dahulu lalu ditegakkan; HSTS hanya setelah topologi TLS final terverifikasi; token tetap di browser dengan risiko diterima.
   - **B.** A ditambah pemindahan token ke cookie httpOnly (mengubah kontrak login dan model perlindungan CSRF).
   - **C.** Tidak ada perubahan.
5. **Opsi yang Direkomendasikan:** **A**.
6. **Alasan Bisnis:** Memperkecil dampak celah skrip tanpa risiko mematahkan aplikasi; HSTS yang keliru sulit dibatalkan.
7. **Trade-off:** A bertahap dan aman tetapi memakan waktu; B lebih kuat tetapi perubahan besar; C tanpa biaya tetapi risiko sesi tetap.
8. **Risiko Jika Ditunda:** Satu celah XSS dapat berubah menjadi pengambilalihan sesi.
9. **Alur Kerja yang Terdampak:** Seluruh halaman web, login/logout, header nginx.
10. **Estimasi Upaya Implementasi:** A: M. B: L.
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi.
12. **Kriteria Penerimaan:** CSP lapor-saja aktif dan laporan ditinjau sebelum ditegakkan; HSTS aktif hanya setelah TLS final diverifikasi pada lingkungan nyata; bila B, uji login/logout, CSRF, dan E2E lulus.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-11 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-12 - Tata kelola rilis: gerbang CI dan persetujuan produksi

1. **ID Keputusan:** BD-12
2. **Pertanyaan Bisnis:** Bagaimana perubahan kode boleh sampai ke produksi, dan siapa yang harus menyetujuinya?
3. **Perilaku Sistem Saat Ini (terverifikasi pada alur kerja yang tersimpan di commit terakhir repositori; perubahan draf yang sedang disiapkan terpisah belum menjadi bagian dari keadaan ini):** **Setiap dorongan (push) ke cabang `main` langsung memicu alur kerja deploy produksi** (`deploy-vps.yml`): masuk ke server lewat SSH, menarik `main`, lalu menjalankan skrip deploy. Alur ini **tidak menunggu** pemeriksaan kualitas (`ci.yml`). Alur kerja deploy juga dapat dijalankan manual dengan lingkungan produksi sebagai default. Alur CI sudah ditulis (tes backend SQLite dan PostgreSQL, pemeriksaan tipe, tes frontend, build) tetapi **belum pernah dijalankan di GitHub**. Desain tata kelola CI/CD sedang disiapkan secara terpisah.
4. **Pilihan yang Tersedia:**
   - **A.** Pertahankan seperti sekarang (push ke `main` = deploy produksi). Tidak direkomendasikan.
   - **B.** Gerbang minimum: deploy hanya berjalan bila pemeriksaan CI lulus (setelah CI berhasil berjalan pertama kali di GitHub).
   - **C.** Proses sasaran penuh (USULAN): cabang fitur, pull request, CI wajib, tinjauan, penggabungan terkendali, staging, persetujuan produksi yang eksplisit, verifikasi kesehatan setelah deploy, dan prosedur rollback.
5. **Opsi yang Direkomendasikan:** **C** sebagai sasaran; **B** sebagai langkah pertama yang bisa segera dilakukan.
6. **Alasan Bisnis:** Perubahan yang belum diperiksa tidak boleh bisa langsung mengubah sistem yang menangani uang dan stok pelanggan; harus ada jejak persetujuan dan jalan kembali.
7. **Trade-off:** C memperlambat setiap rilis dan menambah langkah manusia, tetapi menurunkan risiko rilis rusak; B lebih ringan tetapi tidak ada tinjauan manusia atau staging.
8. **Risiko Jika Ditunda:** Satu penggabungan yang keliru (atau satu dorongan tak sengaja) dapat mengubah produksi tanpa pemeriksaan. Sampai ada keputusan, hindari mendorong ke `main` tanpa kesengajaan.
9. **Alur Kerja yang Terdampak:** Seluruh proses rilis; semua tim yang mengubah kode; waktu respons insiden.
10. **Estimasi Upaya Implementasi:** B: S-M. C: M-L (pengaturan repositori, lingkungan staging, persetujuan, rollback).
11. **Status Penghambat Rilis:** Menghambat Produksi.
12. **Kriteria Penerimaan:** Pengaturan repositori (proteksi cabang, pemeriksaan wajib, persetujuan lingkungan produksi) diterapkan **dengan otorisasi tertulis pemilik repositori**; percobaan: dorongan langsung ke `main` ditolak atau tidak men-deploy; deploy hanya setelah CI lulus dan persetujuan; verifikasi kesehatan otomatis; prosedur rollback dicoba.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-12 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-13 - Arti "outlet nonaktif" dan tata kelola pendaftaran outlet

1. **ID Keputusan:** BD-13 (menyelesaikan temuan P1 A-08; juga A-09)
2. **Pertanyaan Bisnis:** Apa yang terjadi bila sebuah outlet dinonaktifkan (tutup atau menunggak)? Bolehkah masih memesan, melihat saldo, atau membayar? Dan apakah pendaftaran outlet baru perlu persetujuan admin?
3. **Perilaku Sistem Saat Ini:** Status nonaktif hanya memengaruhi daftar dan filter. Layanan pembuat pesanan tidak memeriksanya, sehingga outlet nonaktif tetap bisa membuat pesanan lewat jalur outlet, sales, maupun draf (terverifikasi di kode: satu-satunya pemeriksaan aktif/nonaktif di layanan itu ada pada promosi). Akun login outlet punya status sendiri. Pendaftaran mandiri langsung membuat outlet dan pengguna aktif; pembuatan outlet lewat jalur lama tidak tercatat di audit.
4. **Pilihan yang Tersedia:**
   - **A.** Outlet nonaktif **tidak bisa membuat pesanan baru**; riwayat, faktur, dan pembayaran tetap terlihat dan dapat dibayar; login tetap bisa untuk melihat.
   - **B.** A ditambah blokir login.
   - **C.** Tidak ada perubahan (nonaktif hanya urusan tampilan).
   - **Pertanyaan tambahan, pendaftaran mandiri:** **R1** outlet baru nonaktif sampai admin mengaktifkan; **R2** tetap aktif dengan catatan audit.
5. **Opsi yang Direkomendasikan:** **A**; untuk pendaftaran, pemilik memilih R1 atau R2 (kedua opsi masih disertai pencatatan audit).
6. **Alasan Bisnis:** Aturan tersempit yang memberi kontrol yang sudah dijanjikan layar; pelanggan menunggak tetap dapat melunasi.
7. **Trade-off:** B menghentikan pelanggan melunasi atau melihat saldo; R1 memperlambat penerimaan pelanggan baru.
8. **Risiko Jika Ditunda:** Kontrol terhadap pelanggan menunggak/tutup tidak berfungsi; setiap pesanan masih perlu persetujuan admin sehingga kerusakan terbatas.
9. **Alur Kerja yang Terdampak:** Pembuatan pesanan (outlet, sales, draf), master data outlet, pendaftaran, pembayaran.
10. **Estimasi Upaya Implementasi:** S (satu penjaga dan uji, kalimat pada layar); R1: S-M.
11. **Status Penghambat Rilis:** Penjaga pesanan: Menghambat UAT dan Menghambat Produksi. Persetujuan pendaftaran: tidak menghambat.
12. **Kriteria Penerimaan:** Outlet nonaktif yang memesan memperoleh penolakan jelas (422) dari jalur outlet, sales, dan draf; pesanan, faktur, dan pembayaran yang ada tidak terpengaruh; kedua jalur pembuatan outlet tercatat di audit.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-13 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-14 - Kredit default, penahanan kredit, dan audit termin pembayaran

1. **ID Keputusan:** BD-14 (menyelesaikan temuan P1 A-13; juga A-14, A-10, A-19)
2. **Pertanyaan Bisnis:** Berapa batas kredit untuk outlet baru? Haruskah outlet yang punya faktur menunggak lama ditahan dari pesanan baru, dan setelah berapa hari?
3. **Perilaku Sistem Saat Ini:** Jika outlet tidak punya baris batas kredit, sistem menganggap **tak terbatas** (terverifikasi di kode). Pendaftaran dan pembuatan admin tidak membuat baris batas. Tidak ada layar admin untuk mengatur batas atau termin di aplikasi web. Layar persetujuan pesanan tidak menampilkan eksposur (batas, terpakai, tersisa). Faktur menunggak tidak memengaruhi kredit. Perubahan termin tidak tercatat di audit; tidak ada peringatan bila batas diset di bawah eksposur.
4. **Pilihan yang Tersedia:**
   - **A.** Outlet baru **tanpa kredit (batas 0)** sampai admin menetapkan; layar persetujuan menampilkan batas, eksposur, tersedia; **penahanan kredit** bila ada faktur menunggak lebih dari N hari (N dan pengecualian ditetapkan keuangan); perubahan termin diaudit.
   - **B.** Batas default tertentu untuk outlet baru (nilai ditetapkan keuangan) plus tampilan eksposur dan audit.
   - **C.** Tetap tanpa batas; hanya tambahkan tampilan eksposur dan audit termin.
5. **Opsi yang Direkomendasikan:** **A**. Keputusan tambahan: untuk outlet yang sudah ada tanpa batas, tetap tak terbatas sampai ditinjau, atau diisi massal.
6. **Alasan Bisnis:** Default tak terbatas adalah eksposur piutang tertinggi yang diizinkan proses; pilihan A konservatif dan dapat dibalik.
7. **Trade-off:** Default 0 dapat menghambat pelanggan baru yang sah sampai admin bertindak; penahanan kredit mungkin perlu pengecualian.
8. **Risiko Jika Ditunda:** Eksposur piutang per outlet tak terbatas; rem satu-satunya adalah persetujuan admin per pesanan yang dibuat tanpa melihat angka eksposur.
9. **Alur Kerja yang Terdampak:** Pendaftaran/pembuatan outlet, pembuatan dan persetujuan pesanan, faktur menunggak, dasbor.
10. **Estimasi Upaya Implementasi:** Tampilan eksposur dan audit: S. Default, layar batas/termin, penahanan kredit: M.
11. **Status Penghambat Rilis:** Tampilan eksposur: tidak menghambat. Default: Menghambat UAT bila UAT memuat skenario kredit; Menghambat Produksi.
12. **Kriteria Penerimaan:** Persetujuan menampilkan eksposur; outlet baru (termasuk yang mendaftar sendiri) berperilaku sesuai default yang disetujui; penahanan kredit terkodekan dan teruji; perubahan termin muncul di Audit Log dengan nilai sebelumnya; ada uji untuk outlet yang mendaftar sendiri.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-14 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-15 - Penyelesaian pesanan B2B: pengiriman gagal, ambil sendiri, retur, batal sendiri

1. **ID Keputusan:** BD-15 (menyelesaikan temuan P1 C-01 dan C-02; juga C-13, C-15, C-09, C-07; memperluas BD-08)
2. **Pertanyaan Bisnis:** Setelah pengiriman gagal, apa langkah resminya (kirim ulang atau batalkan)? Apakah pelanggan B2B mengambil barang sendiri? Boleh outlet membatalkan pesanannya sendiri sebelum disetujui? Siapa boleh menandai "terkirim"?
3. **Perilaku Sistem Saat Ini:** Setiap pesanan hanya boleh punya satu pengiriman dan status "gagal" bersifat final (terverifikasi di struktur data). Pembatalan ditolak (kode 409) bila pengiriman sudah berjalan (kebijakan BD-08). Akibatnya pesanan tetap "Confirmed", stok tetap terpotong, kredit tetap terpakai, faktur tetap belum dibayar dan jatuh tempo; pembayaran tidak mungkin karena butuh status "Delivered". Tidak ada jalur ambil sendiri untuk B2B (hanya POS). Alasan gagal tidak wajib untuk B2B (wajib untuk POS). Barang rusak/retur B2B tidak punya aturan. Pengiriman parsial tidak didukung.
4. **Pilihan yang Tersedia:**
   - **A.** Setelah gagal, admin memilih **satu percobaan lagi** atau **membatalkan dengan konfirmasi eksplisit "barang sudah kembali ke gudang"** (memakai kompensasi stok BD-08); alasan gagal wajib; bila ambil sendiri nyata, tambah langkah serah-terima tanpa catatan pengiriman; retur penuh B2B **ditunda** (BD-21); outlet boleh membatalkan pesanan "Baru" sendiri; "terkirim" hanya oleh sopir yang ditugaskan atau admin.
   - **B.** Hanya percobaan ulang (tanpa jalur pembatalan).
   - **C.** Hanya pembatalan dengan konfirmasi gudang (tanpa percobaan ulang).
5. **Opsi yang Direkomendasikan:** **A**. Pemilik juga menjawab: apakah ambil sendiri B2B benar-benar ada (belum terverifikasi).
6. **Alasan Bisnis:** Menghilangkan pesanan beku dan tagihan jatuh tempo untuk barang yang tidak pernah sampai, dengan perubahan kecil dan tanpa mengarang kebijakan retur.
7. **Trade-off:** Tanpa retur penuh, sengketa barang yang sudah terkirim tetap manual di luar sistem; langkah konfirmasi gudang menambah satu tugas.
8. **Risiko Jika Ditunda:** Setiap kegagalan lapangan membekukan pesanan, membuat piutang jatuh tempo palsu, dan mengunci kredit outlet sampai data diubah manual. Ini terjadi pada frekuensi operasional, bukan kasus langka.
9. **Alur Kerja yang Terdampak:** Pengiriman B2B, status pesanan, faktur dan pembayaran, kredit, stok (kompensasi BD-08), POS tidak berubah.
10. **Estimasi Upaya Implementasi:** M (jalur status, uji per cabang); ambil sendiri: M tambahan; antarmuka batal admin dan penugasan ulang sopir: M.
11. **Status Penghambat Rilis:** Menghambat UAT dan Menghambat Produksi untuk jalur pengiriman gagal. Jika belum diputuskan, UAT dijalankan sebagai skenario "celah yang diketahui" dengan jawaban bisnis dicatat.
12. **Kriteria Penerimaan:** Pengiriman gagal membuat pesanan berada pada status terdokumentasi yang dapat ditindak; tidak ada faktur yang dapat ditagih untuk barang tak terkirim; catatan mutasi stok dan saldo cocok; satu uji per cabang; pesanan ambil sendiri dapat dibayar tanpa catatan pengiriman (bila ada).

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-15 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-16 - Pengakuan penjualan, definisi piutang, dan dasar termin

1. **ID Keputusan:** BD-16 (kluster temuan K1 dan K3)
2. **Pertanyaan Bisnis:** Kapan sebuah penjualan B2B dihitung sebagai "penjualan" (saat dipesan, disetujui, atau dikirim)? Apa definisi satu angka "piutang"? Kapan hitungan jatuh tempo dimulai?
3. **Perilaku Sistem Saat Ini:** Dasbor menghitung pesanan "Baru" yang belum disetujui sebagai penjualan; capaian target sales hanya menghitung pesanan dikonfirmasi ke atas; metrik faktur mulai dari persetujuan. Ada tiga angka "piutang" (jendela pesanan, saldo faktur, titik waktu) dan tidak ada tampilan umur piutang. Jatuh tempo dan pengingat mulai dari persetujuan, padahal pembayaran baru diterima setelah pengiriman; pengingat bisa dikirim untuk pesanan yang belum terkirim.
4. **Pilihan yang Tersedia:**
   - **A.** Penjualan diakui saat **persetujuan** (B2B) dan saat **checkout** (POS); pesanan "Baru" ditampilkan sebagai angka terpisah "menunggu persetujuan"; piutang = saldo faktur belum dibayar dengan satu tanggal acuan plus umur piutang; termin dihitung dari **pengiriman**; pesanan belum terkirim dikecualikan dari pengingat dan keterlambatan.
   - **B.** Penjualan diakui saat **pengiriman** (USULAN alternatif; lebih konservatif tetapi mengubah angka lebih banyak).
   - **C.** Pertahankan definisi sekarang; hanya beri label aturan di setiap kartu dasbor.
5. **Opsi yang Direkomendasikan:** **A**.
6. **Alasan Bisnis:** Setiap aturan sesuai saat bisnis benar-benar berkomitmen dan tidak membutuhkan buku besar; angka konsisten antar layar.
7. **Trade-off:** Mengubah titik pengakuan mengubah angka dasbor historis; termin dari pengiriman memperpanjang masa penagihan.
8. **Risiko Jika Ditunda:** Dasbor pemilik melebihkan bisnis yang diterima; angka berbeda antar layar untuk outlet yang sama; pelanggan ditagih untuk barang yang belum diterima.
9. **Alur Kerja yang Terdampak:** Dasbor, analitik, kinerja sales, metrik faktur, pengingat, laporan keuangan.
10. **Estimasi Upaya Implementasi:** M (konstanta status bersama, label, satu tampilan umur piutang); filter pengingat: S.
11. **Status Penghambat Rilis:** Tidak menghambat UAT (bandingkan angka dan catat perbedaan). Produksi: tidak menghambat bila diberi label; menghambat bila pemilik mengambil keputusan dari dasbor.
12. **Kriteria Penerimaan:** Satu definisi terdokumentasi; uji memastikan dasbor, capaian target, dan metrik faktur cocok pada satu set data; pemilih pengingat mengabaikan pesanan belum terkirim.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-16 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-17 - Reservasi vs pemotongan stok, dan kedaluwarsa pesanan belum disetujui

1. **ID Keputusan:** BD-17 (temuan C-03, C-12)
2. **Pertanyaan Bisnis:** Haruskah stok dipotong saat pesanan dibuat (seperti sekarang) atau hanya dipesan lalu dipotong saat disetujui/dikirim? Berapa lama pesanan "Baru" boleh menahan stok?
3. **Perilaku Sistem Saat Ini:** Stok dipotong saat pesanan dibuat, tanpa kedaluwarsa; pesanan yang tidak disetujui dapat menahan stok tanpa batas waktu; stok "tertahan" dan "tersedia" tidak dapat dibedakan. Pembatalan sah mengembalikan stok (BD-08).
4. **Pilihan yang Tersedia:**
   - **A.** Pertahankan pemotongan saat dibuat; tambahkan laporan stok yang ditahan pesanan "Baru" dan peringatan bila pesanan belum disetujui setelah N hari.
   - **B.** Pindah ke reservasi lalu potong saat disetujui atau dikirim (perubahan besar pada persetujuan, pembatalan, dan pelaporan).
   - **C.** Pemotongan tetap dan pesanan "Baru" kedaluwarsa otomatis setelah N hari (USULAN variasi; N ditetapkan operasional).
5. **Opsi yang Direkomendasikan:** **A**; tinjau B hanya bila bisnis melaporkan kehabisan stok akibat pesanan tertunda.
6. **Alasan Bisnis:** Model sekarang konsisten dan teruji; masalahnya adalah visibilitas, bukan kebenaran saldo.
7. **Trade-off:** B lebih akurat tetapi proyek lebih besar; C dapat membatalkan pesanan yang sebenarnya sah.
8. **Risiko Jika Ditunda:** Ketersediaan yang terlihat oleh outlet lain dan kasir lebih rendah dari kenyataan.
9. **Alur Kerja yang Terdampak:** Pembuatan dan persetujuan pesanan, persediaan, kasir (ketersediaan), dasbor.
10. **Estimasi Upaya Implementasi:** A: S-M (laporan). B: L. C: M.
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi.
12. **Kriteria Penerimaan:** Bila A: laporan mereproduksi stok yang ditahan pesanan "Baru"; ambang hari tercatat; kebijakan terpilih terdokumentasi dan teruji.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-17 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-18 - Kontrol penyesuaian stok manual dan stock opname

1. **ID Keputusan:** BD-18 (temuan C-10, C-11, A-03)
2. **Pertanyaan Bisnis:** Alasan apa yang wajib dicatat saat stok diubah manual, kapan diperlukan persetujuan kedua, dan kapan stock opname formal diperlukan?
3. **Perilaku Sistem Saat Ini:** Setiap perubahan stok tercatat di catatan mutasi di bawah penguncian, dan pelaku serta waktu tercatat. Menurut tinjauan, ada dua jalur manual tanpa kode alasan atau persetujuan: endpoint mutasi (hingga 1.000.000 unit per permintaan) dan formulir edit produk yang menulis nilai absolut dengan alasan tetap. Tidak ada laporan "catatan mutasi vs saldo" di dalam aplikasi (hanya sebagai uji) dan tidak ada stock opname. Pemeriksaan "stok tidak boleh negatif" di basis data sengaja belum ditambahkan karena ada data lama bersaldo negatif di fixture uji.
4. **Pilihan yang Tersedia:**
   - **A.** Daftar kode alasan (penerimaan, rusak, koreksi hitung, lainnya) pada setiap mutasi manual; persetujuan kedua di atas ambang (nilai ditetapkan gudang dan keuangan); perubahan stok dari formulir produk dialihkan ke jalur mutasi; laporan rekonsiliasi sekarang, stock opname nanti.
   - **B.** Hanya kode alasan dan laporan rekonsiliasi (tanpa persetujuan kedua).
   - **C.** Tidak ada perubahan.
5. **Opsi yang Direkomendasikan:** **A**.
6. **Alasan Bisnis:** Susut stok menjadi dapat dianalisis dan penyimpangan terdeteksi.
7. **Trade-off:** Gesekan kerja gudang bertambah dengan persetujuan kedua; manfaat berupa keterlacakan.
8. **Risiko Jika Ditunda:** Susut dan selisih stok tidak dapat dianalisis; penyimpangan tidak terlihat oleh operator.
9. **Alur Kerja yang Terdampak:** Persediaan, edit produk, laporan stok, audit.
10. **Estimasi Upaya Implementasi:** M (laporan: S).
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi (catatan: pemeriksaan basis data dan laporan menjadi syarat bila data lama dipercaya).
12. **Kriteria Penerimaan:** Setiap mutasi manual punya kode alasan; edit produk tidak dapat mengubah stok di luar jalur mutasi; laporan menyebut produk yang menyimpang.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-18 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-19 - Pembagian tugas di kasir (D6 dan D7 tidak dibuka kembali)

1. **ID Keputusan:** BD-19 (temuan B-04)
2. **Pertanyaan Bisnis:** Haruskah satu orang boleh menjual, memverifikasi sendiri pembayaran non-tunai, dan me-refund transaksi yang sama? Perlu persetujuan penyelia dan/atau laporan harian?
3. **Perilaku Sistem Saat Ini:** Satu pelaku dapat menjual, mengatestasi referensi non-tunai, dan me-refund penjualan yang sama, selama memegang izinnya. Tidak ada peran kasir khusus; kasir saat ini adalah admin atau pemilik yang memegang kunci `kasir*`. D6 (verifikasi non-tunai) dan D7 (refund penuh) menjadikan izin sebagai kontrol dan tidak diubah di sini.
4. **Pilihan yang Tersedia:**
   - **A.** Preset kasir sempit (hanya izin `kasir` edit); refund dan atestasi non-tunai oleh penyelia atau di atas ambang memerlukan persetujuan kedua; laporan harian refund dan pembayaran yang diatestasi sendiri per pelaku.
   - **B.** Hanya laporan harian per pelaku (tanpa persetujuan kedua); untuk situs kecil.
   - **C.** Tidak ada perubahan, dengan penerimaan tertulis atas risiko saat ini.
5. **Opsi yang Direkomendasikan:** **A** (B bila penyelia menjadi hambatan di situs kecil).
6. **Alasan Bisnis:** Mengurangi risiko orang dalam tanpa peran baru dan tanpa mengubah keputusan yang sudah disetujui.
7. **Trade-off:** Penyelia menjadi hambatan; pemilik dapat memilih hanya laporan.
8. **Risiko Jika Ditunda:** Refund atau pencurian oleh orang dalam hanya terdeteksi setelah kejadian lewat peninjauan.
9. **Alur Kerja yang Terdampak:** Kasir (checkout, verifikasi non-tunai, refund), RBAC, pelaporan.
10. **Estimasi Upaya Implementasi:** S-M (preset matriks dan laporan; langkah persetujuan opsional).
11. **Status Penghambat Rilis:** Tidak menghambat, dengan penerimaan tertulis atas paparan saat ini.
12. **Kriteria Penerimaan:** Opsi terpilih terkodekan di matriks izin dan teruji; laporan harian mereproduksi refund dan atestasi per pelaku; D6 dan D7 tidak berubah.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-19 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-20 - Faktur POS pada daftar dan metrik faktur B2B

1. **ID Keputusan:** BD-20 (kluster K2: B-01, B-02, A-17)
2. **Pertanyaan Bisnis:** Haruskah daftar dan metrik faktur untuk keuangan hanya memuat faktur B2B, sementara penjualan POS tetap di dokumen POS?
3. **Perilaku Sistem Saat Ini:** Daftar faktur, PDF, dan metrik faktur tidak memfilter sumber, sehingga faktur POS muncul di antara faktur B2B, menaikkan hitungan terbit dan terbayar dan menarik rata-rata waktu penagihan mendekati 0. PDF POS mencetak penjual teknis sebagai "Nama Outlet". Faktur POS yang sudah di-refund masih tampil "paid". Ini bukan kesalahan piutang.
4. **Pilihan yang Tersedia:**
   - **A.** Daftar dan metrik faktur B2B hanya B2B; struk POS tetap dokumen POS; penanda "refunded" hanya-baca.
   - **B.** Daftar tetap memuat keduanya dengan kolom sumber; hanya metrik yang dibatasi ke B2B.
   - **C.** Tidak ada perubahan.
5. **Opsi yang Direkomendasikan:** **A** (perbaikan metrik sendiri tidak memerlukan keputusan karena D5 sudah disetujui).
6. **Alasan Bisnis:** Angka penagihan keuangan menjadi akurat; pemisahan POS dan B2B yang sudah disetujui (D5) dikonsistenkan.
7. **Trade-off:** Keuangan kehilangan baris POS di daftar itu (tetap ada di riwayat POS).
8. **Risiko Jika Ditunda:** KPI waktu penagihan miring dan daftar keuangan membengkak.
9. **Alur Kerja yang Terdampak:** Faktur, dasbor keuangan, PDF faktur POS.
10. **Estimasi Upaya Implementasi:** S-M.
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi.
12. **Kriteria Penerimaan:** Metrik sama dengan total B2B saja ketika faktur POS disemai; faktur POS yang di-refund bertanda jelas; baris yang tidak boleh berubah tidak dimodifikasi.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-20 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-21 - Penyesuaian piutang dan rekonsiliasi (usulan penundaan)

1. **ID Keputusan:** BD-21 (temuan B-12, B-08, C-13)
2. **Pertanyaan Bisnis:** Kapan dan bagaimana keuangan ingin mengelola nota kredit, penghapusan piutang, kelebihan bayar, uang muka, retur barang, dan prosedur tutup buku/kas?
3. **Perilaku Sistem Saat Ini:** Tidak ada nota kredit B2B, penyesuaian retur, kelebihan bayar, uang muka, atau penghapusan piutang. Tidak ada penutupan kas/shift, status "sudah direkonsiliasi", atau pencocokan bank. Faktur yang disengketakan setelah barang terkirim tetap terbuka dan ditangani manual di luar sistem.
4. **Pilihan yang Tersedia:**
   - **A.** **Tunda** sampai keuangan mendefinisikan kebijakan; dokumentasikan penanganan manual selama itu.
   - **B.** Keuangan mendefinisikan seluruh kebijakan sekarang, lalu dibangun sebagai satu proyek besar.
   - **C.** Bertahap (USULAN): mulai dari satu jenis penyesuaian yang paling sering terjadi (dipilih keuangan), sisanya ditunda.
5. **Opsi yang Direkomendasikan:** **A**.
6. **Alasan Bisnis:** Ini kebijakan akuntansi yang belum didefinisikan; sistem tidak boleh mengarangnya.
7. **Trade-off:** A: sengketa piutang tetap manual dan tidak terekam di sistem. B: biaya dan risiko besar bila kebijakan belum matang.
8. **Risiko Jika Ditunda:** Piutang tidak dapat dikoreksi lewat sistem; selisih kas tidak terlihat.
9. **Alur Kerja yang Terdampak:** Faktur, pembayaran, kasir, pelaporan keuangan.
10. **Estimasi Upaya Implementasi:** A: S (dokumen prosedur manual). B/C: L / M-L.
11. **Status Penghambat Rilis:** Ditunda; tidak menghambat bila prosedur manual terdokumentasi.
12. **Kriteria Penerimaan:** Prosedur manual tertulis dan disetujui keuangan; bila nanti dibuka, kebijakan disetujui dahulu, kemudian ada laporan yang mereproduksi prosedur itu.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-21 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-22 - Model wilayah sales dan kunjungan

1. **ID Keputusan:** BD-22 (menyelesaikan temuan P1 R-SALES-01 dan R-SALES-03; juga R-SALES-04, R-SALES-05)
2. **Pertanyaan Bisnis:** Apakah satu sales memegang satu wilayah? Kunjungan harus selalu terkait outlet? Siapa boleh menandai kunjungan "selesai"? Dan apakah menu Sales masuk cakupan UAT dan rilis?
3. **Perilaku Sistem Saat Ini:** Entri pesanan sales mensyaratkan kolom wilayah pengguna terisi dan sama dengan wilayah outlet. Tidak ada kode, rute, atau layar yang mengisi wilayah pengguna sales (hanya dibaca), sehingga setiap sales mendapat 403 saat memasukkan pesanan kecuali data diubah manual lewat basis data. Formulir kunjungan hanya mengirim teks bebas "target" dan tanggal; outlet opsional. Check-in GPS memerlukan outlet dengan koordinat, sehingga untuk kunjungan tanpa outlet check-in gagal (422). Kunjungan dapat ditandai selesai atau diedit tanpa check-in/out, dan perubahan kunjungan tidak diaudit.
4. **Pilihan yang Tersedia:**
   - **A.** Satu wilayah per sales (sesuai skema yang ada); kunjungan wajib mengaitkan outlet dari wilayah sales; "selesai" hanya lewat check-out kecuali admin menimpa; tambahkan layar penugasan wilayah, audit, dan jumlah kunjungan pada kinerja.
   - **B.** Beberapa wilayah per sales (perlu tabel penghubung).
   - **C.** Menu Sales dinyatakan di luar cakupan UAT dan rilis sampai dibangun (disembunyikan atau ditandai).
5. **Opsi yang Direkomendasikan:** **A**; jika waktu tidak tersedia, **C** untuk UAT.
6. **Alasan Bisnis:** Menu Sales harus dapat dioperasikan ujung ke ujung atau tidak diuji; kontrol bukti kunjungan saat ini tidak berfungsi pada jalur default.
7. **Trade-off:** A tidak mendukung sales dengan banyak wilayah; B lebih fleksibel tetapi lebih besar.
8. **Risiko Jika Ditunda:** UAT akan menguji alur yang tidak dapat dipakai; sales tidak dapat memasukkan pesanan.
9. **Alur Kerja yang Terdampak:** Sales (pesanan, kunjungan, check-in), pengaturan wilayah, kinerja sales, audit.
10. **Estimasi Upaya Implementasi:** A: M. B: M-L. C: S.
11. **Status Penghambat Rilis:** Menghambat UAT bila Sales masuk cakupan UAT (jika tidak, tandai di luar cakupan); Menghambat Produksi bila Sales dirilis.
12. **Kriteria Penerimaan:** Admin menugaskan sales; sales hanya melihat outlet wilayahnya; catatan audit menunjukkan wilayah lama dan baru; kunjungan dari layar membawa outlet; check-in di luar radius ditolak (422) dan di dalam berhasil; pemilik tanpa izin edit ditolak (BD-07).

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-22 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-23 - Persetujuan perubahan izin kritis dan kegagalan catatan audit

1. **ID Keputusan:** BD-23 (temuan R-RBAC-02, R-AUD-02)
2. **Pertanyaan Bisnis:** Haruskah perubahan izin yang menentukan pemisahan tugas (verifikasi pembayaran, pembalikan pembayaran, verifikasi/refund kasir, matriks izin) hanya boleh dilakukan atau disetujui pemilik? Dan bagaimana jika pencatatan audit gagal?
3. **Perilaku Sistem Saat Ini:** Admin dapat menulis ulang sel izin kritis (`payments_verify`, `payments_reverse`, `kasir_verify`, `kasir_refund`, `rbac_matrix`) tanpa persetujuan kedua; perubahan diaudit dan baris pemilik dilindungi. Kegagalan menulis audit sengaja ditelan agar transaksi keuangan tidak gagal; hanya dicatat di log. Catatan audit sendiri tidak dapat diubah atau dihapus (sudah dikeraskan).
4. **Pilihan yang Tersedia:**
   - **A.** Sel kritis hanya bisa diubah pemilik (atau menjadi permintaan yang menunggu persetujuan pemilik); kegagalan audit dipantau dengan peringatan; gagal-tertutup hanya untuk himpunan kecil yang dipilih keuangan; laporan "siapa dapat memverifikasi".
   - **B.** Hanya laporan "siapa dapat memverifikasi" dan peringatan kegagalan audit (tanpa persetujuan).
   - **C.** Tidak ada perubahan.
5. **Opsi yang Direkomendasikan:** **A**.
6. **Alasan Bisnis:** Mencegah satu admin memberi dirinya sendiri hak verifikasi dan pembalikan pembayaran tanpa pengawasan.
7. **Trade-off:** Ketergantungan pada pemilik; gagal-tertutup dapat menghentikan transaksi saat audit bermasalah.
8. **Risiko Jika Ditunda:** Pengendalian internal pembayaran dapat dilewati secara diam-diam, walau tercatat.
9. **Alur Kerja yang Terdampak:** Pengaturan RBAC, pembayaran, kasir, audit.
10. **Estimasi Upaya Implementasi:** S-M.
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi.
12. **Kriteria Penerimaan:** Perubahan admin pada sel kritis ditolak atau menjadi permintaan tertunda; setiap percobaan diaudit; peringatan kegagalan audit aktif.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-23 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

### KARTU BD-24 - Penamaan dan tujuan menu

1. **ID Keputusan:** BD-24 (temuan A-01, A-07, R-WT-01, R-FO-01, R-SET-02)
2. **Pertanyaan Bisnis:** Apakah "Saluran Penjualan" (channel) dan katalog marketplace pemasok dipisahkan? Apa tujuan Worktree dan Operasi Lapangan? Di mana identitas perusahaan disimpan? Apakah pemasok dikelola sebagai data master?
3. **Perilaku Sistem Saat Ini:** Menu "Sales Channel" berbagi halaman dan kunci izin dengan katalog marketplace pemasok, dan belum ada laporan penjualan per saluran. Worktree adalah panduan statis tanpa data (nama status tidak sama dengan yang dipakai sistem, tidak mencakup faktur dan POS). Operasi Lapangan hanya pelacak satu pengiriman, hanya admin/pemilik, sementara labelnya terkesan luas. Identitas perusahaan disimpan dua kali. Tidak ada API untuk menugaskan pemasok ke produk.
4. **Pilihan yang Tersedia:**
   - **A.** Perubahan label dan frontend kecil: pisahkan menjadi dua bagian berlabel; Worktree menjadi panduan yang dikoreksi (angka langsung ditunda); Operasi Lapangan diperluas ke semua pengiriman aktif; satu sumber identitas perusahaan; putuskan apakah pemasok menjadi data master. Tanpa menu baru atau pengelompokan ulang.
   - **B.** Hanya koreksi label dan isi panduan Worktree.
   - **C.** Tidak ada perubahan.
5. **Opsi yang Direkomendasikan:** **A**, setelah rilis.
6. **Alasan Bisnis:** Setiap menu memiliki tujuan yang jelas dan pengguna baru tidak tersesat; tanpa mengubah struktur navigasi yang sudah disetujui (enam grup, lima belas item).
7. **Trade-off:** Biaya kecil pada antarmuka; tidak ada risiko data.
8. **Risiko Jika Ditunda:** Pengguna bingung membedakan konsep; data saluran yang direkam tidak dipakai.
9. **Alur Kerja yang Terdampak:** Menu Saluran Penjualan, marketplace, Worktree, Operasi Lapangan, Pengaturan.
10. **Estimasi Upaya Implementasi:** S-M (A: M).
11. **Status Penghambat Rilis:** Tidak menghambat dengan risiko terdokumentasi.
12. **Kriteria Penerimaan:** Halaman terpisah dan berlabel jelas; panduan Worktree benar; pengatur lalu lintas melihat semua sopir aktif tanpa 403 untuk peran yang diseed; satu sumber identitas perusahaan.

**Keputusan pemilik:** [ ] Setuju opsi __  [ ] Setuju dengan perubahan  [ ] Tunda   Nama/Tanggal: ____
*Status BD-24 di register tidak berubah sampai pemilik yang berwenang menandatangani blok ini.*

---

## 4. Usulan agenda dan urutan lokakarya

Urutan mengikuti prinsip: selesaikan dahulu yang menentukan apakah hasil UAT bermakna; kemudian yang harus tuntas (atau risikonya diterima tertulis) sebelum produksi; terakhir yang tidak menghambat. Tiap blok dikelompokkan menurut jenis pemutus sehingga orang yang tepat hadir.

### Sesi 1 - Sebelum UAT (sekitar 3 jam)
| Blok | Kartu | Pemutus yang harus hadir | Waktu | Keluaran yang dibutuhkan |
|---|---|---|---|---|
| 0. Pembukaan, cakupan UAT | - | Pemilik bisnis | 15 menit | Konfirmasi lingkungan UAT terpisah dengan data fiktif; tidak ada deploy atau push yang diotorisasi oleh lokakarya ini |
| 1. Operasional | **BD-13** (penjaga pesanan), **BD-15** (pengiriman gagal, ambil sendiri), **BD-22** (cakupan Sales: masuk atau tidak UAT) | Manajer operasional, manajer sales, pemilik | 75 menit | Jawaban atau penerimaan "celah yang diketahui" tertulis; apakah ambil sendiri B2B itu nyata |
| 2. Keuangan | **BD-14** (tampilan eksposur; default bila UAT memuat skenario kredit), **BD-16** (hanya agar UAT mencatat definisi yang diharapkan; boleh ditunda) | Keuangan | 45 menit | Default kredit atau keputusan memuat skenario kredit sebagai celah |
| 3. Pemilik bisnis | Tinjau daftar "celah yang diketahui" UAT dan konfirmasi kondisi UAT dari tinjauan independen | Pemilik bisnis | 30 menit | Dokumen cakupan UAT |
| Cadangan waktu | Kartu yang ditunda | - | 15 menit | Daftar pertanyaan terbuka (Lampiran A) |

### Sesi 2 - Sebelum produksi (sekitar 3 jam)
| Blok | Kartu | Pemutus | Waktu | Keluaran |
|---|---|---|---|---|
| 4. Teknis (bisnis memutus dengan masukan teknis) | **BD-12** (proses rilis, otorisasi pengaturan repositori), **BD-05** (nilai batas laju, setelah ada pengukuran), **BD-06** (target P95), **BD-10** (upgrade atau penerimaan risiko), **BD-11** | Pemilik platform, pimpinan teknis | 60 menit | Keputusan proses rilis; jadwal pengukuran; penerimaan risiko tertulis jika perlu |
| 5. Pemilik bisnis | **BD-09** (RPO, RTO, retensi, lokasi, kunci), **BD-03** (retensi data pribadi, bersama hukum), **BD-23**, **BD-24** | Pemilik bisnis, hukum | 60 menit | RPO/RTO/retensi yang disetujui (atau ditunda dengan tanggal); kebijakan data pribadi |
| 6. Keuangan | **BD-02** (prosedur manual sementara), **BD-16**, **BD-20**, **BD-21** (penundaan) | Keuangan | 45 menit | SOP manual rekonsiliasi; definisi penjualan dan piutang |
| 7. Operasional | **BD-17**, **BD-18**, **BD-19** | Manajer operasional, pemilik | 30 menit | Ambang dan kebijakan stok dan kasir, atau penerimaan tertulis |
| 8. Penutup | Peninjauan kartu **BD-01** (tetap ditunda) | Pemilik | 10 menit | Pernyataan bahwa diskon di luar cakupan |

### Pengelompokan ulang menurut jenis pemutus
- **Pemilik bisnis:** BD-03, BD-09, BD-22 (cakupan), BD-23, BD-24; penerimaan risiko untuk BD-10, BD-11, BD-19; BD-12 (otorisasi).
- **Keuangan:** BD-01, BD-02, BD-14, BD-16, BD-20, BD-21.
- **Operasional:** BD-13, BD-15, BD-17, BD-18, BD-19, BD-22.
- **Teknis (bisnis memutus):** BD-05, BD-06, BD-10, BD-11, BD-12.

---

## 5. Ringkasan satu halaman

Semua keputusan di bawah ini masih **belum diputuskan**. Rekomendasi bukan keputusan.

### 5.1 Keputusan yang harus diambil sebelum UAT
UAT bisnis akan menyentuh jalur B2B inti. Empat hal berikut memengaruhi apakah hasil UAT bermakna; bila belum diputuskan, UAT dijalankan dengan "celah yang diketahui" yang dicatat.
1. **BD-13 (penjaga outlet nonaktif):** outlet nonaktif tidak boleh membuat pesanan baru (rekomendasi A).
2. **BD-14 (kredit):** tampilan eksposur pada persetujuan; default kredit outlet baru bila UAT memuat skenario kredit (rekomendasi A).
3. **BD-15 (pengiriman gagal):** satu percobaan lagi atau batal dengan konfirmasi gudang; apakah ambil sendiri nyata (rekomendasi A).
4. **BD-22 (Sales):** buat menu Sales dapat dioperasikan, atau tandai di luar cakupan UAT (rekomendasi A, atau C untuk UAT).

Tambahan: pastikan lingkungan UAT terpisah dengan data fiktif; UAT perangkat keras (pemindai, printer struk) tetap berstatus BLOCKED dan tidak disimulasikan.

### 5.2 Keputusan yang harus diambil sebelum produksi (atau risikonya diterima tertulis)
| Keputusan | Yang dibutuhkan |
|---|---|
| **BD-09** | RPO, RTO, retensi, lokasi di luar server, pemegang kunci; cadangan terjadwal dengan peringatan dan latihan pada data berukuran produksi (belum ada). |
| **BD-12** | Proses rilis dengan gerbang CI dan persetujuan eksplisit; otorisasi pemilik repositori; saat ini push ke `main` langsung men-deploy produksi. |
| **BD-05 dan BD-06** | Nilai batas laju dan target P95 disetujui **setelah** pengukuran pada lingkungan mirip produksi (kinerja produksi belum terverifikasi). |
| **BD-13, BD-14, BD-15** | Implementasi penjaga outlet nonaktif, default kredit, dan jalur pengiriman gagal. |
| **BD-22** | Bila menu Sales dirilis, harus operasional. |
| **BD-03** | Kebijakan data pribadi, bila data walk-in dikumpulkan di produksi. |
| **BD-10** | Upgrade Laravel, atau penerimaan risiko tertulis atas 27 advisori yang dilaporkan (analisis keberlakuan sedang berjalan terpisah). |

**Tidak menghambat dengan risiko terdokumentasi:** BD-02, BD-11, BD-16 (bila diberi label), BD-17, BD-18, BD-19, BD-20, BD-23, BD-24. **Ditunda:** BD-01, BD-21.

Hal lain yang bukan keputusan BD tetapi tetap menjadi syarat produksi: verifikasi proxy dan TLS, hasil UAT bisnis, dan persetujuan produksi yang **belum diberikan**.

---

## Lampiran A - Pertanyaan terbuka untuk pemilik

Gunakan daftar ini untuk mencatat jawaban atau menugaskan penanggung jawab dan tanggal.

**Lintas fungsi / cakupan**
1. Apakah menu Sales masuk cakupan UAT dan rilis pertama? (BD-22)
2. Apakah UAT akan memuat skenario kredit dan batas kredit? (BD-14)
3. Siapa penanggung jawab register yang berwenang mencatat keputusan, dan siapa yang berwenang menandatangani tiap jenis keputusan?

**Kebijakan keuangan**
4. Berapa batas kredit default untuk outlet baru, dan bagaimana nasib outlet yang ada tanpa batas (tetap tak terbatas, atau diisi massal)? (BD-14)
5. Setelah berapa hari faktur menunggak outlet ditahan dari pesanan baru, dan siapa dikecualikan? (BD-14)
6. Kapan penjualan B2B diakui (persetujuan, atau pengiriman)? Apa definisi tunggal "piutang"? Jatuh tempo dihitung dari kapan? (BD-16)
7. Siapa yang boleh menyelesaikan dana non-tunai yang tertahan, dan berapa lama maksimal sebelum dihapusbukukan? (BD-02)
8. Kapan keuangan siap mendefinisikan nota kredit, penghapusan piutang, kelebihan bayar, uang muka, dan prosedur tutup? (BD-21)
9. Apakah faktur POS perlu tetap muncul di daftar faktur keuangan (opsi A atau B)? (BD-20)

**Operasional**
10. Apakah pelanggan B2B pernah mengambil barang sendiri? (BD-15)
11. Setelah pengiriman gagal, berapa kali kirim ulang boleh dicoba, dan siapa mengonfirmasi bahwa barang sudah kembali ke gudang? (BD-15)
12. Apakah outlet boleh membatalkan sendiri pesanan "Baru"? Apakah "terkirim" hanya dicatat sopir atau admin? (BD-15)
13. Apakah outlet nonaktif tetap boleh login untuk melihat saldo dan membayar? Apakah pendaftaran mandiri perlu persetujuan admin? (BD-13)
14. Berapa hari pesanan "Baru" boleh menahan stok sebelum peringatan? (BD-17)
15. Berapa ambang jumlah unit atau nilai untuk persetujuan kedua pada penyesuaian stok, dan siapa yang menyetujui? Apa daftar kode alasan akhirnya? (BD-18)
16. Berapa ambang refund atau atestasi yang memerlukan persetujuan penyelia, dan apakah situs kecil cukup dengan laporan harian? (BD-19)
17. Apakah satu sales cukup memegang satu wilayah? Siapa boleh menimpa aturan "selesai hanya lewat check-out"? (BD-22)

**Pemilik bisnis / hukum**
18. Berapa lama data nama/telepon walk-in boleh disimpan, dan apa dasar hukumnya? Apakah nomor telepon tetap dikumpulkan di produksi sebelum kebijakan ada? (BD-03)
19. Berapa RPO dan RTO yang dapat diterima bisnis? Apakah perlu PITR? Siapa memegang kunci enkripsi cadangan dan di mana salinan luar server disimpan? (BD-09)
20. Berapa lama cadangan berisi data pribadi boleh disimpan? (BD-09, BD-03)
21. Siapa saja yang boleh mengubah izin kritis (verifikasi, pembalikan, refund, matriks izin)? Peristiwa audit mana yang harus gagal-tertutup? (BD-23)
22. Apakah pemasok dikelola sebagai data master? Perlu memisahkan Saluran Penjualan dan katalog marketplace? (BD-24)

**Teknis (diputuskan pemilik platform dengan masukan teknis)**
23. Apakah proses rilis sasaran (cabang fitur, pull request, CI wajib, tinjauan, staging, persetujuan produksi eksplisit, verifikasi kesehatan, rollback) disetujui, dan siapa yang mengotorisasi perubahan pengaturan repositori? (BD-12)
24. Kapan pengukuran produksi-representatif dilakukan agar nilai BD-05 dan BD-06 dapat diputuskan? Apakah tabel P95 yang diusulkan (versi dokumen proposal) disetujui? (BD-05, BD-06)
25. Apakah bisnis menerima risiko Laravel 11 untuk jangka waktu tertentu (sampai tanggal berapa) atau upgrade dilakukan sebelum produksi? Siapa menerima hasil analisis keberlakuan 27 advisori? (BD-10)
26. Apakah CSP bertahap dan HSTS disetujui, dan kapan topologi TLS final dikonfirmasi? Apakah token login dipertahankan di browser? (BD-11)

---

## Lampiran B - Catatan ketidakselarasan antar dokumen sumber (untuk dirapikan penanggung jawab register)

Tidak ada yang mengubah status keputusan; ini hanya untuk menyamakan dokumen.
1. **BD-06, daftar angka P95:** register menyebut login 1500, sesi 300, pencarian produk 300, barcode 200, daftar produk 500, checkout POS 1000, buat pesanan 1000, verifikasi pembayaran 800, detail faktur 500, persediaan 500, penugasan pengiriman 800, dasbor 1500. `PERFORMANCE_BUDGET_PROPOSAL.md` menyatakan menggantikan daftar itu: barcode 300, pencarian 500, verifikasi pembayaran 1000, pembaruan pengiriman 1000, dan tidak ada target untuk buat pesanan, daftar produk, dan persediaan. Kartu BD-06 memakai versi dokumen proposal yang lebih baru; register perlu disinkronkan.
2. **BD-01, label status:** register memuat label "deferred" (tabel pembaruan dan keputusan kemudian; dokumen 07) tetapi juga "PENDING" pada tabel awal Pending. Dokumen ini memakai **DEFERRED** (ditunda).
3. **Kebijakan runtime basis data** (PostgreSQL untuk staging/produksi, SQLite hanya pengembangan dan uji, PostgreSQL otoritas konkurensi): disetujui sebagai arah teknis, tetapi register, laporan uji, dan `00_AUDIT_STATUS.md` masih menyebut "belum diputuskan"; perlu dicatat.
4. **Judul register:** status "In Progress (POS module complete; other modules not yet catalogued)" dan bagian "Pending" di awal register tampak usang karena register kini memuat BD-01 sampai BD-24.
5. **BD-02, cakupan:** register mendefinisikan BD-02 sempit (satu kasus); tinjauan independen merekomendasikan melebarkannya menjadi penutupan harian minimal (B-08) setelah masukan keuangan. Kartu BD-02 menyajikannya sebagai opsi C, bukan menggantikan pertanyaan aslinya.
6. **Temuan C-14 (alasan gagal B2B wajib):** berstatus butir tindakan segera di roadmap (butir 9) tanpa keputusan BD; terverifikasi bahwa saat ini hanya POS yang mewajibkan alasan. Disertakan dalam kartu BD-15.
