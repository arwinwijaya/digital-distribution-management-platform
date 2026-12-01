# Formal Software UAT package

Status of this document: **prepared, not executed.** Every "Actual Result" and "Status" cell below is `Not Executed`. UAT approval is a business-stakeholder decision; automated test results do not replace it. Physical barcode scanner and label printer acceptance is tracked separately (see "Hardware acceptance") and does not block software UAT.

Roles in the application (from the RBAC catalog): `platform_owner`, `admin`, `finance`, `sales`, `outlet`, `supplier`, `driver`. Cashiers are users holding the `kasir` menu permission (normally `admin`); there is **no dispatcher role**: POS driver assignment is an `admin`/`platform_owner` action. Do not test roles that do not exist.

## Environment and preconditions

- Run UAT in an isolated Staging/UAT stack with its own database and credentials (see SYSTEM_DESIGN 6.5). Never against the development stack that holds retained smoke-test records, and never against production.
- `POS_WRITES_ENABLED=true`, a provisioned POS seller (`php artisan pos:provision-seller`), seeded RBAC, at least one active driver user, active payment methods `cash` and one non-cash method.
- Set Settings > "Biaya pengiriman Kasir / POS" (free or fixed) before the POS delivery cases; until then POS delivery is intentionally disabled.
- WhatsApp must be disabled or pointed at a sandbox number in UAT (`WHATSAPP_ENABLED=false`) so no real customer is messaged.
- Testers record evidence (screenshot or exported record id) per case.

## Exit criteria (proposal; sign-off belongs to the business)

1. No open critical software defect; no open high-risk security defect.
2. Financial integrity verified: UAT-FIN-* and UAT-POS-* cases pass and reconcile with the dashboard.
3. Inventory integrity verified: UAT-INV-* and refund/return cases pass; no duplicate stock movement.
4. Approved workflows operate end to end (B2B order to payment, POS pickup and delivery, failed delivery and refund).
5. Automated regression green: full PHP SQLite suite, PostgreSQL Unit/Feature, PostgreSQL Concurrency, Web Jest, type check (see SYSTEM_DESIGN 6.5 for the last recorded results).
6. Environment safety validated (UAT-ENV-*).
7. Business-user UAT results recorded in this table with evidence.
8. Hardware acceptance tracked separately and required before production use of physical barcode workflows.

## Test cases

| Test ID | Module | User Role | Scenario | Preconditions | Test Steps | Expected Result | Actual Result | Status | Evidence | Remarks |
|---|---|---|---|---|---|---|---|---|---|---|
| UAT-AUTH-01 | Authentication | all | Valid login lands on the role's home | Active user | Log in with correct credentials | Dashboard/home loads, menu shows only permitted modules | | Not Executed | | |
| UAT-AUTH-02 | Authentication | all | Wrong password | Active user | Log in with a wrong password 3 times | Generic error each time; no hint whether the account exists | | Not Executed | | |
| UAT-AUTH-03 | Authentication | all | Login throttling | Active user | Submit more than 10 wrong logins in a minute | HTTP 429, same message for known and unknown accounts | | Not Executed | | |
| UAT-AUTH-04 | Authentication | all | Forged forwarded header does not bypass throttling | Staging behind nginx | Repeat UAT-AUTH-03 sending a different `X-Forwarded-For` each time | Still throttled | | Not Executed | | |
| UAT-RBAC-01 | RBAC | admin | A role without a permission cannot use it | Matrix row set to none | Open the module URL directly; call its API | Menu hidden; API returns 403 | | Not Executed | | |
| UAT-RBAC-02 | RBAC | platform_owner | Matrix change is audited | none | Change a cell; open Audit Log | Event with previous and new level | | Not Executed | | |
| UAT-PRD-01 | Produk | admin | Create product with a leading-zero barcode | none | Create product with barcode `000705662`; open it | Barcode stored and shown exactly with leading zeros | | Not Executed | | |
| UAT-PRD-02 | Produk | admin | Deactivate product | Active product | Deactivate; try to sell it in POS | Product no longer sellable; history intact | | Not Executed | | |
| UAT-INV-01 | Persediaan | admin | Stock in and adjustment | Product exists | Record stock in 10, adjustment -2 | Balance 8; two movements with reason and actor | | Not Executed | | |
| UAT-INV-02 | Persediaan | admin | Stock cannot go negative | Balance 1 | Stock out 5 | Rejected; balance unchanged | | Not Executed | | |
| UAT-POS-01 | POS | cashier | Cash pickup sale | Stock 10, price 30,000 | Scan barcode, qty 3, pay 100,000 | Total 90,000, change 10,000, stock 7, invoice paid, receipt prints | | Not Executed | | |
| UAT-POS-02 | POS | cashier | Unknown barcode | none | Scan `9999999` | Clear "not found"; cart unchanged | | Not Executed | | |
| UAT-POS-03 | POS | cashier | Non-cash needs reference and exact total | Non-cash method; user holds `kasir_verify` | Pay by transfer without reference; then with wrong amount; then correctly | First two refused; third succeeds; reference stored | | Not Executed | | |
| UAT-POS-04 | POS | cashier without `kasir_verify` | Non-cash hidden | Role lacks `kasir_verify` | Open POS | Only cash offered | | Not Executed | | |
| UAT-POS-05 | POS | cashier | Void unpaid cart | Cart has items | Void and confirm | Cart empty; no transaction, payment or stock change | | Not Executed | | |
| UAT-POS-06 | POS | cashier | Double click on Pay | Cart has items | Double-click Pay | Exactly one sale | | Not Executed | | |
| UAT-POSD-01 | POS delivery | cashier | Delivery disabled until fee configured | Fee unconfigured | Open POS, choose fulfilment | Delivery option disabled with explanation | | Not Executed | | |
| UAT-POSD-02 | POS delivery | admin | Configure fixed fee | none | Settings: fixed 15,000 | Saved; audit event `settings.updated` | | Not Executed | | |
| UAT-POSD-03 | POS delivery | cashier | Cash delivery sale with fee | Fee 15,000 | Sell 3 x 30,000 for delivery; enter recipient, phone, address; pay 110,000 | Breakdown 90,000 + 15,000 = 105,000; change 5,000; receipt shows recipient and "Menunggu driver"; stock deducted once | | Not Executed | | |
| UAT-POSD-04 | POS delivery | cashier | Cash short of the fee | Fee 15,000 | Tender 90,000 | Pay disabled / refused | | Not Executed | | |
| UAT-POSD-05 | POS delivery | cashier | Non-cash must cover fee | Non-cash method | Reference + total 90,000 only | Refused; 105,000 accepted | | Not Executed | | |
| UAT-POSD-06 | POS delivery | admin | Fee change does not alter history | UAT-POSD-03 done | Change fee to 40,000; reopen the old receipt | Old receipt still 15,000 / 105,000 | | Not Executed | | |
| UAT-POSD-07 | Delivery | admin | Assign driver to POS order | Order awaiting driver | Delivery page > Pengiriman POS > pick driver > Tugaskan | Status "Driver ditugaskan"; sale still Lunas | | Not Executed | | |
| UAT-POSD-08 | Delivery | sales / cashier | Unauthorized assignment | none | Try to assign via UI/API | Not offered / 403 | | Not Executed | | |
| UAT-POSD-09 | Delivery | admin | Reassign before start | Assigned | Change driver with a reason | New driver shown; history and audit record previous driver and reason | | Not Executed | | |
| UAT-POSD-10 | Delivery | driver | Driver sees only own delivery | Two drivers | Log in as the other driver | Other driver's delivery not visible/changeable | | Not Executed | | |
| UAT-POSD-11 | Delivery | driver/admin | Complete delivery | Assigned | Start; complete with recipient and proof | Delivered; sale still Paid/Lunas; stock unchanged | | Not Executed | | |
| UAT-POSD-12 | Delivery | admin | Failed delivery, no goods back | In progress | Mark failed with a reason | Failed; no refund; no stock change | | Not Executed | | |
| UAT-POSD-13 | Delivery | admin | Record returned goods | Failed delivery | Returned 3, saleable 2 | Recorded; stock still unchanged; cannot exceed sold | | Not Executed | | |
| UAT-POSD-14 | POS refund | cashier with `kasir_refund` | Refund after failed delivery | UAT-POSD-13 done | Full refund; restock field defaults to 2 | Refund recorded; stock +2 only; refund of delivery fee included in amount; second refund refused | | Not Executed | | |
| UAT-POSD-15 | POS refund | cashier | Refund blocked while goods are out | In progress | Try to refund | Refused with explanation | | Not Executed | | |
| UAT-REF-01 | POS refund | cashier | Full refund restocks only stated units | Paid sale of 3 | Refund, restock 2 | Stock +2; original order/invoice/payment unchanged | | Not Executed | | |
| UAT-REF-02 | POS refund | cashier without permission | Refund hidden | Role lacks `kasir_refund` | Open history | No Refund button; API 403 | | Not Executed | | |
| UAT-B2B-01 | B2B order | outlet | Create order | Outlet user | Order 2 products | Order New; stock deducted; channel assigned by server | | Not Executed | | |
| UAT-B2B-02 | B2B order | admin | Approve order | UAT-B2B-01 | Approve | Confirmed; invoice created | | Not Executed | | |
| UAT-B2B-03 | Delivery | admin | B2B delivery unchanged | Confirmed order | Assign driver; start; complete | Order becomes Delivered | | Not Executed | | |
| UAT-FIN-01 | Payments | outlet | Submitted payment has no effect | Delivered order | Submit transfer | Pending verification; invoice balance unchanged | | Not Executed | | |
| UAT-FIN-02 | Payments | admin (not the recorder) | Verify | UAT-FIN-01 | Verify | Completed; balance reduced; credit recalculated | | Not Executed | | |
| UAT-FIN-03 | Payments | admin (recorder) | Maker-checker | Admin recorded a payment | Verify own payment | 403 | | Not Executed | | |
| UAT-FIN-04 | Payments | admin | Reject | Pending payment | Reject with reason | Rejected; record kept; balance unchanged | | Not Executed | | |
| UAT-FIN-05 | Payments | independent admin/owner | Reverse | Completed payment | Reverse with reason | Reversed; balance restored; verifier cannot reverse their own | | Not Executed | | |
| UAT-FIN-06 | Payments | finance | Trusted cash | none | Record cash as finance | Applied immediately | | Not Executed | | |
| UAT-FIN-07 | Dashboard | admin | Collections by effective date | Payment submitted day 1, verified day 3 | View dashboard for each day | Counted on day 3 only | | Not Executed | | |
| UAT-FIN-08 | Dashboard | admin | POS refund restates the sale period | Sale and refund in different months | View both months | Sale month excludes it; refund month shows no negative sale | | Not Executed | | |
| UAT-CH-01 | Sales Channel | admin | Channel filter and override | Orders on two channels | Filter by channel; override one order with a reason | List filtered; audit has previous/new/reason; POS orders refused | | Not Executed | | |
| UAT-INVC-01 | Invoice | finance | Balance follows payments | Order with payments | Open invoice | Paid/balance equal effective payments | | Not Executed | | |
| UAT-SUP-01 | Supplier | supplier | Own data only | Supplier user | Open supplier views | Only own products/performance | | Not Executed | | |
| UAT-PRM-01 | Promotions | admin | Promotion applies | Active promotion | Create order | Discount per rules | | Not Executed | | |
| UAT-TER-01 | Territories | admin | Outlet assignment is audited | none | Assign outlet to territory | Audit event | | Not Executed | | |
| UAT-CRD-01 | Credit limits | admin | Limit enforced | Low limit | Create order above limit | Refused | | Not Executed | | |
| UAT-AUD-01 | Audit Log | admin | Every sensitive action leaves an event | UAT cases above | Filter the Audit Log | Events for checkout, refund, delivery assign/reassign/return, payment verify/reject/reverse, settings | | Not Executed | | |
| UAT-SET-01 | Pengaturan | admin | Receipt identity | none | Change company name/footer | Appears on new receipts | | Not Executed | | |
| UAT-DUM-01 | Dummy Mode | any | Isolation | Live data exists | Enable Dummy Mode; run a POS sale, a stock in, a payment | Works in memory; browser network panel shows no `/api` requests | | Not Executed | | |
| UAT-DUM-02 | Dummy Mode | any | Cross-module sync | Dummy Mode on | Sell in POS; open Inventory, Invoices, Audit Log, Dasbor | Stock, invoice, audit event and dashboard totals reflect the sale | | Not Executed | | |
| UAT-DUM-03 | Dummy Mode | any | Reset and return | Dummy Mode on | Reset simulation; switch to Live | Simulation back to seed; Live data unchanged | | Not Executed | | |
| UAT-DUM-04 | Dummy Mode | any | Unsupported module | Dummy Mode on | Open Approval Pesanan | Notice that no simulation exists; no data loaded | | Not Executed | | |
| UAT-ENV-01 | Environment | operator | Destructive commands refused | Stack with APP_ENV=production | Run `php artisan migrate:fresh` | Refused by the application | | Not Executed | | |
| UAT-ENV-02 | Environment | operator | Test suite cannot target the UAT database | UAT DB configured | Run the test suite with the UAT database name | Suite refuses to start | | Not Executed | | |

## Hardware acceptance (tracked separately)

All items are **Pending Hardware Acceptance Test - Hardware Not Available / Not Executed.** See SYSTEM_DESIGN 6.3 for the scanner and label-printer checklist. Simulated keyboard-wedge input and ZXing decoding are software evidence only and do not prove device compatibility.
