# Pitch Exploration: kasir-pos-module
Date: 2026-11-29 | Project: digital-distribution-management-platform | Status: pitch-only

---

## Problem Statement
Pengguna belum dapat memproses penjualan eceran cepat (scan/cari produk, bayar, invoice, struk) di dalam platform. Domain saat ini memodelkan **outlet sebagai pembeli B2B** pada alur Order → Approval → Invoice → Delivery → Payment, sehingga POS perlu menentukan penjual, pelanggan umum, stok, status transaksi, dan perhitungan KPI tanpa membuat sistem finansial paralel.

## Root Tension
Menggunakan ulang Order/Invoice/Payment/Produk menjaga satu sumber kebenaran, tetapi alur yang ada mengasumsikan pesanan B2B (kredit, persetujuan, pengiriman, outlet = pembeli). POS membutuhkan penjualan seketika yang atomik, di mana outlet adalah penjual dan kasir bukan role terpisah.

## Key Constraints
Evidence from the codebase (read-only scan, 2026-11-29):
- Stack: Laravel 11 API (`apps/api`), Next.js 16 / React 18 / Tailwind 3 / Zustand (`apps/web`), Postgres di Docker, SQLite pada PHPUnit. Migrasi harus lolos pada keduanya.
- `Product` hanya memiliki `sku`, `name`, `price`, `stock_quantity` (global), `category`, `is_active`, `supplier_id`. **Tidak ada barcode** di kode aplikasi (pencarian `barcode` tanpa hasil di `apps/api/app`, `apps/api/database`, dan `apps/web/src`). Tidak ada entitas customer, stock movement, pajak, diskon per item, maupun stok per outlet.
- `OrderCreationService::create()` sudah atomik: kunci outlet + produk, idempotency key + payload hash, stok langsung dikurangi, **cek credit limit**, dan `OrderItem` unik `(order_id, product_id)` (cocok untuk scan berulang → qty+1). Pemanggilan membutuhkan `Outlet` pembeli.
- `orders.outlet_id`, `invoices.outlet_id`, `invoices.order_id` (unik), `invoices.due_date`, dan `payments.order_id` semuanya NOT NULL; invoice dibuat lewat `InvoiceService::createForApprovedOrder` dengan format `INV-YYYYMMDD-{orderId}`.
- `PaymentService` hanya menerima pembayaran untuk order berstatus `Delivered`/`Partially Paid`; metode pada `StorePaymentRequest` dibatasi `cash, bank_transfer, bank, transfer, other` (tanpa QRIS/kartu).
- KPI (`AnalyticsService`) menghitung Order selain `Cancelled/Canceled/Rejected/Invalid` sebagai penjualan, dan "outstanding" untuk `New/Confirmed/Delivered/Partially Paid`. Order POS yang dibuat pada status salah dapat menggandakan atau salah menghitung KPI.
- RBAC: peran tetap `platform_owner, admin, outlet, supplier, sales, driver, finance` (enum DB + check constraint); menu dikontrol `MenuDefinition::CATALOG` + `RbacMatrixSeeder` + cermin FE `apps/web/src/dummy/rbac.ts` (harus sinkron). `/invoices` hanya untuk admin/finance/outlet; Sidebar memakai ikon emoji.
- Dummy mode FE adalah in-memory (`useDummyStore`, mutator `dummy/mutations.ts`); dummy mode API (`DUMMY_MODE`) hanya melayani payload invoice/PDF cache. Isolasi dummy-live harus menghormati keduanya.
- Browser tidak dapat membedakan scanner USB HID dari keyboard; kamera memerlukan HTTPS atau localhost. Pustaka `@zxing/browser` (Context7, reputasi tinggi) mendukung scan webcam 1D/2D dengan `possibleFormats`, `decodeFromVideoDevice`, dan `stop()`.
- Tidak ada kode print di `apps/web/src` (pencarian terbatas; print CSS perlu dibuat). Invoice PDF sudah tersedia via Dompdf (`/invoices/{id}/pdf`).

---

## Brainstorming Methods Used

### Question Storming — deep
- Siapa penjual dan siapa pembeli? `Outlet` saat ini pembeli (`Outlet.user_id` 1:1); pada POS outlet adalah penjual.
- Apakah Kasir role baru atau menu RBAC baru yang diberikan ke role yang ada?
- `stock_quantity` itu stok gudang/distributor atau rak outlet? Produk dimiliki supplier.
- Apa itu "pelanggan umum" jika `outlet_id` wajib dan tidak ada entitas customer?
- Apakah penjualan POS terhitung sebagai Pesanan atau hanya Penjualan?
- Apakah ada pajak, retur, diskon per item, dan apakah `products.price` harga retail atau grosir?
- Bagaimana dummy mode bekerja ketika FE dan API punya mekanisme dummy yang berbeda?

### First Principles Thinking — creative
- Penjualan POS adalah Order yang selesai seketika (dibuat, dikonfirmasi, dibayar sekaligus); infrastruktur lock, idempotency, invoice, dan payment sudah ada.
- Yang benar-benar baru: barcode, konsep penjual/pelanggan umum, hold/resume, penyajian struk, dan pengaturan perangkat.
- Struk, pencetakan, scan, dan simulasi sepenuhnya urusan klien; browser print + PDF sudah cukup pada fase awal.
- Yang tidak cocok: alur approval, credit limit, dan syarat pembayaran B2B tidak berlaku bagi penjualan tunai seketika.

### Six Thinking Hats — structured
- **Putih:** Order/Invoice/Payment/Produk ada dan terlindungi RBAC; barcode, customer, stock movement tidak ada; Docker Postgres + tes SQLite.
- **Merah:** Kasir harus terasa "scan–bayar–selesai"; alur banyak langkah akan ditolak.
- **Hitam:** Hitung ganda KPI; melewati approval/credit; menguras stok supplier; kebocoran antar-outlet; status pembayaran palsu; campur data dummy/live; balapan nomor invoice.
- **Kuning:** Reuse memberi dasbor, metrik finance, PDF, dan reminder tanpa kode duplikat.
- **Hijau:** Penanda `source` di order/invoice plus tabel metadata POS kecil (kasir, struk, keranjang tertahan, audit); kamera dan layanan cetak sebagai peningkatan bertahap.
- **Biru:** Putuskan model data dulu → barcode/lookup → checkout atomik → UI → perangkat; tunda ESC/POS langsung.

### Constraint Mapping — deep
- Nyata: `order_id` unik/NOT NULL pada invoice dan payment, gerbang status `PaymentService`, format nomor invoice, katalog RBAC (+ cermin FE), kompatibilitas Postgres/SQLite, batas browser untuk HID/kamera, dan ikon emoji pada sidebar.
- Hanya imajiner: aplikasi/DB baru, tabel invoice terpisah, dan layanan cetak lokal wajib.
- Jalur: reuse Order dengan `source`, atau tabel `pos_transactions` paralel yang ditautkan ke invoice.

---

## Advisor Synthesis
Kurasi independen menegaskan bahwa POS paling selaras bila diperlakukan sebagai Order yang selesai seketika (reuse), namun batas bisnisnya tidak boleh diasumsikan: penjual vs pembeli, stok yang berkurang, dan status order yang aman bagi KPI harus diputuskan lebih dulu. Risiko terbesar adalah salah hitung KPI dan melewati kontrol kredit/approval; kamera dan cetak langsung adalah peningkatan, bukan prasyarat.
**Curation source:** advisor tool

---

## Spike Results

**Question 1:** Apakah barcode atau stock movement sudah ada?
**Finding:** Tidak ditemukan pada pencarian di `apps/api/app`, `apps/api/database`, dan `apps/web/src`. `products.stock_quantity` adalah satu-satunya stok.
**Implication:** Barcode perlu kolom/tabel baru dengan unique string; ledger pergerakan stok perlu dibuat atau diputuskan ditunda.

**Question 2:** Dapatkah alur Order/Payment dipakai langsung untuk penjualan seketika?
**Finding:** Tidak apa adanya: `PaymentService` mensyaratkan `Delivered/Partially Paid`; pembuatan order memakai credit limit outlet pembeli; invoice memakai format `INV-…-{orderId}` dan membutuhkan `due_date`.
**Implication:** Butuh jalur "checkout POS" yang memakai ulang pola lock/idempotency tetapi dengan transisi status dan pembayaran yang disetujui, tanpa melonggarkan aturan B2B.

**Question 3:** Apakah pustaka kamera yang terawat tersedia?
**Finding:** `@zxing/browser` mendukung webcam, daftar perangkat, pembatasan format, dan `stop()`; Context7 hanya mengonfirmasi API, bukan kecocokan perangkat/Next 16.
**Implication:** Kamera layak sebagai opsi; uji pada HTTPS dan perangkat nyata tetap menjadi gerbang penerimaan. Belum diuji dengan stack ini.

(Unresolved: kecocokan runtime di Next 16/React 18 dan perilaku pada perangkat target belum diverifikasi.)

---

## Approach Directions

### Direction A: POS sebagai Order selesai-seketika (reuse + `source`)
Tambah penanda `source` (`b2b`/`pos`) pada Order dan Invoice; layanan checkout POS atomik membuat Order+item+Invoice+Payment melalui pola yang sudah ada. Metadata POS (kasir, struk, hold, audit, barcode) disimpan pada tabel kecil yang tertaut.
+ Memenuhi "tanpa invoice/pembayaran duplikat"; dasbor, invoice list, PDF, dan finance metrics langsung konsisten.
− Perlu aturan eksplisit agar status order dan KPI tidak menghitung ganda, serta memberi jalur khusus melewati approval/credit tanpa merusak invariants B2B.

### Direction B: Tabel transaksi POS paralel + bridge ke Invoice
`pos_transactions` dan item menjadi sumber transaksi eceran; invoice/payment dibuat atau ditautkan dari bridge, dan dasbor membaca gabungan.
+ Isolasi kuat dari alur B2B dan semantik retail (pelanggan umum, tanpa pengiriman).
− Risiko duplikasi dan hitung ganda lebih tinggi karena `invoices.order_id` wajib dan KPI membaca Order; seluruh agregasi harus diubah.

### Direction C: Pengiriman bertahap (vertical slice, katalog+barcode+UI dulu)
Mulai dengan barcode, pencarian, keranjang, hold, simulasi scan, dan preview/print dalam dummy mode; pasang checkout live hanya setelah keputusan bisnis (A atau B) dikunci.
+ Memberi nilai terlihat sambil menghindari komitmen model data yang belum diputuskan.
− Penundaan checkout live; pekerjaan UI dapat perlu disesuaikan bila model data berubah.

Recommended: **Direction A, dikirim secara bertahap (Direction C sebagai urutan)** — reuse mengikuti mandat dan constraint; kunci aturan bisnis lebih dulu, lalu bangun katalog/barcode/UI sebelum checkout live.

---

## Open Questions for pocket-grinding
- [ ] Siapa penjual: apakah user kasir terhubung ke `Outlet` (outlet = lokasi penjualan), dan bagaimana "pilih outlet sesuai izin" tertaut ke data `Outlet`/user yang 1:1 sekarang?
- [ ] "Pelanggan umum" diwakili bagaimana mengingat `orders.outlet_id`/`invoices.outlet_id` NOT NULL dan tidak ada entitas customer (outlet sistem per lokasi, `customer_id` nullable, atau lainnya)?
- [ ] Stok mana yang berkurang (global `products.stock_quantity`)? Perlu stok per outlet/lokasi dan ledger pergerakan stok, atau cukup global fase 1?
- [ ] Status Order POS apa yang aman terhadap `AnalyticsService` (tanpa hitung ganda), dan apakah penjualan POS termasuk "Total Pesanan"?
- [ ] Akses: role "kasir" baru (perlu migrasi enum + check) atau menu RBAC baru (`kasir`) untuk role yang ada; izin granular (diskon, void, refund, pengaturan perangkat) dikodekan bagaimana?
- [ ] Format nomor invoice POS dan kontrol konkurensi (`POS-YYYYMMDD-000001` vs `INV-…`), serta perluasan `due_date` dan status invoice untuk penjualan lunas.
- [ ] Metode bayar: perluas set (`qris`, `debit`, `credit`) dan status pembayaran manual di live mode; siapa yang memverifikasi non-tunai?
- [ ] Pajak, diskon item/transaksi, ubah harga, retur/void: ada di fase awal atau ditunda (skema saat ini tidak punya)?
- [ ] Isolasi dummy vs live: bagaimana menerapkan di FE in-memory dan API `DUMMY_MODE`, serta apakah PDF dummy cukup?
- [ ] Verifikasi runtime `@zxing/browser` di Next 16/React 18, HTTPS pada jaringan lokal, dan perangkat target.
- [ ] Ikon baru memakai set ikon apa (Sidebar sekarang memakai emoji; permintaan melarang emoji dekoratif)?

---

## Recommended Direction
Direction A secara bertahap — pakai ulang Order/Invoice/Payment dengan `source`, tetapi kunci penjual/stok/status/KPI/RBAC sebelum checkout live, lalu bangun katalog, barcode, hold, dan preview cetak mendahului integrasi finansial.

---

## Handoff Context (for pocket-grinding)
When pocket-grinding reads this doc:
- Start with this problem statement (Phase 1 context)
- Use Direction A (staged via Direction C) as the working hypothesis for Phase 5 Design Proposals
- Treat Open Questions above as Phase 3 Discovery targets
- Do NOT treat Approach Directions as final architecture — validate through GWT first
