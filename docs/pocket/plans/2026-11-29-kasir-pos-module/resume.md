# Resume — Kasir/POS (Pocket execution)

**Dihentikan oleh pengguna:** 2026-11-29. Semua branch/worktree lokal digabung ke `main`. Tidak ada push, deployment, atau pengaktifan POS write.
(Catatan: `resume.md` di root repo adalah handoff lama proyek lain — UX pemesanan; sengaja tidak diubah.)

## Status
Rencana: `docs/pocket/plans/2026-11-29-kasir-pos-module/` (28 task, 6 fase; log `log.json`, packet di `execution-plan/tasks/`, review di `reviews/`). Spec: `docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md`. Pakai Pocket CLI contract 3.

| Task | Status | SHA terverifikasi (audit independen REVIEW_PASS) |
|---|---|---|
| T1 fondasi aditif + kill switch `POS_WRITES_ENABLED` (default off) | DONE | `4def6362` |
| T2 RBAC Kasir (5 key) | DONE | `b73690b7` |
| T13 barcode + lookup | DONE | `34d04524` |
| T3 guard jalur B2B (409 `b2b_order_required`) | DONE | `140bdb17` |
| T4 lindungi outlet seller teknis | **WAITING** (WIP belum diaudit, tidak aktif) | — |
| T5–T12, T14–T28 | WAITING | — |

Fase 1 belum boleh ditutup sampai T4 DONE + gate. Urutan historis: T4 → T5..T12 (paralel) → T14 → T15 → T16 → T17 → T18 → T19,T20 → T21,T27 → T22,T23 → T24 → T25 → T26 → T28.

## T4 — pekerjaan yang tersisa
Snapshot WIP **nonaktif** (belum diaudit, JANGAN anggap selesai): `wip-T4-snapshot/T4-wip.patch` (+ `README.md`). Pulihkan dari root repo: `git apply docs/pocket/plans/2026-11-29-kasir-pos-module/wip-T4-snapshot/T4-wip.patch` (`git -c core.autocrlf=false apply` bila ada peringatan CRLF). Berisi 4 file: `ProvisionPosSeller.php`, `Rules/NonTechnicalOutlet.php`, migration `2026_11_29_000003_protect_pos_seller.php`, `tests/Feature/PosTechnicalOutletTest.php`.

Kondisi saat berhenti: tes `pos_spec_56` 4 kasus, 2 gagal, 2 lulus. RED awal terbukti: selector admin membocorkan seller; `Outlet::delete()` dan SQL langsung menghapus seller + Order/Invoice/Payment; kontrol cascade B2B lulus. Setelah migration restriktif dipasang, assertion model-delete masih gagal: DB melempar `QueryException`, bukan `LogicException` model guard (perlu model guard yang menolak lebih dulu, atau assertion yang menerima kedua lapis — putuskan, jangan melemahkan perlindungan). Edit ke file app yang sudah ada **belum diterapkan** (script edit gagal parse): Outlet model guard, AdminOutlet/SalesOutlet/AI/CreditLimit/Territory/Measurement controller, StoreSalesOrderRequest, StoreRecommendationActionRequest.

Keputusan pengguna (scope extension disetujui): `outlets.phone` NOT NULL + unik + wajib berisi digit, jadi seller butuh placeholder non-kontak. Hanya untuk itu T4 boleh menyentuh pengaman penerima minimal: `WhatsAppSenderResolver` (cocok-telepon aktif outlet) dan jalur penerima/outbound lain yang diverifikasi (WhatsAppOutboundService, WhatsAppService, kandidat reminder invoice, resolusi sender webhook, AI outreach). Seller tidak boleh pernah ter-resolve/terkirim; outlet biasa tetap sama; tes regresi wajib. Reminder/broadcast penuh tetap T12. Temuan agent: `MeasurementController` diwajibkan packet tapi tak ada di daftar file; `MarketplaceController` tidak punya konsumen outlet (tak perlu diubah); segmentasi agregat T8.

Gate T4: `cd apps/api && php artisan test --filter=pos_spec_56` (SQLite) dan PostgreSQL terisolasi `vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Feature --filter=pos_spec_56` (jumlah tes positif, nol skip); suite legacy `Outlet|Territory|Marketplace|CreditLimit|Recommendation|WhatsApp|InvoiceReminder|Pos`; audit independen read-only SHA-pinned dua tahap sebelum `DONE`. Commit: `feat(pos): implement task 4 protect the technical seller outlet across selectors deletion and outlet logic`.

## Aturan & lingkungan
- Alur per task: RED → GREEN → refactor teramati; implementer terpisah; auditor read-only (hanya menulis `reviews/Tn-review.json`, kontrak v2, max_cycles 2); controller menjalankan gate, lalu `REVIEW` → `DONE --sha <sha teraudit>` lewat `npx -y pocketto-pi log update <plan_dir> execution-plan/phase-1.md ... --json --contract 3` (`--sha` hanya untuk DONE; SHA harus ancestor HEAD). Subagent: jangan isi `model`, `max_turns` ≥ 80.
- PostgreSQL uji terisolasi (kontainer `ddmp-pos-t1-test-pg`, `127.0.0.1:57213`, DB `ddp_test`, `apps/api/phpunit.pgsql.xml`; kredensial via `docker exec ... printenv POSTGRES_USER/POSTGRES_PASSWORD`). Kontainer mungkin sudah tidak jalan — cek/buat ulang sekali pakai; jangan pernah DB aplikasi. Bukti konkurensi/rollback wajib PostgreSQL nyata, tes positif, nol skip wajib.
- Baseline gagal sebelum POS (jangan diperbaiki dalam task POS): `PrePilotCompatibilityTest::test_unauthorized_approval_and_delivery_and_payment_attempt_rejected` (:340, GET /api/orders outlet 200 vs 403); `Phase9MigrationTest::test_phase9_migrations_are_reversible` (rollback step 8 terkena migration T1 — bawa sebagai carry-forward gate Fase 1); 4 gagal ProductTest PostgreSQL (FK supplier fixture 999999).
- Setelah ubah kode: `graphify update .` (CLI; tool MCP `graphify_update` tidak ada).
- Tetap: seller = HQ (stok global), checkout server-priced atomik idempoten, hold tak reservasi stok, barcode string (leading zero), kamera opsional = deferred (bukan "passed"), tanpa gateway baru/offline queue/partial refund/pajak.

## Catatan konsolidasi
Semua branch lokal digabung fast-forward ke `main`; worktree T1/T2/T13 dihapus; `develop` lokal sudah ada di `main`. Stash lama dan ref remote tidak disentuh. `main` lokal maju dari `origin/main` (belum di-push).
