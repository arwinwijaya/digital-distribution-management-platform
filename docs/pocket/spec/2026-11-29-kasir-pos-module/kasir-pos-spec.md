# Kasir / POS Module

**Date:** 2026-11-29
**Status:** approved by user 2026-11-29 (scenarios reviewed Clear; design A selected; validation CONDITIONAL PASS with carried risks)
**Author:** pocket-grinding session
**Spec path:** docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md
**Pitch:** ./pitch-exploration.md (Direction A staged via C approved)

---

## Summary
Modul Kasir di dalam platform yang ada: staf pusat memindai/mencari produk, membuat keranjang, menahan transaksi, checkout, dan mendapat invoice + struk/PDF. Penjualan POS memakai ulang rantai Order-Invoice-Payment dan stok global, tanpa sistem finansial paralel, dan masuk dasbor satu kali.

## Locked Decisions (from user, 2026-11-29)
| # | Decision |
|---|---|
| D1 | **Pusat adalah penjual.** Stok yang dikurangi = `products.stock_quantity` global. Tidak ada stok per outlet pada rilis ini. |
| D2 | Akses lewat **menu RBAC baru** (`kasir` + izin granular sebagai menu key tambahan); **tanpa** role enum baru. |
| D3 | Pembeli: **walk-in** (default, tanpa akun) **atau outlet yang sudah ada** sebagai pembeli. Tidak ada entitas customer baru. Nama/telepon walk-in opsional di metadata POS. |
| D4 | `orders.outlet_id` NOT NULL dipenuhi oleh **satu outlet POS khusus (teknis/seller)**; outlet pembeli terpilih disimpan terpisah di metadata POS (`customer_outlet_id`). |
| D5 | Dasbor: penjualan POS masuk **Total Penjualan dan pembayaran tepat satu kali**, tidak masuk outstanding/piutang/credit, dengan pemisahan sumber (B2B vs POS). |
| D6 | Non-tunai live: **verifikasi dulu**. Selama belum diverifikasi oleh aktor checkout berizin (dengan referensi), transaksi **tidak final**: tanpa Order/Invoice/Payment dan tanpa pengurangan stok; draft/hold yang ada dipertahankan dan tidak otomatis di-hold. Nominal yang diverifikasi harus sama dengan total server akhir. Tanpa gateway; tidak ada konfirmasi palsu. |
| D7 | Koreksi: **void sebelum bayar** (menutup draft/keranjang) dan **refund penuh sesudah bayar** (alasan + referensi pengembalian, izin khusus, teraudit). Refund parsial di luar cakupan. |
| D8 | Refund penuh merevisi periode **penjualan dan pembayaran asli** pada dasbor; bukan pengurang di periode refund. Tanggal, alasan, dan referensi refund tetap tersedia di riwayat audit. |

## Assumptions (labelled, not user-confirmed)
| # | Assumption | Risk if wrong |
|---|---|---|
| A1 | Role `platform_owner`, `admin` = edit; `finance` = read riwayat; role lain = none (termasuk `outlet`, karena pusat adalah penjual). | Operasional outlet-as-cashier tidak terlayani. |
| A2 | Harga memakai `products.price`; diskon terbatas pada diskon transaksi (nominal/persen) dengan izin; tanpa pajak, tanpa diskon item, tanpa ubah harga manual rilis ini. | Kebutuhan pajak/PPN terlambat diketahui. |
| A3 | Hold disimpan server-side per kasir, bukan Order, tanpa expiry otomatis. Draft aktif yang belum ditahan hilang saat refresh. Hold kosong ditolak dan hapus hold berarti void teraudit. | TTL kelak memerlukan kebijakan retensi. |
| A4 | Nomor invoice mengikuti `INV-YYYYMMDD-{order.id}` (sudah unik per order dan aman race); nomor struk = nomor invoice. | Perlu prefix POS untuk rekonsiliasi akuntansi. |
| A5 | Order POS berstatus akhir `Paid` sejak dibuat; invoice `paid`. Penjualan POS tidak membentuk jalur approval, delivery, komisi sales, credit limit, atau skor/segmentasi outlet pembeli. | Layanan analitik lain (forecast/rekomendasi/segmentasi) bisa tercemar bila tidak difilter. |
| A6 | Hanya mode live menulis ke database; mode dummy FE sepenuhnya in-memory dan tidak memanggil API tulis POS. | Kebocoran data dummy ke live atau sebaliknya. |

---

## Scope

### In-Scope
- Menu utama **Kasir**: Transaksi Baru, Transaksi Tertahan, Riwayat Transaksi, Perangkat & Cetak.
- Antarmuka dua kolom desktop-first, ramah tablet; pencarian barcode/SKU/nama; keranjang; diskon transaksi; pilih walk-in/outlet pembeli; checkout; layar pasca-checkout dengan tautan ke invoice.
- Input: scanner USB keyboard-HID, manual, kamera opsional (`@zxing/browser`), simulasi lewat jalur lookup yang sama; nol di depan dipertahankan; scan berulang menambah qty.
- Tunai (uang diterima/kembalian). Non-tunai dengan verifikasi (D6).
- Auto-generate invoice via `InvoiceService`; struk 58/80 mm dan A4 (preview/print/PDF lewat browser + PDF invoice yang ada).
- Hold/resume/void keranjang tertahan; barang, diskon, dan pembeli dipulihkan saat resume.
- Void draft, refund penuh teraudit dengan izin.
- Barcode produk (kolom baru, dikelola dari admin produk).
- Backend: validasi, checkout atomik + idempotent, lock stok dan penomoran, audit, RBAC.
- Isolasi dummy/live; tidak mengganggu Docker; tidak menggandakan dasbor.
- Dokumentasi jalur integrasi printer langsung di masa depan (tanpa implementasi).

### Out-of-Scope
- Stok per outlet / ledger pergerakan stok multi-lokasi; refund parsial; pajak; diskon per item; harga manual; entitas customer/loyalty.
- Payment gateway/QRIS otomatis; konfirmasi pembayaran otomatis.
- Layanan cetak lokal / ESC/POS langsung / pengelolaan perangkat keras.
- Mode offline penuh/antrian sinkronisasi.
- Perubahan alur B2B (approval, delivery, credit limit) selain filter `source`.

## Architecture Constraints
- Layers boleh disentuh: migrasi baru (produk.barcode, orders/invoices.source, tabel metadata POS, keranjang tertahan, audit), service POS baru, controller/route POS di `apps/api`; halaman `/kasir/*`, Sidebar, dummy store/RBAC di `apps/web`; `MenuDefinition`/`RbacMatrixSeeder`; filter `source` pada query analitik.
- Tidak boleh disentuh: semantik status B2B yang ada, `PaymentService` gate Delivered, `CreditLimitService`, struktur Docker/compose, kontrak endpoint yang sudah ada.
- Pola wajib: transaksi DB, lock urutan stabil (produk berurutan id), idempotency key + payload hash, `rbac:` middleware, RBAC FE cermin seeder, respons `{status,data}`, migrasi kompatibel Postgres dan SQLite.

---

## Stories + Scenarios

### Story S1: Lookup produk dan keranjang
> As a kasir pusat, I want to add products by barcode/SKU/name, so that I can build a sale quickly.

**Rule 1.1: Satu jalur lookup untuk scanner, manual, kamera, simulasi.** Kode diperlakukan sebagai string (nol di depan dipertahankan). Urutan pencocokan: barcode eksak, lalu SKU eksak, lalu pencarian nama.
```gherkin
Scenario: Scan barcode menambah produk
  Given produk "Teh Botol" aktif, barcode "0123456789012", stok 10
  When kasir memindai "0123456789012"
  Then keranjang berisi "Teh Botol" qty 1 dan nol di depan tidak hilang

Scenario: Scan berulang yang disengaja menaikkan qty
  Given keranjang berisi "Teh Botol" qty 1
  When barcode yang sama dipindai lagi
  Then qty menjadi 2 (tidak ada baris duplikat)

Scenario: Barcode tidak dikenal
  Given tidak ada produk dengan kode "999"
  When "999" dipindai
  Then tampil "Produk tidak ditemukan" dan keranjang tidak berubah

Scenario: Produk nonaktif atau supplier tidak aktif
  Given produk tidak lolos isPurchasable()
  When dicari lewat barcode
  Then ditolak dengan pesan "Produk tidak tersedia" dan tidak masuk keranjang

Scenario: Qty melebihi stok
  Given stok "Teh Botol" = 2 dan keranjang qty 2
  When kasir menambah qty menjadi 3
  Then ditolak dengan pesan stok tersisa 2
```

**Rule 1.2: Nilai moneter dan qty tervalidasi di backend.** Qty integer >= 1, maksimum per baris dibatasi, total dihitung dari harga resmi server. Ekspektasi harga dari layar terakhir wajib dikirim saat checkout (bukan harga manual); beda harga mengembalikan `409 PRICE_CHANGED` dan perlu persetujuan ulang.
```gherkin
Scenario: Harga klien tidak menentukan harga jual
  Given klien mengirim ekspektasi harga 1 untuk produk berharga 5000
  When checkout
  Then 409 PRICE_CHANGED dan tidak ada penjualan pada harga 1

Scenario: Ekspektasi harga tidak dikirim
  Given checkout tanpa ekspektasi harga per item
  When dikirim
  Then 422 tanpa catatan finansial atau perubahan stok

Scenario: Qty tidak valid
  Given payload qty 0, negatif, pecahan, atau non-numerik
  When checkout/validasi
  Then 422 dengan pesan per baris
```

### Story S2: Diskon transaksi
> As a kasir berizin, I want to apply a transaction discount, so that I can honor store promotions.

**Rule 2.1: Diskon transaksi memerlukan izin `kasir_discount:edit`, tidak boleh negatif atau membuat total tidak positif. Nol berarti tanpa diskon. Diskon persen dibatasi dua desimal dengan pembulatan half-up ke unit terkecil. Diskon positif memerlukan alasan yang dicatat di audit.**
```gherkin
Scenario: Diskon nominal valid
  Given subtotal 100000 dan kasir punya izin diskon
  When diskon 10000 dengan alasan promosi diterapkan
  Then total 90000 dan audit mencatat kasir, nilai, alasan

Scenario: Diskon persen dan batas payable
  Given subtotal 100000 dan izin diskon
  When diskon 10% dengan alasan valid diterapkan
  Then total 90000; diskon 100% atau diskon positif tanpa alasan ditolak dengan 422

Scenario: Diskon melebihi subtotal
  Given subtotal 50000
  When diskon 60000 diterapkan
  Then 422 dan total tidak berubah

Scenario: Kasir tanpa izin diskon
  Given user tanpa `kasir_discount:edit`
  When mengirim diskon > 0
  Then 403
```

### Story S3: Tahan dan lanjutkan transaksi
> As a kasir, I want to hold and resume a cart, so that I can serve another customer.

**Rule 3.1: Keranjang tertahan bukan Order, tidak mengurangi/mereservasi stok, tidak membuat invoice/payment, dan tidak masuk metrik.**
```gherkin
Scenario: Tahan keranjang
  Given keranjang berisi 3 item
  When kasir menahan transaksi
  Then tersimpan di Transaksi Tertahan; stok produk tidak berubah; jumlah Order/Invoice/Payment tidak bertambah

Scenario: Lanjutkan keranjang
  Given keranjang tertahan milik kasir yang sama
  When dilanjutkan
  Then item, pembeli, dan diskon dipulihkan; harga terkini ditampilkan untuk ditinjau ulang dan item yang tidak tersedia ditandai

Scenario: Akses keranjang tertahan orang lain
  Given keranjang tertahan milik kasir B
  When kasir A mencoba mengambil via id
  Then 404; akses hold hanya untuk pemilik, termasuk saat checkout atau void
```

### Story S4: Checkout tunai
> As a kasir, I want to finalize a cash sale, so that stock, invoice, and payment are recorded once.

**Rule 4.1: Checkout atomik dan idempotent.** Server memvalidasi harga yang disetujui, status dapat dijual, dan stok di bawah lock; client tidak menentukan harga. Qty integer 1–9999 per produk; keranjang kosong atau payable nol ditolak. Nominal dihitung sebagai integer unit terkecil (skala 2 sesuai DB); tolak nilai negatif, over-precision, dan overflow sebelum penulisan. Diskon persen menggunakan rentang >0 hingga 100 dan pembulatan half-up ke unit terkecil; payable tetap harus positif. Key wajib; lingkup idempotency mencakup aktor, operasi, dan identitas permintaan. Hash kanonik mencakup item, kuantitas, ekspektasi harga, pembeli, diskon, tender, dan identitas hold (jika ada). Hanya sukses mengonsumsi key. Gunakan kode konflik stabil; concurrent retry identik boleh menunggu commit lalu replay. Order/items, Invoice, Payment, stok, metadata, audit, dan konsumsi hold tersimpan bersama atau tidak sama sekali.
```gherkin
Scenario: Tunai dengan kembalian
  Given keranjang total 90000, stok cukup
  When checkout tunai dengan uang diterima 100000
  Then Order Paid, Invoice paid, Payment amount 90000, kembalian 10000, stok berkurang, nomor invoice terbit

Scenario: Uang diterima kurang
  Given total 90000
  When uang diterima 80000
  Then 422 dan tidak ada record atau perubahan stok

Scenario: Retry dengan key sama dan payload sama
  Given checkout berhasil dengan key K
  When klien mengirim ulang key K dengan payload sama (mis. timeout)
  Then respons yang sama dikembalikan; tidak ada Order/Payment kedua; stok tidak berkurang lagi

Scenario: Key sama, payload berbeda
  Given key K sudah dipakai
  When dikirim payload berbeda
  Then 422 konflik idempotency

Scenario: Harga berubah setelah persetujuan kasir
  Given kasir menyetujui harga 5000 dan harga resmi berubah menjadi 6000
  When checkout
  Then 409 PRICE_CHANGED dengan harga terbaru untuk ditinjau ulang, tanpa mencatat pembayaran atau mengurangi stok

Scenario: Produk tidak lagi dapat dijual
  Given produk yang telah masuk keranjang dinonaktifkan atau supplier tidak lagi aktif
  When checkout
  Then 422 per item tanpa catatan finansial atau perubahan stok

Scenario: Keranjang kosong atau diskon menghasilkan payable nol
  When checkout dikirim
  Then 422 dan tidak ada perubahan finansial atau stok

Scenario: Void bersaing dengan checkout
  Given satu hold aktif dan checkout serta void dikirim bersamaan
  Then tepat satu transisi berhasil; yang kalah 409 tanpa efek finansial/stok

Scenario: Hold sama difinalisasi lewat dua key
  Given dua permintaan checkout konkuren untuk hold yang sama
  Then hanya satu yang berhasil; key lain mendapat 409 tanpa menambah catatan atau mengurangi stok

Scenario: Dua kasir menjual stok terakhir bersamaan
  Given stok 1 dan dua checkout bersamaan
  Then satu berhasil, satu 422 stok tidak cukup, stok akhir 0 (tidak negatif)

Scenario: Kegagalan di tengah checkout
  Given kegagalan setelah pembuatan Order sebelum Payment
  Then seluruh transaksi di-rollback; tidak ada Order/stok sebagian
```

### Story S5: Checkout non-tunai dengan verifikasi
> As a kasir, I want to finalize non-cash payments only after verification, so that no payment is faked.

**Rule 5.1: Metode non-tunai hanya final bila aktor checkout memiliki `kasir_verify:edit`, sudah mengecek dana di kanal resmi, dan mencatat referensinya. Tidak ada override supervisor/orang lain. Gagal verifikasi berarti draft tetap aktif atau hold yang sudah ada tetap tertahan; membuat hold baru selalu eksplisit.**
```gherkin
Scenario: Transfer terverifikasi
  Given keranjang valid dan user berizin `kasir_verify:edit`
  When checkout bank_transfer dengan referensi "TRX-123", nominal terverifikasi sama dengan total server, dan verifikasi dinyatakan
  Then satu pembayaran final dibuat dengan metode bank_transfer; referensi eksternal, aktor dan waktu verifikasi tersimpan; tidak mengklaim konfirmasi gateway

Scenario: Referensi verifikasi dipakai ulang
  Given referensi eksternal (dinormalisasi trim dan case) pernah dipakai untuk metode yang sama, termasuk penjualan yang direfund
  When kasir memakai referensi itu untuk penjualan berbeda
  Then 409 REFERENCE_REUSED tanpa catatan finansial tambahan; retry idempotent transaksi asli tetap replay

Scenario: Non-tunai tanpa verifikasi
  When checkout bank_transfer tanpa referensi/verifikasi
  Then 422 dan tidak ada Order/Invoice/Payment/stok berubah

Scenario: Dana diterima tetapi harga/stok berubah
  Given dana non-tunai terverifikasi untuk total lama
  When harga/stok/total berubah sebelum finalisasi
  Then 409 untuk harga/total atau 422 untuk stok, penjualan tidak final dan tidak ada stok/Payment; staf harus rekonsiliasi dana di luar sistem

Scenario: Nominal verifikasi tidak sama dengan total server
  Given non-tunai dengan nominal terverifikasi berbeda dari total server
  When checkout
  Then 422 tanpa catatan finansial

Scenario: Verifikator tanpa izin
  Given user tanpa `kasir_verify:edit`
  When menyatakan terverifikasi
  Then 403
```

### Story S6: Pembeli walk-in atau outlet
**Rule 6.1: Default walk-in; outlet pembeli opsional dan hanya outlet aktif; Order selalu memakai outlet POS teknis.**
```gherkin
Scenario: Walk-in
  Given tidak ada pembeli dipilih
  When checkout
  Then Order.outlet_id = outlet POS, metadata customer_type=walk_in

Scenario: Outlet pembeli dipilih
  Given outlet aktif id 7 bukan outlet teknis
  When checkout
  Then metadata customer_outlet_id=7; Order.outlet_id tetap outlet POS; penjualan tidak masuk skor/segmentasi/kredit outlet 7 (A5)

Scenario: Outlet pembeli tidak aktif, tidak ada, atau outlet teknis
  When checkout dengan id tersebut
  Then 422 dan tidak ada data yang ditulis
```

### Story S7: Invoice, struk, dan cetak
**Rule 7.1: Invoice dibuat otomatis saat finalisasi lewat `InvoiceService`; pasca-checkout menautkan ke invoice; struk 58/80 mm dan A4 dirender dari data invoice yang sama.**
```gherkin
Scenario: Pasca-checkout
  Given checkout berhasil
  Then layar menampilkan nomor invoice, total, metode, tautan ke /invoices/{id}, tombol cetak struk dan unduh PDF

Scenario: Cetak struk 80 mm dari browser
  Given pengaturan ukuran 80 mm
  When pratinjau/cetak
  Then HTML khusus dengan lebar 80 mm dan CSS cetak; tanpa layanan lokal

Scenario: Printer tidak tersedia
  When dialog cetak dibatalkan atau tidak ada printer
  Then transaksi tetap final; struk dapat dicetak ulang dari Riwayat

Scenario: Cetak ulang
  When struk dicetak ulang
  Then ditandai "SALINAN" dan tidak mengubah data
```

### Story S8: Void dan refund
**Rule 8.1: Void hanya untuk draft/keranjang; transaksi final hanya dapat direfund penuh oleh pemegang `kasir_refund:edit` dengan alasan dan referensi pengembalian; riwayat asli tidak dihapus; audit wajib.**
```gherkin
Scenario: Refund penuh
  Given transaksi POS Paid dengan 2 unit barang dan Payment 90000
  When pemegang izin refund mencatat pengembalian dana penuh, alasan "Salah barang", referensi teks pengembalian (wajib juga untuk tunai), dan 1 unit kembali layak jual; nominal diturunkan dari Payment asli
  Then nominal refund tepat 90000 dan stok bertambah 1; audit menyimpan aktor, waktu, transaksi asli, alasan, referensi, dan qty yang dikembalikan; Payment asli tetap tercatat dan invoice menunjukkan status refund tanpa membentuk piutang

Scenario: Void hold
  Given hold tersimpan aktif milik kasir dengan kasir:edit
  When kasir mengirim alasan void yang valid
  Then hold ditutup secara teraudit dan tidak bisa di-checkout; tidak ada perubahan finansial atau stok

Scenario: Refund tanpa barang kembali
  Given refund penuh valid
  When kasir mencatat 0 unit layak jual untuk semua item
  Then refund tercatat, tanpa perubahan stok

Scenario: Kuantitas restock melebihi penjualan
  Given transaksi menjual 2 unit produk
  When refund meminta restock 3 unit
  Then 422 dan tidak ada perubahan stok atau refund

Scenario: Refund dua kali
  Given transaksi sudah direfund
  When refund diajukan lagi (termasuk retry dengan idempotency key sama)
  Then tidak ada refund kedua; retry key sama mengembalikan hasil sebelumnya; key berbeda 409

Scenario: Refund tanpa izin
  Then 403

Scenario: Refund transaksi B2B lewat endpoint POS
  Then 404/422 (hanya source=pos)

Scenario: Refund tanpa alasan
  Then 422
```

### Story S9: Dasbor dan metrik
**Rule 9.1: Penjualan POS dihitung sekali; pemisahan sumber; tidak masuk outstanding; refund tidak dihitung sebagai penjualan; keranjang tertahan tidak pernah dihitung.**
```gherkin
Scenario: Satu penjualan POS
  Given satu checkout POS total 90000 dan tidak ada order lain
  Then Total Penjualan 90000, Total Pembayaran 90000, outstanding 0, pembagian sumber POS=90000

Scenario: Refund lintas periode merevisi periode asli
  Given transaksi POS lunas 90000 pada 29 November dan refund penuh tercatat pada 2 Desember
  When laporan November dan Desember dimuat ulang
  Then November tidak lagi menyertakan 90000 pada Total Penjualan atau Total Pembayaran dan tren POS sesuai; Desember tidak menampilkan penjualan negatif; riwayat audit tetap menunjukkan refund 2 Desember

Scenario: Keranjang tertahan
  Given 5 keranjang tertahan
  Then tidak ada perubahan pada metrik

Scenario: Analitik non-dasbor
  Given Forecast/Rekomendasi/Segmentasi/Skor outlet
  Then tidak memasukkan Order source=pos pada outlet POS atau pembeli
```

### Story S10: Akses, outlet POS, dan multi-sumber
**Rule 10.1: Semua endpoint POS di balik `auth:api`, `reject.stale_jwt`, dan `rbac:kasir:*`; `kasir:read` untuk riwayat, invoice, dan cetak ulang; `kasir:edit` untuk checkout/hold/void milik sendiri. Izin granular untuk diskon, verifikasi non-tunai, refund, dan perangkat; seed awal owner/admin edit untuk semua, finance hanya riwayat, lainnya none. API memeriksa izin dan sumber, bukan hanya UI.**
```gherkin
Scenario: Role tanpa akses
  Given user role outlet/supplier/driver/sales
  When memanggil endpoint kasir
  Then 403 dan menu Kasir tidak tampil di Sidebar

Scenario: Menu tampil sesuai RBAC
  Given admin dengan kasir=edit
  Then Sidebar menampilkan Kasir dengan 4 sub-menu sesuai izin

Scenario: Outlet POS tidak ada/ tidak aktif
  Given konfigurasi outlet POS hilang
  When checkout
  Then 503/422 dengan pesan konfigurasi, tanpa membuat data

Scenario: Order POS di alur B2B
  Given order source=pos
  When endpoint approve/cancel/payment/delivery B2B dipanggil
  Then ditolak (tidak boleh dimutasi lewat alur B2B)

Scenario: Outlet POS di daftar outlet
  Then outlet POS tidak muncul pada pemilih outlet B2B, marketplace, atau daftar outlet publik
```

### Story S11: Dummy vs live
**Rule 11.1: Dummy mode FE sepenuhnya in-memory dan tidak memanggil API tulis POS; live mode tidak pernah menampilkan data dummy; peralihan tidak membocorkan keranjang.**
```gherkin
Scenario: Checkout di dummy mode
  Given dummy aktif
  When checkout
  Then data berubah hanya di store memori, tanpa request ke API POS, dan hilang saat toggle/refresh

Scenario: Live setelah dummy
  When dummy dimatikan
  Then riwayat/keranjang live hanya dari API; tidak ada baris dummy

Scenario: Keranjang saat toggle
  Given keranjang aktif di dummy
  When mode dialihkan
  Then keranjang dikosongkan setelah konfirmasi; logout atau ganti akun tidak memulihkan keranjang akun sebelumnya; respons lookup yang terlambat dari mode lama diabaikan
```

### Story S12: Perangkat dan cetak
**Rule 12.1: Pengaturan perangkat (ukuran kertas 58/80/A4, mode scanner, kamera aktif) disimpan per perangkat/pengguna; kamera hanya pada HTTPS/localhost dan degradasi baik.**
```gherkin
Scenario: Kamera ditolak
  Given izin kamera ditolak atau konteks tidak aman
  Then tampil pesan jelas dan input manual/HID tetap berfungsi

Scenario: Scanner HID mengetik cepat lalu Enter
  Given fokus pada kolom lookup
  When scanner mengetik kode lengkap dan mengakhirinya dengan Enter
  Then nilai utuh dikonsumsi sekali dan input dibersihkan, tanpa deteksi berdasarkan kecepatan karakter

Scenario: Enter kosong tidak menambah qty
  Given kode sudah dikonsumsi dan input dikosongkan
  When Enter kedua datang tanpa kode baru
  Then diabaikan; kode lengkap yang dikirim ulang, termasuk saat lookup pertama masih menunggu, tetap dihitung sebagai scan berikutnya

Scenario: Kamera melihat barcode sama pada beberapa frame
  Given sesi kamera telah menerima satu kode
  When decoder mengirim kode yang sama lagi dari sesi itu
  Then qty tidak bertambah sampai kasir menekan "Scan lagi"; kamera berhenti saat dialog ditutup atau mode berganti

Scenario: Pengaturan tidak dapat dipakai tanpa izin
  Then tombol Pengaturan Perangkat tidak tampil/403 untuk write
```

### Story S13: Barcode produk
**Rule 13.1: `products.barcode` nullable string, unik case-sensitive. Buang whitespace tepi saat menyimpan/mencari; string kosong menjadi `null` saat menyimpan dan tidak memicu lookup. Nol di depan dipertahankan; SKU eksak case-sensitive; duplikat barcode ditolak.**
```gherkin
Scenario: Set barcode
  When admin menyimpan barcode "0001234" pada produk
  Then tersimpan persis "0001234"

Scenario: Barcode duplikat
  Then 422

Scenario: Hasil lookup ganda (SKU sama dengan barcode produk lain)
  Then barcode eksak diprioritaskan; ambigu ditampilkan sebagai pilihan
```

---

## Phase 5 — Design Proposals

### Option A — Dedicated POS orchestration (recommended)
One `PosCheckoutService` handles a POS-specific state transition and writes canonical `Order` (`source=pos`, already paid), `OrderItems`, paid `Invoice`, `Payment`, `PosSale` metadata, stock decrement, audit, and hold consumption atomically. `PosRefundService` stores an immutable full-refund record linked to the original payment and marks POS sale/order/invoice as refunded without editing/deleting the original `Payment`. A separate refund record is excluded from received-payment totals; reports remove original sale/payment contribution according to D8. `orders.outlet_id` points to a configured, protected technical POS outlet; buyer outlet remains metadata only. B2B APIs reject POS source.
- Scenarios served: S1–S13, especially S4 atomic checkout/idempotency, S5 verified non-cash, S8 refund, S9 period restatement, S10 B2B isolation.
- Trade-off: adds POS orchestration/metadata/refund/hold components and requires broad source filtering. Preserves existing B2B contracts.
- Main risk: incomplete `source` filtering contaminates outlet/forecast/finance data or exposes POS through existing invoice/payment APIs.

### Option B — Adapt B2B order lifecycle
Create ordinary B2B orders and transition them through Delivered then PaymentService, reusing payment and invoice lifecycle.
- Scenarios served partially: canonical invoice/payment structures and some idempotency conventions.
- Scenarios at risk/failing: S4 immediate paid checkout without delivery; S5 non-cash verification; S6 central seller vs buyer outlet; S8 immutable refund; S9 no receivable; S10 prohibits B2B mutation. Existing `OrderCreationService` deducts stock with buyer credit semantics, `PaymentService` requires Delivered/Partially Paid, and invoice creation is unpaid.
- Reason rejected: it couples a counter sale to delivery, buyer credit, and outlet ownership. Weakening B2B gates risks existing flows.

### Option C — Separate POS financial records
Create POS-only sale, invoice, and payment tables, then aggregate them alongside B2B.
- Scenarios served: POS-specific lifecycle isolation and holds.
- Scenarios at risk/failing: S7 canonical invoice links/PDF and existing finance/payment views; S9 unified dashboard; requirements to reuse invoice/payment records.
- Reason rejected: duplicate accounting source of truth and duplicated PDF/reporting logic.

**Recommendation:** Option A. It best satisfies the locked canonical-ledger decision while keeping POS-specific transitions out of the B2B lifecycle. Refunds require an explicit reversal record and deterministic query semantics, not mutation of the original payment.

### Design constraints to carry into planning
- Resume leaves the persisted hold active until checkout or void. Re-holding a resumed cart updates the same hold. Only persisted holds can be voided; unheld browser draft can be cleared locally. A checkout/void race has one winner.
- Cashier with missing/non-matching price expectation receives 422 / `409 PRICE_CHANGED`; inventory/purchasability is rechecked under lock. Lock products in stable ID order.
- Non-cash verified amount is required and must equal the final server total. Permission is checked before payload validation. If funds were received but sale cannot finalize due to price/stock conflict, leave draft/hold intact and instruct staff to reconcile externally; system does not claim or record a payment.
- Same payment reference is unique on normalized exact text per payment method; refunded references remain consumed. Idempotent replay is checked before uniqueness validation. Concurrent duplicate reference returns `409 REFERENCE_REUSED`.
- Refund amount is derived from the original payment, cannot exceed it, and is exactly one full refund per POS order. Returned/restock qty per item is 0..sold quantity, only if actually returned and saleable. Record actor, time, reason, reference, and quantities immutably.
- RBAC role defaults: platform_owner/admin edit base + four granular permissions; finance read history only; all other roles no Kasir. `kasir:read` permits POS history/invoice/PDF and reprint; reprint is audited. Existing generic invoice/payment authorization must not accidentally grant or deny access.
- Technical outlet is configured once, protected from deletion while POS records exist, excluded from ordinary B2B outlet selectors/assignments, outlet analytics, marketplace/public listings, and outlet deletion cascade. Every outlet-sensitive consumer must explicitly omit POS, including the optional buyer outlet's score/credit/segmentation.
- Idempotency keys are mandatory and bound to actor, operation, and request; concurrent identical in-flight requests wait/replay or receive a stable conflict. Key only commits on successful atomic transaction. Distinct machine-readable error codes distinguish price change, stock, consumed hold, reference reuse, and payload conflict.

## Architecture Constraints and Validation Evidence

| Claim / seam | Evidence inspected | Result |
|---|---|---|
| Existing POS-ready Order path | `OrderCreationService::create()` uses buyer outlet credit semantics and deducts global stock; `Order` has no source column today. | PASS: dedicated service is needed; do not reuse creation semantics. |
| Existing Payment/Invoice lifecycle | `PaymentService::validatePayableOrder()` requires Delivered/Partially Paid; `InvoiceService::createForApprovedOrder()` creates unpaid invoice with outlet payment terms; unique invoice per order/number. | PASS: POS service must set paid records atomically without weakening B2B service gates. |
| B2B mutation boundaries | `OrderController` confirm/cancel, `DeliveryController` completion, `PaymentService`, `WhatsAppController` confirmed notification, invoice/payment controllers inspected. | CONDITIONAL: each route/service must gain a source guard; tests required. |
| Aggregates beyond dashboard | `AnalyticsService`, `CreditLimitService`, `OutletScoringService`, `SalesPerformanceService`, `GeographicAnalyticsService`, `RecommendationService`, `ForecastService`, `SegmentationService`, `StockPlanningService` inspected. | CONDITIONAL: explicit source filters required across all outlet/forecast/credit consumers; not yet exhaustively audited. |
| Technical outlet visibility/deletion | `AdminOutletController` lists unfiltered outlets; `SalesOutletController` includes active; territory assignment accepts existing outlet; orders/payments/invoices outlet FKs cascade on delete. | CONDITIONAL: hide in all selectors, block deletion, verify public/marketplace and every selector in planning. |
| RBAC compatibility | `MenuDefinition::CATALOG` and seeder/FE RBAC inspected; catalog has 25 entries while comments/FE refer to 24. | CONDITIONAL: synchronize count/keys and tests before adding five keys. |
| Dummy/live | FE `useDummyStore` is memory-only; API DUMMY_MODE currently observed on invoice detail/PDF, not POS write guard. | PASS with stated design: dummy POS must not invoke API writes; add network non-invocation tests. |
| DB concurrency and portability | PHPUnit has SQLite and PostgreSQL configs; existing check-constraint migration has SQLite branch. No POS concurrency test exists. | UNVERIFIED: migrations must pass both DBs; row-lock/idempotency/refund races must be tested against PostgreSQL, not inferred from SQLite. |
| Browser scanner/camera | Pitch investigated `@zxing/browser` documentation but did not verify target-device compatibility or pinned version for this spec. HID is browser keyboard input; camera requires secure context. | UNVERIFIED and optional: verify dependency/React/Next compatibility before adding; manual/HID remain core. |
| Technical outlet as seller | User explicitly chose central seller and dedicated technical outlet; no new entity required. | CONDITIONAL: identify/configure outlet once and enforce referential protection before rollout. |

**Validation result: CONDITIONAL PASS.** The selected design matches repository contracts when implemented as a separate POS lifecycle. This is not an implementation audit: broad source consumer inventory, PostgreSQL race testing, public outlet selectors, and device compatibility remain for planning/implementation verification. No code, tests, or builds were changed/run in this pitch/grinding stage.

## Acceptance Criteria
Full runnable acceptance scenarios are the GWT scenarios under Stories S1–S13. Required regression groups for planning: RBAC/ownership, barcode leading zeros and duplicate scans, holds excluded from stock/records/metrics, atomic and concurrent checkout, verified non-cash, paid invoice/payment states, refund idempotency/restock/history/reporting-period D8, source isolation from every B2B route and analytics consumer, technical outlet visibility/deletion protection, dummy-mode zero write requests, and migrations on SQLite + PostgreSQL. Include PostgreSQL concurrency tests; SQLite alone does not prove locking.

## Open Questions / Assumptions
| Question | Resolution / risk |
|---|---|
| Which exact payment methods (existing allowed set includes `bank_transfer`, `bank`, `transfer`, `other`; no QRIS/debit assumed) | Planning should preserve existing allowed methods unless product specifies otherwise; UI labels are design-time. |
| Outlet POS technical identifier/config storage; outlet hide/delete enforcement across every endpoint | Must be selected and verified in planning; risk: POS data loss via cascade or outlet metric pollution. |
| Refund representation and period restatement query strategy | Design principle chosen: immutable full refund record, do not alter original payment, exclude refunded contribution from original reporting period. Concrete schema/query must be validated against all reports. |
| Idempotency persistence and globally unique existing Order/Payment keys vs actor/operation scope | Preserve global DB uniqueness or safely namespace; do not weaken constraints without B2B compatibility tests. |
| Exact barcode column size (spec ceiling 64), payload size, and whether new dependency `@zxing/browser` is needed | Confirm existing column limits, manifests, target devices and secure context in planning. Camera remains optional. |
| External funds received then stock/price changes | Staff must reconcile outside the system; no automatic reservation, claim, or ledger entry until finalization. |

## Rollback Plan
- Disable the POS menu and reject new POS writes through a server-side feature/configuration gate; do not delete historical POS Order/Invoice/Payment/refund records.
- Preserve records and audit for finance; allow read-only history/export while writes are disabled.
- Migrations are additive, with `source` defaulting existing orders to `b2b`; rollback of schema is not performed after POS records exist. Any technical outlet and financial records are retained.
- Re-enable only after repairing source filters, reconciliation, and PostgreSQL concurrency issues; never restore by replaying checkout requests blindly.
