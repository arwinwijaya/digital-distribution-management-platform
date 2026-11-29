# Kasir / POS Module — Execution Index

**Date:** 2026-11-29
**Spec:** docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md
**Source Plan:** ../execution-plan.md
**source-sha256:** 1a26cf94578024ad0c0f228fcc0ff9b37e7bc773f7d5c73501695996e043792b
**Total Tasks:** 28
**Total Phases:** 6

---

## Execution Flow

```
T1→T2,T13(PARALLEL)→T3,T4(PARALLEL)→T5,T6,T7,T8,T9,T10,T11,T12(PARALLEL)→T14→T15→T16→T17→T18→T19,T20(PARALLEL)→T21,T27(PARALLEL)→T22,T23(PARALLEL)→T24→T25→T26→T28
```

---

## Phase Summary

- **Phase 1:** [phase-1.md](phase-1.md) — Define additive POS foundation and server kill switch (T1, T2, T13, T3, T4)
- **Phase 2:** [phase-2.md](phase-2.md) — Isolate POS in dashboard aggregates and add additive source split (T5, T6, T7, T8, T9)
- **Phase 3:** [phase-3.md](phase-3.md) — Exclude POS from measurement; preserve credit service (T10, T11, T12)
- **Phase 4:** [phase-4.md](phase-4.md) — Implement owned persisted holds and audited void (T14, T15, T16, T17, T18)
- **Phase 5:** [phase-5.md](phase-5.md) — Implement immutable full refund with audited restock (T19, T20, T21, T27, T22, T23)
- **Phase 6:** [phase-6.md](phase-6.md) — Document future printer integration boundary (T24, T25, T26, T28)

---

## Task Index

| Task ID | Name | Phase | Task File | Annotation |
|---|---|---|---|---|
| T1 | Define additive POS foundation and server kill switch | Phase 1 | [T1-define-additive-pos-foundation-and-server-kill-switch.md](tasks/T1-define-additive-pos-foundation-and-server-kill-switch.md) | [prereq] |
| T2 | Synchronize Kasir RBAC catalog and navigation | Phase 1 | [T2-synchronize-kasir-rbac-catalog-and-navigation.md](tasks/T2-synchronize-kasir-rbac-catalog-and-navigation.md) | [depends: T1] |
| T13 | Add POS barcode persistence, uniqueness and deterministic lookup | Phase 1 | [T13-add-pos-barcode-persistence-uniqueness-and-deterministic-lookup.md](tasks/T13-add-pos-barcode-persistence-uniqueness-and-deterministic-lookup.md) | [depends: T1] |
| T3 | Guard B2B Order, invoice, payment, delivery and async mutation paths | Phase 1 | [T3-guard-b2b-order-invoice-payment-delivery-and-async-mutation-paths.md](tasks/T3-guard-b2b-order-invoice-payment-delivery-and-async-mutation-paths.md) | [depends: T2] [test-risk] |
| T4 | Protect the technical seller outlet across selectors, deletion and outlet logic | Phase 1 | [T4-protect-the-technical-seller-outlet-across-selectors-deletion-and-outlet-logic.md](tasks/T4-protect-the-technical-seller-outlet-across-selectors-deletion-and-outlet-logic.md) | [depends: T2] [test-risk] |
| T5 | Isolate POS in dashboard aggregates and add additive source split | Phase 2 | [T5-isolate-pos-in-dashboard-aggregates-and-add-additive-source-split.md](tasks/T5-isolate-pos-in-dashboard-aggregates-and-add-additive-source-split.md) | [depends: T3,T4] [test-risk] |
| T6 | Exclude POS invoices from receivables and collection metrics | Phase 2 | [T6-exclude-pos-invoices-from-receivables-and-collection-metrics.md](tasks/T6-exclude-pos-invoices-from-receivables-and-collection-metrics.md) | [depends: T3] [test-risk] |
| T7 | Filter geographic and outlet-scoring analytics from POS | Phase 2 | [T7-filter-geographic-and-outlet-scoring-analytics-from-pos.md](tasks/T7-filter-geographic-and-outlet-scoring-analytics-from-pos.md) | [depends: T4] [test-risk] |
| T8 | Exclude POS from sales-performance and outlet segmentation | Phase 2 | [T8-exclude-pos-from-sales-performance-and-outlet-segmentation.md](tasks/T8-exclude-pos-from-sales-performance-and-outlet-segmentation.md) | [depends: T4] [test-risk] |
| T9 | Exclude POS from forecast and recommendation projections | Phase 2 | [T9-exclude-pos-from-forecast-and-recommendation-projections.md](tasks/T9-exclude-pos-from-forecast-and-recommendation-projections.md) | [depends: T4] [test-risk] |
| T10 | Exclude POS from measurement; preserve credit service | Phase 3 | [T10-exclude-pos-from-measurement-preserve-credit-service.md](tasks/T10-exclude-pos-from-measurement-preserve-credit-service.md) | [depends: T4] [test-risk] |
| T11 | Preserve POS demand in global stock planning | Phase 3 | [T11-preserve-pos-demand-in-global-stock-planning.md](tasks/T11-preserve-pos-demand-in-global-stock-planning.md) | [depends: T3] [test-risk] |
| T12 | Isolate reminders and outbound outlet broadcasts from POS | Phase 3 | [T12-isolate-reminders-and-outbound-outlet-broadcasts-from-pos.md](tasks/T12-isolate-reminders-and-outbound-outlet-broadcasts-from-pos.md) | [depends: T3,T4] [test-risk] |
| T14 | Implement owned persisted holds and audited void | Phase 4 | [T14-implement-owned-persisted-holds-and-audited-void.md](tasks/T14-implement-owned-persisted-holds-and-audited-void.md) | [depends: T13,T2,T5] [test-risk] |
| T15 | Implement atomic idempotent cash checkout and stock locking | Phase 4 | [T15-implement-atomic-idempotent-cash-checkout-and-stock-locking.md](tasks/T15-implement-atomic-idempotent-cash-checkout-and-stock-locking.md) | [depends: T14,T11,T4] [test-risk] |
| T16 | Add verified non-cash checkout and reusable-reference protection | Phase 4 | [T16-add-verified-non-cash-checkout-and-reusable-reference-protection.md](tasks/T16-add-verified-non-cash-checkout-and-reusable-reference-protection.md) | [depends: T15,T2] [test-risk] |
| T17 | Implement POS walk-in and existing-outlet buyer metadata | Phase 4 | [T17-implement-pos-walk-in-and-existing-outlet-buyer-metadata.md](tasks/T17-implement-pos-walk-in-and-existing-outlet-buyer-metadata.md) | [depends: T16,T4] |
| T18 | Build POS history, invoice access and browser-ready receipt/PDF | Phase 4 | [T18-build-pos-history-invoice-access-and-browser-ready-receipt-pdf.md](tasks/T18-build-pos-history-invoice-access-and-browser-ready-receipt-pdf.md) | [depends: T17,T2] [test-risk] |
| T19 | Implement immutable full refund with audited restock | Phase 5 | [T19-implement-immutable-full-refund-with-audited-restock.md](tasks/T19-implement-immutable-full-refund-with-audited-restock.md) | [depends: T18,T2] [test-risk] |
| T20 | Add client POS API contract and isolated in-memory dummy/live store | Phase 5 | [T20-add-client-pos-api-contract-and-isolated-in-memory-dummy-live-store.md](tasks/T20-add-client-pos-api-contract-and-isolated-in-memory-dummy-live-store.md) | [depends: T18,T2] [test-risk] |
| T21 | Build Kasir transaction entry, lookup, cart and discount UI | Phase 5 | [T21-build-kasir-transaction-entry-lookup-cart-and-discount-ui.md](tasks/T21-build-kasir-transaction-entry-lookup-cart-and-discount-ui.md) | [depends: T20,T13,T16,T17,T2] |
| T27 | Verify real refund-to-dashboard restatement | Phase 5 | [T27-verify-real-refund-to-dashboard-restatement.md](tasks/T27-verify-real-refund-to-dashboard-restatement.md) | [depends: T5,T19] [test-risk] |
| T22 | Build holds, history, refund and device settings screens | Phase 5 | [T22-build-holds-history-refund-and-device-settings-screens.md](tasks/T22-build-holds-history-refund-and-device-settings-screens.md) | [depends: T21,T14,T18,T19,T2] |
| T23 | Implement deterministic USB HID/manual scan and safe optional camera | Phase 5 | [T23-implement-deterministic-usb-hid-manual-scan-and-safe-optional-camera.md](tasks/T23-implement-deterministic-usb-hid-manual-scan-and-safe-optional-camera.md) | [depends: T21] [test-risk] |
| T24 | Document future printer integration boundary | Phase 6 | [T24-document-future-printer-integration-boundary.md](tasks/T24-document-future-printer-integration-boundary.md) | [depends: T22] [no-tdd — structural task] |
| T25 | Add POS route/menu regression and parity verification | Phase 6 | [T25-add-pos-route-menu-regression-and-parity-verification.md](tasks/T25-add-pos-route-menu-regression-and-parity-verification.md) | [depends: T21,T22,T23,T24] |
| T26 | Prove POS concurrency, rollback and numbering on PostgreSQL | Phase 6 | [T26-prove-pos-concurrency-rollback-and-numbering-on-postgresql.md](tasks/T26-prove-pos-concurrency-rollback-and-numbering-on-postgresql.md) | [depends: T15,T16,T19,T25] [test-risk] |
| T28 | Verify acceptance and report operator readiness | Phase 6 | [T28-verify-acceptance-and-report-operator-readiness.md](tasks/T28-verify-acceptance-and-report-operator-readiness.md) | [depends: T26,T27,T5,T6,T7,T8,T9,T10,T11,T12,T18,T19,T25] [test-risk] |
