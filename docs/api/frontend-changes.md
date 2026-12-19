# Front-end changes: what to change and do

Covers the work on branch `feature/cash-invoices-collections-returns` (not merged yet). Everything below is **additive** on the wire except where marked **BREAKING**.
Full field-by-field detail is in the module docs ([sales](./sales.md), [crm](./crm.md), [purchasing](./purchasing.md), [accounting](./accounting.md), [inventory](./inventory.md)); this page is the to-do list.

Legend: **MUST** = the screen is wrong or breaks without it · **SHOULD** = needed to deliver the request · **COULD** = nice to have.

---

## 0. Before you start

| | |
|---|---|
| Backend deploy | Three migrations run: `credit_days` on customers (also **rewrites every customer's `pay_terms` to `Cash`/`Credit`**), `po_number` / `batch_no` on purchase orders, and `is_cash` on invoices (flags existing cash invoices and **moves cash invoices that were `overdue` back to `outstanding`/`partial`**), then **the payment-methods migrations** (§1a) which replace `is_cash` / `pay_type` / `method` / `accepts_payments`. The new permission `fixed-assets.import` needs the roles seeder/sync run. |
| New permissions | `fixed-assets.import` (Accountant/Owner/Administrator level — whoever can create assets) and `payment-methods.view|create|update|delete` (run the roles sync). |
| Changed permission | `collections.create` now also guards `POST /invoices/{id}/collect` and `GET /customers/{id}/open-invoices`. Anyone who could record a collection can use them; show the new buttons on `collections.create` (use `GET /api/v1/permissions` as today). |
| Not changed yet | Removing the package unit / carton count (item 9) and the extra product-import columns (item 5b) are a separate piece of work. **Do not touch product/unit screens yet** (the one exception is the read-only `brand`, §15). |

---

## 1. Cash customers: a cash invoice is "awaiting collection", not debt

**Why:** a cash customer showed a 4M "debt". Cash invoices were being summed as receivables and overdue.

### API changes
- `Invoice` (list + show) gains `is_cash` (bool) and `awaiting_collection` (bool: cash, still owes, `outstanding`/`partial`).
- `status` of a cash invoice is **never `overdue`** (a nightly job used to flip it). Statuses stay `outstanding | partial | paid | overdue | void`.
- `GET /invoices?filter[is_cash]=1` lists cash invoices (generic column filter; `filter[is_cash]=0` for credit).
- Customer statement `GET /customers/{id}/statement`: `summary.outstanding_total` **excludes cash**; new `summary.awaiting_collection_total`.
- AR aging `GET /reports/ar-aging`: cash invoices are **no longer in `customers[]` or `grand_total`**; new top-level `awaiting_collection_total`.
- Sales dashboard `GET /dashboards/sales`: `outstanding` and `overdue` KPIs exclude cash; **new KPI `key: "awaiting_collection"`** (label "Cash awaiting collection", currency, links to the invoices list with `filter[payment_method_id][null]=0&filter[status][in]=outstanding,partial`).
- Analytics dashboard: new `awaiting_collection` next to `outstanding_ar` / `overdue_amount` (both exclude cash now).
- Customer `balance` is no longer moved by collecting, returning against, or voiding a cash invoice (a cash sale never raised it).

### Front-end to do
- **MUST** Invoice status badge: if the invoice has a payment method and `status` is `outstanding`/`partial` show **"Awaiting collection"** (neutral colour), not "Outstanding". Never show it red/"overdue".
- **MUST** Anywhere you add up invoices yourself to show "customer owes", stop; use the API totals above. Cash invoices must not appear in a "debt"/"outstanding" number.
- **MUST** Statement + AR aging screens: add an **"Awaiting collection (cash)"** figure from `awaiting_collection_total` beside outstanding. Do not add it into outstanding.
- **SHOULD** Dashboard: render the new `awaiting_collection` card/KPI (cards are data-driven by `key`, so it may just need a label/icon mapping). Add the same card on the analytics dashboard.
- **SHOULD** Invoices list: add a "Cash / Credit" filter (`filter[payment_method_id][null]`) and a cash chip on the row.
- **SHOULD** Sales order form: backend does **not** yet force a payment method from the customer. When the chosen customer's `pay_terms` is `Cash`, preselect the default (cash) payment method (and ideally lock it). Without that a cash-only customer can still be sold on credit, which is the other way a "debt" appears.

---

## 1a. Payment methods replace every cash/credit/method field — **BREAKING**

**Why:** payment was spelled five ways (`pay_type`, `is_cash`, `method`, `payment_method` strings, `accepts_payments` accounts). Now there is **one list** — `GET /api/v1/collections/payment-methods` — and every method is tied to a chart account, so the books always know where the money went.

### What changed on the wire
| Before | Now |
|---|---|
| Sales order `pay_type: "cash" \| "credit"` | `payment_method_id` — a method = **cash sale**; **omitted / `null` = on credit**. Responses carry `payment_method: { id, name, kind }` or `null`. |
| Invoice `is_cash` | gone. A cash invoice is one whose `payment_method` is not `null`. `awaiting_collection` stays. `filter[is_cash]=1` → `filter[payment_method_id][null]=0` (credit: `=1`). |
| Collection / `collect` / customer payment `method` + `account_id` | `payment_method_id` (**required** on `POST /collections` and `POST /customers/{id}/collections`; optional on `POST /invoices/{id}/collect`, default Cash). Responses: `payment_method` and `account`. |
| Statement rows, customer credits `method` | `payment_method: { id, name, kind }` (`null` for credit created by goods returned, and for settlements given as goods). |
| Supplier payment `method`: `cash\|bank` | `payment_method_id` (required); responses carry `payment_method`. |
| Expense `payment_method: "cash"\|"bank"` | `payment_method_id` (required). |
| Payroll run pay `payment_method: "cash"\|"bank"` | `payment_method_id` (required); the run's `payment_method` is an object. |
| `GET /collections/payment-methods` → `{ data: [{id, code, name, method, default}], methods: [...] }` | `{ data: [{ id, name, kind, active, is_cash, default, account: {id, code, name} }] }`, paginated; users without `collections.view` get `{id, name}` only. |
| Chart-of-accounts `accepts_payments` | removed. Methods are managed at `GET/POST/PUT/DELETE /payment-methods`. |
| Collections import column `Method` | still there, but it is the **name of a payment method**; unknown names are a row error. |

### Front-end to do
- **MUST** Every payment form (collection, customer payment, order, supplier payment, expense, payroll pay): one **Payment method** select filled from `GET /collections/payment-methods`, sending `payment_method_id`. Preselect `default: true`; never hard-code the names.
- **MUST** Sales order form: replace the cash/credit toggle. "On credit" = no method; picking a method makes it a cash sale (no credit-limit check, awaiting collection). Drop `pay_type` from the payload.
- **MUST** Invoice list/detail: replace `is_cash` with `payment_method !== null`; the "Cash / Credit" filter uses `filter[payment_method_id][null]`.
- **MUST** Show `payment_method.name` where `method` / `payment_method` strings were shown (receipts, statements, expense and supplier-payment lists).
- **SHOULD** A **Payment methods** admin screen (list / create / edit / retire) on `/payment-methods` — name, kind, and the chart account it posts to; Cash must stay active (**422** on `kind` otherwise); delete is **409** while the method is in use, so offer "retire" (`active: false`).
- **SHOULD** Chart-of-accounts: remove the "Accepts payments" checkbox; an account used by a method cannot be deactivated or retyped (**422** on `active` / `type`).

---

## 2. Collection form: customer → invoice → collect (items 3, 10, 11)

### New endpoints
| Endpoint | Permission | Notes |
|---|---|---|
| `GET /api/v1/customers/{id}/open-invoices` | `collections.create` | Customer's invoices that still owe (`outstanding`/`partial`/`overdue`, `balance > 0`), **oldest due date first, undated last**. Standard paginated `Invoice` resources. Another company's customer → 404. |
| `POST /api/v1/invoices/{id}/collect` | `collections.create` | **One-click collect.** Empty body = whole remaining balance, method `Cash`, dated today. Returns **201** with the collection (includes `invoice`, `customer`). |

`POST /invoices/{id}/collect` optional body (every field optional):
```json
{ "amount": 120, "payment_method_id": "01m...", "reference": "TRX-9", "payment_date": "2026-12-01", "notes": null }
```
🔄 §1a: `payment_method_id` replaces `method` / `account_id`.
422s come back as `{ "message": "…" }` (not per-field): invoice already paid → `This invoice is already fully paid.`; void → `A void invoice cannot be collected.`; `amount` above the balance → a message saying so. Show `message` in a toast/alert.

### The collection form's payment-method dropdown
🔄 Superseded by §1a: one **Payment method** select from `GET /api/v1/collections/payment-methods`, sending `payment_method_id`. The collection response carries `payment_method` and `account: { id, code, name }`. There is no separate "paid into" / "method" pair any more.

### Changed endpoints
- `POST /api/v1/collections` accepts optional **`customer_id`**. When sent, `invoice_id` must belong to that customer, otherwise **422 on `invoice_id`** ("This invoice does not belong to the chosen customer."). Send both from the new form.
- `GET /collections?search=` now also matches the **invoice number**.
- `GET /invoices/{id}` now includes **`collections[]`** (`id, number, amount, method, reference, payment_date`, oldest first) — this is the invoice ↔ collection link (item 7). `GET /collections` rows already carry `invoice`.

### Front-end to do
- **SHOULD** Rebuild the "new collection" form as three steps: **1) customer picker** → **2) invoice picker** fed by `open-invoices` (show number, due date, total, balance, a cash chip) → **3) amount (prefilled with the balance), method (select), reference, date, notes** → `POST /collections` with `customer_id` + `invoice_id`.
- **SHOULD** Add a **"Collect"** button on: the invoice detail page, each row of the invoices list, and each open invoice in step 2. Visible when `collections.create` and `balance > 0` and status is `outstanding|partial|overdue`. Default action = `POST /invoices/{id}/collect` with no body; offer a small dialog to change amount/method for partial or non-cash payments. Refresh the invoice afterwards (`status`, `paid`, `balance` change).
- **SHOULD** Invoice detail: add a **Collections** panel from `collections[]` (with a link to each collection/receipt). Collection detail/list: link back to the invoice.
- **COULD** Reuse the existing multi-invoice `POST /customers/{id}/collections` (pay one amount across invoices) as an alternative "pay oldest first" option.

---

## 3. Returns: return from an invoice, and "return all" (item 2)

### API changes
- `GET /invoices/{id}/lines`: every line now has **`returnable_qty`** (units still returnable, in the line's own unit; `0` for free-gift lines and fully returned lines).
- `POST /invoices/{id}/returns` accepts **`"return_all": true` instead of `lines`**. It returns everything still returnable on every line (gift lines skipped) with the same `type`, `restocked`, `reason`, `return_date`.
  - Sending both `return_all` and `lines` → **422**.
  - Nothing left to return → **422 on `invoice`**: "Nothing is left to return on this invoice."
  - Per-line over-return → **422 on `lines.N.qty`**: "Only N of this line can still be returned."

### Front-end to do
- **SHOULD** On the invoice page add **"Return items"**: list lines with a quantity input per line, `max = returnable_qty`, disabled at 0; submit `{ type, restocked, reason, lines: [{ line_id, qty }] }`.
- **SHOULD** Add a **"Return all items"** button → `{ type, restocked, reason, return_all: true }` (still ask for `type`; `restocked` and `reason` as today). Disable it when every `returnable_qty` is 0.
- **COULD** After success show the created return records; refresh the invoice (`balance`, `returned_total`).

---

## 4. Old batch + cost on sales (item 4)

### API changes
- `GET /sales-orders/{id}/lines` and `GET /invoices/{id}/lines`: each line now has
  - `from_old_batch` (bool) — any batch used is "old" (a newer receipt of the same product exists in the same warehouse),
  - `batches[]` — `{ batch_no, qty_cartons, rcv_date, exp_date, is_old_batch, cost_per_carton }`, earliest-expiring first.
  - Before the stock has left (draft order) both are empty/false; a cancelled delivery empties them again.
  - **`cost_per_carton` exists only for the Administrator**; for everyone else the key is **absent**. Do not assume it.
- `GET /products/{id}/batches` and `GET /warehouses/{id}/batches`: each batch now has **`is_old_batch`** (`cost_per_carton` still admin-only as before).

### Front-end to do
- **SHOULD** Order/invoice line rows: a **"From old batch"** badge when `from_old_batch`, expandable to the `batches[]` table (batch no, qty in cartons, received date, expiry; cost per carton column **only when the key is present**).
- **SHOULD** Order-entry batch picker (lines accept `batch_no`) and stock/batch screens: tag batches with `is_old_batch` ("Old batch — received 2026-01-05"); show cost for admins only.
- Note: quantities in `batches[]` are **cartons**.

---

## 5. Purchase orders (item 5a)

### API changes
- `po_number` (≤ 40 chars, optional, **unique per company**): accepted on `POST` / `PUT /purchase-orders`, returned on every PO resource, searchable via `?search=`, used as the printed document number. Duplicate → **422 on `po_number`**.
- `lines[].batch_no` (optional) on create/update; returned on `GET /purchase-orders/{id}/lines` as `batch_no`.
- `POST /purchase-orders/{id}/receive`: **`receipts[].batch_no` is now optional** when the line was ordered with a batch number (the receipt's value wins if both are sent). A line with neither → **422 on `receipts.N.batch_no`**.
- PO import (`POST /purchase-orders/import`): new optional column **`Batch Number`** (defaults to the PO number as before); PO Number is now stored in `po_number`. **Re-download the template** (`GET /purchase-orders/import-template`).

### Front-end to do
- **SHOULD** PO form: add a **PO number** input (show the 422 under it) and a **Batch number** input per line.
- **SHOULD** PO list/detail: show `po_number` (fall back to the id when null); search already covers it.
- **SHOULD** Receive screen: prefill each receipt's batch field from `line.batch_no`; only require it when empty.
- **SHOULD** Import dialog: refresh the template link/column help.

---

## 6. Customers: payment terms (item 6)

### API changes — **BREAKING for anything that compares `pay_terms`**
- `pay_terms` is now only **`"Cash"` or `"Credit"`**. Old free text (`Account`, `Net 30`, `cash only`, `نقدي` …) was migrated; the API still *accepts* those words on write and normalizes them, but anything else → **422 on `pay_terms`** ("Pay terms must be Cash or Credit.").
- New **`credit_days`** (0–365, nullable) on customers: how many days a credit customer has to pay. Sending `Net 45` sets `credit_days = 45` unless `credit_days` is sent explicitly.
- Customer import: new column **`Credit Days`**; `Pay Terms` accepts Cash/Credit and the usual words. **Re-download the template** (`GET /customers/import-template`).
- Imported invoices of a credit customer are now due `credit_days` after issue (30 when empty).

### Front-end to do
- **MUST** Replace any `pay_terms` text input with a **select: Cash / Credit**. Remove any code comparing against `"Account"` / `"Net 30"` (it is `"Credit"` now).
- **SHOULD** Show a **Credit days** number input only when `Credit` is chosen; hide/clear it for Cash. Show both on the customer page and list.
- **SHOULD** Customer import dialog: updated template + column help.

---

## 7. Fixed assets import (item 8)

### New endpoints (permission `fixed-assets.import`)
- `GET /api/v1/fixed-assets/import-template` → `fixed-assets-import-template.xlsx`
- `POST /api/v1/fixed-assets/import` (multipart `file`, `.xlsx`/`.csv`)

Columns: `Name`*, `Category`* (existing asset model, by name), `Acquisition Date`*, `Original Value`*, `Salvage Value`, `Depreciation Start Date`, `Method` (`straight_line | declining_balance | declining_then_straight`), `Duration Periods`, `Period Months` (1,2,3,4,6,12), `Serial Number`, `Location`, `Reference`, `Supplier` (by name), `Assigned To Email`, `Notes`.

Behaviour: every row becomes a **draft** asset with its depreciation board planned from its category; **nothing is posted to the ledger** (activate afterwards). Duplicates (same name + date + value + serial) are **skipped**. Any bad row → **422 and nothing is imported**.

Response is the standard import shape — success: `{ created, updated, skipped, warnings }`; failure: **422** `{ message, errors: [{ row, errors: { column: [messages] } }] }` (reuse your existing import dialog).

### Front-end to do
- **SHOULD** Fixed assets list: **Import** button (+ "Download template") gated on `fixed-assets.import`, reusing the shared import dialog; after success refresh the list and tell the user the assets are **drafts to activate**.

---

## 8. Things that look different but need no work
- Printed documents: PO print uses `po_number` automatically.
- Dashboard cards are data-driven; only labels/icons for the new `awaiting_collection` key may be needed.
- Sales Rep / team scoping is unchanged for all new endpoints (`open-invoices` and `collect` respect it).

## 9. Suggested order of work
1. Customers pay-terms select (§6): smallest, unblocks correct cash/credit data.
2. Invoice badges and totals (§1) — fixes the 4M complaint on screen.
3. Collect button + 3-step collection form (§2).
4. Return all / returnable quantities (§3).
5. PO number + batch fields, receive screen (§5).
6. Old-batch badge and cost (§4).
7. Fixed assets import (§7).

## 10. Open points for the product owner
- Backend does not force a payment method from the customer's terms (§1, last bullet). A rule "cash customer ⇒ cash order only" would need a business decision.
- Customers whose `balance` was inflated by imported cash invoices *before* this change keep that stored balance; it is not recalculated.
- Product package-unit / carton removal and the extra product-import columns are still to be designed.

---
---

# Part 2: returned invoices, returns, credit limit, brand, dates

Covers commit `017b9dc` (everything above covers the branch up to and including the collection "paid into" account, §2). Items marked **BREAKING** change what an existing screen receives or must send.

## 11. Before you start (part 2)

| | |
|---|---|
| Backend deploy | Four migrations: `returned` added to the invoice `status` enum (**invoices that were fully returned with nothing paid are moved from `paid` to `returned`**); `customers.credit_limit` made nullable (**every customer still on exactly `50000` becomes `null` = unlimited**); product cost backfill (products with a cost of 0 take the cost of their latest received batch, and warehouse `stock_value` is recalculated); product `brand` overwritten with the supplier's name. |
| Backend tool | `php artisan returns:repair` lists, and `--apply` corrects, returns booked before returns were limited to what an invoice billed. After it runs, some old invoices' `returned_total` and some customers' `credit_balance` change; the front end only needs to refetch. |
| New config | `APP_BUSINESS_TIMEZONE` (default `Africa/Cairo`): the company's day, used for every date that defaults to "today" (§16). |
| No new permissions | Nothing to add to the roles seeder for this part. |

---

## 12. Invoice status `returned`

**Why:** an invoice whose whole value came back as returned goods before anything was paid showed `paid` with `paid = 0`, as if it had been collected.

### API changes — **BREAKING for anything that switches on `status`**
- `Invoice.status` is now `outstanding | partial | paid | overdue | void | returned` (§1 listed the old five).
- `returned` = nothing was paid and everything billed was returned. `balance` is `0` and `returned_total` equals `total`. A `paid` invoice (`paid > 0`) that is returned later **stays `paid`**.
- A `returned` invoice is not in `GET /customers/{id}/open-invoices`, and `POST /invoices/{id}/collect` on it answers 422 "This invoice is already fully paid." (a misleading message, so do not offer the button).
- The invoice list export (`status` column) and the status filter accept the new value (`filter[status]=returned`).

### Front-end to do
- **MUST** Add `returned` to the status badge map, the status filter dropdown, the status type/enum and any translation file. Label "Returned", neutral colour (not green, not red). An unknown status must not fall back to "Paid".
- **MUST** Hide **Collect** (and the collection form's invoice picker entry) when `status` is `returned` or `balance` is `0`.
- **SHOULD** On the invoice page show `returned_total` next to `paid` so "Returned" is explained (`total`, `paid`, `returned_total`, `balance`).

---

## 13. Returns now credit the invoice, and what was already paid becomes customer credit

### API changes
- `POST /returns` with an `invoice_id` now **updates that invoice** (before, only `POST /invoices/{id}/returns` did): `returned_total` rises by the credit and `balance` falls by what the customer still owed. Without `invoice_id` it behaves as before and touches no invoice. A Purchase Return never has one.
- A return **cannot credit more than the invoice billed** (everything already returned counts). **422 on `amount`**: `This return credits X, more than the Y that is left of the invoice.` An invoice with nothing left to credit (free goods) takes goods back only with `amount: 0` (**422 on `amount`**: `Nothing is left of this invoice to credit: record the goods with an amount of 0.`). A void invoice → **422 on `invoice_id`**: `A void invoice cannot take returns.`
- **Goods returned after the customer paid** (all or part of the invoice): the part of the credit beyond what was still owed is booked as **customer credit**, not as a lower receivable. It is recorded as a customer credit row (`method: "Other"`, `reference` = the return number), `customer.credit_balance` rises by it, and it appears on `GET /customers/{id}/statement` as a credit row.
- The invoice's `status` after a return: `paid` when nothing is left owed and something was paid, `returned` when nothing was ever paid, otherwise unchanged.
- Applying that credit to a later invoice, or refunding it, **is not built yet**.
- The return response does not say how much became customer credit; refetch the customer (`credit_balance`).

### Front-end to do
- **SHOULD** Return form (`POST /returns` and the invoice-page return dialogs): show the 422 under `amount` (it carries the amount left). Where you show a "max", use `invoice.total − invoice.returned_total`.
- **SHOULD** After any return, **refetch the invoice** (`status`, `returned_total`, `balance`) **and the customer** (`balance`, `credit_balance`), and the statement if it is open.
- **SHOULD** Customer page: show **`credit_balance`** ("Credit with us"). It was on the customer resource already (always `0.00`); it can be non-zero now. Do not add an "apply" or "refund" action yet.
- **COULD** After returning against an invoice that was `paid` or `partial`, tell the user the extra credit went to the customer's credit balance.

---

## 14. Customer `credit_limit` is optional: `null` means unlimited

### API changes — **BREAKING for anything that reads `credit_limit` as a number**
- `credit_limit` is `number | null` on every customer response (list, show, nested `customer` on orders and invoices). It no longer defaults to `50000`.
- Creating a customer without it, importing one with the column blank, or sending `null` all mean **unlimited credit**. `PUT` with `null` lifts an existing cap; leaving the key out on `PUT` changes nothing.
- A credit order for such a customer is **never refused and never warns**: `POST /sales-orders` and `/sales-orders/deliver` skip the credit-limit 422 and the credit warning.
- Customers that were still on exactly `50000` were set to `null` by the migration. Any other figure was kept.
- `0` is a real limit, not "none".

### Front-end to do
- **MUST** Everywhere `credit_limit` is displayed: show **"Unlimited"** (or "—") for `null`. No `NaN`, no `0`, no `null`.
- **MUST** Customer form: the field is optional, with a placeholder like "Unlimited". Empty input must send **`null` (or omit the key on create), never `0`**.
- **MUST** Remove any client-side credit check or utilization maths (`balance + total > credit_limit`, a usage bar, a percentage). In JS `x > null` is `true`, so it would show a false "over the limit". Rely on the API's refusal and warning.
- **SHOULD** Do not pre-fill 50000 on the new-customer form. Customer import: the `Credit Limit` column is optional; blank = unlimited (re-download the template if you show column help).

---

## 15. Product `brand` is read-only: it is the supplier's name

### API changes — **BREAKING for the product form and import**
- `brand` is no longer accepted on `POST /products` or `PUT /products/{id}`. If you send it, it is **ignored without an error**.
- The product's `brand` is its supplier's `name` (`null` for a product with no supplier), set when the product is saved with a supplier, and **kept in step when the supplier is renamed**. Existing brands were overwritten with the supplier name; whatever people typed ("-", "TEST") is gone.
- `brand` is still returned on product responses and in the product export; `filter[brand]`, `?search=` and the low-stock search still work.
- `GET /brands` now returns the **supplier names in use on products** (same shape: `{ "data": [ { "name": "Acme" } ] }`, `?search=`).
- Product import (`POST /products/import`): **the `Brand` column is removed**. The `Supplier` column is also the brand. **Re-download the template** (`GET /products/import-template`).

### Front-end to do
- **SHOULD** Product create and edit forms: **remove the Brand input** (and its type-ahead on `GET /brands`). Show brand as a read-only "Brand (from supplier)" if you want it visible. Stop sending `brand`.
- **SHOULD** Product list: keep the Brand column and filter; the values are supplier names now.
- **SHOULD** Product import dialog: refresh the template link and column help (`Brand` gone, `Supplier` = brand).
- Note: this is the one exception to the "do not touch product/unit screens yet" row in §0; the package-unit / carton work is still separate.

---

## 16. Dates default to the company's day, and a delivery cannot be dated in the future

### API changes
- Every date that defaults to "today" (order, invoice, delivery, collection, return, complaint, journal entry, purchase order, payment, stock transfer, aging "as of") is the **date in `APP_BUSINESS_TIMEZONE` (Cairo)**, not the server's UTC date. A sale at 01:00 Cairo on the 15th is dated the 15th, not the 14th. Timestamps (`created_at`, `delivered_at`) stay UTC.
- `POST /sales-orders/deliver`: `delivery.delivery_date` must be **today or earlier** (the company's today). Later → **422 on `delivery.delivery_date`**: `A delivery that is recorded now cannot be dated in the future: leave the date out, or create the order and deliver it on the day.` Left out, it is today. To deliver on a later day, create the order and deliver it that day.

### Front-end to do
- **SHOULD** Delivery date field on the "sell and deliver" form: leave it empty by default (the server picks today) or cap the picker at today **in Cairo time**. Do not derive "today" from the browser's clock if users can be in another timezone. Show the 422 under the field.
- **SHOULD** Anywhere you pre-fill "today" into an order, collection, return or journal date, either send nothing or use the Cairo date, so the screen and the server agree around midnight.
- **COULD** Keep showing `created_at` converted to the user's local time; only the *date* fields follow the company's day.

---

## 17. Same fields, different values (no code change, but check any client-side maths)
- `GET /warehouses` `stock_value` is now the sum of **batch quantity × batch cost**, so it matches the ledger's Inventory account (a free gift counts as 0). Use the API figure; do not recompute it from product cost.
- Product `pack_cost_price` / `cost_price` (Administrator only) now **follow the most recently received non-gift batch**: a goods receipt can change them. Products with a cost of 0 were backfilled from their latest batch.
- A fully returned unpaid invoice no longer counts as `paid` in any status-based total or filter; count `returned` separately if you tally by status.

## 18. Suggested order of work (part 2)
1. `returned` status in badges, filters and Collect visibility (§12): smallest, and stops wrong "Paid" labels.
2. Nullable `credit_limit` in the customer form and every display (§14): this is the one that shows `NaN` or false warnings if missed.
3. Product form brand removal + import template (§15).
4. Return form errors, refetch after return, customer `credit_balance` (§13).
5. Delivery date handling (§16).

## 19. Open points for the product owner (part 2)
- Customer credit from returns on paid invoices can be seen but **not applied to a later invoice or refunded** yet.
- The return response does not report how much became customer credit; if the screen should say so, the API needs a field.
- Old brand text was overwritten with supplier names and cannot be recovered.
