# Task T23 — Implement deterministic USB HID/manual scan and safe optional camera

**Phase:** 5
**Depends:** T21
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 23: Implement deterministic USB HID/manual scan and safe optional camera [depends: T21] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Kamera ditolak (conditional camera slice; omit as not shipped if compatibility fails) (`pos_spec_60`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given izin kamera ditolak atau konteks tidak aman / Then tampil pesan jelas dan input manual/HID tetap berfungsi
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: tampil pesan jelas dan input manual/HID tetap berfungsi is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_60`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_60` to verify PASS, then refactor while green.

4. Write failing test for: Scanner HID mengetik cepat lalu Enter (`pos_spec_61`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given fokus pada kolom lookup / When scanner mengetik kode lengkap dan mengakhirinya dengan Enter / Then nilai utuh dikonsumsi sekali dan input dibersihkan, tanpa deteksi berdasarkan kecepatan karakter
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: nilai utuh dikonsumsi sekali dan input dibersihkan, tanpa deteksi berdasarkan kecepatan karakter is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_61`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_61` to verify PASS, then refactor while green.

7. Write failing test for: Enter kosong tidak menambah qty (`pos_spec_62`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given kode sudah dikonsumsi dan input dikosongkan / When Enter kedua datang tanpa kode baru / Then diabaikan; kode lengkap yang dikirim ulang, termasuk saat lookup pertama masih menunggu, tetap dihitung sebagai scan berikutnya
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: diabaikan; kode lengkap yang dikirim ulang, termasuk saat lookup pertama masih menunggu, tetap dihitung sebagai scan berikutnya is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_62`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_62` to verify PASS, then refactor while green.

10. Write failing test for: Kamera melihat barcode sama pada beberapa frame (conditional camera slice; omit as not shipped if compatibility fails) (`pos_spec_63`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given sesi kamera telah menerima satu kode / When decoder mengirim kode yang sama lagi dari sesi itu / Then qty tidak bertambah sampai kasir menekan "Scan lagi"; kamera berhenti saat dialog ditutup atau mode berganti
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: qty tidak bertambah sampai kasir menekan "Scan lagi"; kamera berhenti saat dialog ditutup atau mode berganti is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_63`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_63` to verify PASS, then refactor while green.

13. Complete task within scope: Implement HID/manual robust input and session de-dup; camera is optional and only add `@zxing/browser` as final work in this task after verifying installed React/Next compatibility and target device; record unresolved compatibility and keep core path independent. Verify and commit. HID is a focused string-input Enter submission, no speed heuristic. Queue separate complete scans during pending lookup. Camera cases are conditional on optional target-device/compatibility spike; if deferred, record both scenarios as not shipped, not passed. Run the focused and affected legacy suites; commit `feat(pos): implement task 23 implement deterministic usb hidmanual scan and safe optional camera`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S12; Next 16.3.4/React 18.3.1 manifests; target-device/package compatibility unverified; `@zxing/browser` documentation previously inspected but no runtime device proof.

## WHY THIS APPROACH
Complexity: standard. Justification: timing, duplicate suppression and media permission boundary.

## SANDWICH CONTEXT
[CRITICAL: camera is optional; manual/HID lookup remains fully functional without camera dependencies or permissions.]
You are implementing scanner interactions.
Files in scope: `apps/web/src/app/kasir/components/ScannerInput.tsx`, `apps/web/src/app/kasir/components/ProductSearch.tsx`, `apps/web/package.json` (only if optional camera ships), `package-lock.json` (modify only if optional camera ships), `apps/web/src/app/kasir/scanner.test.ts`. If camera compatibility is not verified and the feature is deferred, do not change package manifests or lockfile.
Available after: T21.
Architecture rule: every scan source uses same lookup; no speed-heuristic to distinguish HID.
[RESTATE: camera is optional; manual/HID lookup remains fully functional without camera dependencies or permissions.]

## DELIVERABLE
Given HID/manual/camera input, When code is consumed, Then repeat/empty/error behavior follows spec.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: preserve leading zeroes; same code frame suppressed until Scan Again; stop camera on close/mode switch.
Must-not-have: core dependency on camera, full offline mode.
Open question risks: device/package compatibility unverified; omit camera if compatibility cannot be proven.
Rollback note: disable camera while manual/HID remain.

## STOP CONDITIONS
Done when HID tests pass; camera tests only required if package is included.
