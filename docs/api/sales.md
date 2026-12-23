# Sales Orders, Invoices, Deliveries & Collections

> **Flags:** 🆕 NEW = new endpoint, 🔄 CHANGED = existing endpoint that now
> accepts or returns more. Added in this update: per-line warehouse, free-gift
> lines, ordering in packaging units, **minimum selling price**, edit/delete of
> draft sales orders, **invoice void**, and **invoice import**.
>
> **Latest update:** 🆕 readable **document numbers**, 🆕 **collect by customer**,
> 🆕 **returns from an invoice**, 🆕 **cancel a delivery** (stock and cost come back),
> 🆕 **duplicate an order**, 🔄 free quantity drawn from **gift stock**, 🔄 order header
> (customer's rep, cash vs credit terms, delivery date, shipping, discount %, optional line warehouse).

**Ownership scoping**: a `Sales Rep` only sees/creates their own orders
(`sales_rep_id`), and only sees invoices/deliveries/collections tied back to
one of their own orders. 🔄 "Their own" now follows the reporting line: a user whose data scope is `team` (a Sales Rep by default, any
manager you set to `team`) sees the orders, invoices, collections and deliveries of themselves **and everyone who reports to them**;
a manager left on `all` sees everything. Creating or editing an order for a `sales_rep_id` outside your team is **422**
(`You can only create orders under your own name or a member of your team.`). See [Reporting line](./README.md#reporting-line-who-sees-whose-data--new).
The **warehouse managers** of the warehouses an order draws from can see what is due to leave their warehouse in
[`GET /warehouses/{id}/outgoing`](./inventory.md#get-apiv1warehousesidoutgoing--new) and are notified as the order moves. Any other role with the sales permissions (`sales-orders.view`/`create`... or,
for invoices/collections, the `invoices.*` / `collections.*` ones the `Accountant` role holds — see below)
sees/acts on everything. Warehouse assignment (`user_warehouses`) is
unrelated to any of this — a Sales Rep or Manager is never assigned to a
warehouse, so `warehouse_id` on an order can be any real warehouse.

**Invoices and collections are also accessible to Accounting.** An
`Accountant` (who has `accounting.*` permissions but no `sales.*` ones per
spec §2's role table) can view invoices and record collections — recording
a payment is their job. They cannot see or touch sales orders themselves.

---

## Document numbers 🆕 NEW

Orders, invoices, deliveries, collections and returns each carry a readable `number`, counting up without gaps per company:
`SO-000123`, `INV-000123`, `DLV-000123`, `COL-000123`, `RET-000123`. It is assigned when the document is first saved, shows in every
resource and printed document, and `?search=` finds a document by it. The invoice has its own sequence (it is created from the order
when it is invoiced or delivered), so `SO-000042` does not become `INV-000042`. Existing documents were numbered oldest first.

`GET /api/v1/sales-orders/next-number` (`sales-orders.create`) answers `{ "data": { "number": "SO-000124" } }` for a form to show
while it is open. It does **not** reserve the number: the real one is assigned when the order is saved, so an abandoned form
leaves no gap.

> 🔄 `GET /sales-orders?search=` used to fail with a server error (it searched columns that do not exist). It now matches the
> number, notes, customer, sales rep and warehouse names.

## `GET /api/v1/sales-orders`

Requires `sales-orders.view`. Paginated, newest `order_date` first.

## `GET /api/v1/sales-orders/{id}`

Includes `lines_count` and `invoices_count`. `403` if a Sales Rep requests
another rep's order.

## `GET /api/v1/sales-orders/{id}/lines`, `/invoices`

The order's lines (each with its `product`) and invoices, each as its own
list. Same access as the order show. Paginated like every list (**10 per page by default**, `?per_page=`, `?page=`, follow `links.next`); `search`, `filter[...]` and `sort_by` work as described in the README.

🆕 **Which batch the stock came from.** Once an order's stock has left the warehouse, each line also carries `batches` — the batches it was
drawn from, earliest-expiring first — and `from_old_batch`, true when any of them is **old**: a newer receipt of the same product is in the
same warehouse, so what that stock cost can differ from what the newest stock cost. Each entry is `{ batch_no, qty_cartons, rcv_date, exp_date,
is_old_batch, cost_per_carton }`; **`cost_per_carton` is shown to the Administrator only**, as everywhere else. Before delivery `batches` is `[]`
and `from_old_batch` false; a cancelled delivery gives the stock back, so its batches disappear again. Lines of the same product on one order
share the batch list (stock is deducted per product). `GET /invoices/{id}/lines` says the same.

## Printing 🆕 NEW

`GET /api/v1/invoices/{id}/print` (`invoices.print`), `GET /api/v1/sales-orders/{id}/print` (`sales-orders.print`),
`GET /api/v1/deliveries/{id}/print` (`deliveries.print` — the delivery note: quantities and batches, no prices) and
`GET /api/v1/collections/{id}/print` (`collections.print` — the payment receipt) return the document as a page ready for A4, or as
data with `?format=json`. See [Printing documents](./README.md#printing-documents--new). The Accountant can print invoices and receipts.

> 🔄 `GET /deliveries/{id}` and `PUT /deliveries/{id}/deliver` were not limited to the caller's company; another company's delivery is now **404**.

## `POST /api/v1/sales-orders` 🔄 CHANGED

> 🔄 **CHANGED.** Order lines gained four things, all optional and backward
> compatible: a **warehouse per line**, an **`is_gift` flag**, ordering in any
> **packaging unit**, and a **minimum selling price** check. Details right after
> the request example below.

Requires `sales-orders.create`. Validates stock availability (FEFO, no deduction yet)
and, for an order **on credit** (no `payment_method_id`), that the order wouldn't push the customer
over their `credit_limit` — **before writing anything**. A customer without a `credit_limit` (`null`) has unlimited credit and is never refused.

🔄 `order_date` is **required** (a date; **422** on `order_date` when it is missing) — on `POST /sales-orders` and on the quick-sale endpoints (`POST /sales-orders/deliver`, `POST /invoices/quick-sale`). `payment_method_id` stays optional: left out or `null`, the order is on credit.

**Request**
```json
{
  "customer_id": "01m...",
  "sales_rep_id": null,
  "warehouse_id": "01m...",
  "payment_method_id": null,
  "grace_period": 30,
  "invoice_discount": 0,
  "notes": null,
  "order_date": "2026-09-17",
  "lines": [
    { "product_id": "01m...", "batch_no": null, "qty": 5, "unit": "Carton", "unit_price": 65, "discount_pct": 5, "free_qty": 0 }
  ]
}
```
- 🔄 **Header changes.**
  - `sales_rep_id` omitted: the order goes to the **customer's own sales rep** when the caller may hand orders to them
    (their own team, or everyone for a user who sees everything); otherwise to the caller.
  - `grace_period` only means something on **credit**. A `cash` order is stored with `grace_period: 0` and no `due_date`
    (editing an order to cash clears them).
  - `delivery_date` (optional date): when the customer wants the goods. The delivery keeps its own actual date.
  - `shipping_cost` (optional, ≥ 0). Whether it is **added to the total** depends on the company setting
    `shipping_cost_paid_by_company` (`GET/PUT /settings`, default `true` = the company's own cost, not charged). With it `false`
    the cost is added to `total`, fixed on the order at creation (`shipping_charged: true`), and the invoice books it as income
    (Cr 4200 Other Income) outside the VAT base.
  - `invoice_discount_pct` (optional, 0-100): the invoice discount as a percentage of the subtotal; the amount is returned in
    `invoice_discount`. Send either this or `invoice_discount`, not both (422).
  - `warehouse_id` (optional): the warehouse lines draw from when a line does not name its own. A line with **no** warehouse and
    no order warehouse is taken from the active warehouse that holds the stock.
- 🔄 **Free quantity comes from gift stock.** `free_qty` on an ordinary line is no longer taken from regular stock: the paid
  `qty` is taken from regular stock and the `free_qty` from **free-gift stock**, each rounded up to whole cartons separately
  (10 paid + 2 free packs of a 12-pack carton = 1 regular + 1 gift carton). If gift stock is short the order is refused (422
  `shortfalls`, with `gift: true`) and the warehouse manager and the order's owner get a `gift_stock_short` notification.
  A product with no gift stock cannot be sold with a free quantity. Explicit `is_gift` lines work as before.
- 🔄 **Shortfalls name what is short**: each entry in `shortfalls` also carries `product_name`, `sku`, `warehouse_name` and `gift`.
- Only **active** products can be ordered (an inactive product is a 422 on `lines.N.product_id`).
- `lines.N.warehouse_id` 🆕 (optional): draw this line from a different
  warehouse than the order's `warehouse_id` (the default). One order can be fed
  from several warehouses — stock is validated, and later deducted, **per line
  against that line's warehouse**. Pick warehouses with
  `GET /products/{id}/availability`
  ([inventory.md](./inventory.md#get-apiv1productsidavailability--new)).
  A shortfall names the line's warehouse in `shortfalls[].warehouse_id`.
- `lines.N.unit_id` 🆕 (optional): order in any packaging unit of the product
  instead of `unit` (`unit` becomes optional). Stock need = `(qty + free_qty) ×
  unit base size ÷ carton size`, rounded **up** to whole cartons. `unit_price` is
  then **per that unit**.
- `lines.N.is_gift` 🆕 (optional, default `false`): a **free-gift line**. It is
  sold at **0** (`unit_price` is ignored and not required), adds nothing to the
  totals, and draws **only from free-gift stock** (bonus stock received through a
  purchase order's `free_gifts`) — never from paid stock; ordinary lines never
  touch gift stock. A gift line asking for more than the gift stock holds is the
  usual 422 `shortfalls`.
- **Minimum selling price** 🆕: for every non-gift line, `unit_price × (1 −
  discount_pct/100)` must be **at least** the product's `min_selling_price` for
  that unit (`min_selling_price × the unit's base size`; per carton for
  `unit: Carton`). Below it is **422** on `lines.N.unit_price`. Products without
  a minimum have no floor. The seller can price anywhere at or above it.
- `sales_rep_id`: omit to default to the authenticated user. A Sales Rep may
  only submit their own id (or omit it) — submitting someone else's is `422`.
- `unit`: `"Carton"` or `"Pack"`. A Pack-unit line's stock need is rounded
  **up** to whole cartons (`ceil(qty / product.carton_qty)`) since batches
  only track carton-level quantities — ordering a handful of packs still
  reserves a full carton.
- `free_qty`: shipped but not billed — contributes to the stock check, not
  to `subtotal`.
- `batch_no` on a line is informational only. Actual deduction (when it
  happens, on the status transition) always follows FEFO regardless of what
  was suggested here.

**Line math**: `line.subtotal = qty × unit_price × (1 − discount_pct/100)`,
rounded to 2dp. `line.tax = line.subtotal × product.tax_pct/100`.
`order.subtotal = Σ line.subtotal`, `order.tax_amount = Σ line.tax`,
`order.total = subtotal + tax_amount − invoice_discount`.

**201** — the created order with lines (see shapes above). 🔄 Each line now also
returns `warehouse_id` (its own or the order's), `unit_id`, `base_qty` and `is_gift`.

**422 — below minimum selling price** 🆕:
```json
{
  "message": "The price after discount cannot be below the minimum selling price of 80 for this unit.",
  "errors": { "lines.0.unit_price": ["The price after discount cannot be below the minimum selling price of 80 for this unit."] }
}
```

**422 — insufficient stock**:
```json
{
  "message": "Insufficient stock to satisfy every line.",
  "shortfalls": [
    { "product_id": "01m...", "warehouse_id": "01m...", "needed": 50, "available": 20, "unit": "pack" }
  ]
}
```

`needed` and `available` are counted in **packs** (`unit: "pack"`), even when the line was ordered in cartons: 5 cartons of a 10-pack carton against 2 cartons in stock is `needed: 50, available: 20`.

**422 — credit limit exceeded**:
```json
{
  "message": "This order would push the customer over their credit limit.",
  "customer_id": "01m...",
  "credit_limit": 1000,
  "current_balance": 900,
  "order_total": 351.98
}
```
Only checked for orders on credit (no `payment_method_id`) — cash orders never check this. When a
credit order crosses **85%** utilization without exceeding it, a
`credit_warning` notification is created for the order's sales rep (visible
once the notifications endpoint ships).

**422 — validation** (missing fields, unknown `customer_id`/`product_id`,
a Sales Rep naming another rep as `sales_rep_id`).

**403** — user lacks `sales-orders.create`, e.g. `Customer Service`.

## `POST /api/v1/sales-orders/deliver` 🆕 NEW

**Create the order and deliver it in one call** — for a counter / van sale where
the goods leave with the customer, so there is no separate "create" then
"deliver" round trip. It is exactly `POST /sales-orders` followed by
`PUT /sales-orders/{id}/status` → `delivered`, done atomically.

Requires **`sales-orders.quick-deliver`** (**403** otherwise, e.g. Customer
Service). A Sales Rep creates it under their own name.

**Request** — everything `POST /sales-orders` takes (same lines, per-line
`warehouse_id`, `is_gift`, `unit_id`, minimum-price and credit rules), plus an
optional `delivery` block:

```json
{
  "customer_id": "01m...", "warehouse_id": "01m...", "order_date": "2026-10-12", "payment_method_id": "01m...cash",
  "lines": [ { "product_id": "01m...", "qty": 4, "unit": "Carton", "unit_price": 100 } ],
  "delivery": {
    "driver": "Hassan", "delivery_date": "2026-10-12",
    "notes": "Left at the gate",
    "invoice_data": "delivery-invoices/01m.../a1b2c3.jpg"
  }
}
```

`delivery.invoice_data` is the signed / delivered invoice copy, a path from
`POST /deliveries/invoices` (**422** `delivery.invoice_data` otherwise). Every
`delivery` field is optional; `delivery_date` defaults to today and cannot be later than today (**422** `delivery.delivery_date`: this call
records a delivery that has happened; to deliver on a later day, create the order and deliver it that day).

🔄 **"Today" is the company's day, not the server's.** Document dates that default to today — the order, invoice, delivery, collection, return,
journal entry, purchase and payment dates — are the date in `app.business_timezone` (`APP_BUSINESS_TIMEZONE`, default `Africa/Cairo`), so a sale
made at 1 AM Cairo time on the 15th is dated the 15th, not the 14th. Timestamps (`created_at`, `delivered_at`) are still UTC.

**What happens, in one transaction**

1. stock is checked and the order created (credit limit, FEFO per line warehouse,
   minimum price — the usual 422s apply);
2. the order moves to `delivered`: stock is deducted FEFO, the invoice and its
   journal entry (Dr Receivable / Cr Revenue + VAT) are created, a credit
   order raises the customer balance, and the delivery is created already
   `delivered`;
3. the `delivery` details are written onto that delivery (audit-logged).

If any step fails — insufficient stock, credit limit, price below the minimum, a
bad file path — **nothing is saved**: no order, no stock movement, no invoice.

**201** — the order exactly as `PUT /sales-orders/{id}/status` returns it for
`delivered`: `status: "delivered"`, `invoices_count: 1` and the `delivery`
object (`status: "delivered"`, `driver`, `delivery_date`, ...). Use
`GET /sales-orders/{id}/invoices` for the invoice id.

## `POST /api/v1/sales-orders/{id}/duplicate` 🆕 NEW

Requires `sales-orders.create`. A new **draft** with the same customer, terms and lines as an existing order (a repeat order), dated
today and with its own number. Stock, credit limit and minimum prices are checked again exactly as on create, so it can be refused
with the usual 422 `shortfalls`. **201** — the new order. A sales rep can only copy an order they may see.

## `POST /api/v1/invoices/quick-sale` 🆕 NEW

The same call as `POST /sales-orders/deliver` (permission `sales-orders.quick-deliver`), offered where the user looks for it — on
the invoices screen. Creates the order, deducts the stock, creates the invoice and its journal entry and a delivered delivery in one step.

## `PUT /api/v1/sales-orders/{id}` 🆕 NEW

Requires `sales-orders.update` (+ ownership if Sales Rep). **Draft orders only** — once an
order is picking/invoiced/delivered/cancelled its stock, invoice and journal
entry were created from the old values: **422**
`{"message": "Only draft sales orders can be changed or deleted."}`.

Partial update with the create fields. Header fields update in place; `lines`,
if sent, **replace every line** and the order is re-priced and re-validated
exactly as on create (credit limit, per-line-warehouse FEFO availability,
minimum selling price, gift rules). If `lines` is omitted but the customer,
warehouse, `payment_method_id` or `invoice_discount` change, totals and availability are
re-checked against the existing lines. Audit-logged. **200** — the order. Another
tenant's order is **404**.

## `DELETE /api/v1/sales-orders/{id}` 🆕 NEW

Requires `sales-orders.delete` (+ ownership if Sales Rep). **Draft orders only** (same
**422**) — a draft has no stock, invoice or journal side effects, so the order
and its lines (cascade) simply go. Anything further along: set the status to
`cancelled`. **204**; audit-logged as `DELETE`.

---

## `PUT /api/v1/sales-orders/{id}/status`

Requires `sales-orders.change-status` (+ ownership if Sales Rep). Drives the whole
lifecycle — this is where stock actually leaves the warehouse.

**Request**
```json
{ "status": "invoiced" }
```
Valid values: `picking`, `invoiced`, `delivered`, `cancelled`. Allowed
transitions:

| From | May go to |
|---|---|
| `draft` | `picking`, `invoiced`, `delivered`, `cancelled` |
| `picking` | `invoiced`, `delivered`, `cancelled` |
| `invoiced` | `delivered` |
| `delivered` | *(terminal)* |
| `cancelled` | *(terminal)* |

Anything else (e.g. `delivered` → `picking`, or re-`cancelled`) is `422`.

**What happens on the first transition to `invoiced` or `delivered`**
(idempotent — re-running the same transition, or advancing further, never
repeats these):
1. FEFO stock deduction across every line, exactly like the pre-flight
   check at order creation but now actually decrementing batches. If stock
   has become insufficient since the order was created (e.g. taken by
   another order), this returns the same `422` shortfall shape as order
   creation and **nothing changes** — status included.
2. An invoice is auto-created from the order's totals (skipped if one
   already exists for this order — going `invoiced` → `delivered` does not
   create a second one).
3. A balanced journal entry posts: Dr Accounts Receivable (1200) for the
   invoice total, Cr Sales Revenue (4100) for the subtotal, Cr VAT Payable
   (2300) for the tax (a zero-value side, e.g. tax-exempt, is simply
   omitted rather than posted as a $0 line).
4. For orders on credit (no payment method), the customer's AR `balance` increases by
   the invoice total.
5. 🔄 A second balanced entry books the **cost of goods sold**: Dr Cost of
   Goods Sold (5100) / Cr Inventory (1300) for the cost of the batches the
   FEFO deduction actually took (free-gift stock costs nothing, so adds
   nothing). Posted once per order, together with the stock deduction.

**Additionally, on transition to `delivered`**: the order's one delivery
record is created (or updated) with `status: "delivered"` and a real
`delivered_at` timestamp.

**200** — the order, with `invoices_count` (0 until the first
`invoiced`/`delivered` transition — the invoice itself is at
`GET /sales-orders/{id}/invoices`) and `delivery` (`null` until the order
actually reaches `delivered`). This is the only sales-order endpoint that
includes `delivery`.
**422** — invalid transition, insufficient stock (same shortfall shape
as order creation), or 🆕 **the warehouse has not confirmed every item is ready** (see below).
**403** — Sales Rep on someone else's order, or missing `sales-orders.change-status`.

---

## Warehouse readiness: ready before invoiced 🆕 NEW

Before an order can go to `invoiced` or `delivered`, **the warehouse must say every item is ready** — or say an item is short so an administrator can
move it to another warehouse. Each order line carries `fulfilment_status` (`pending`, `ready`, `short`), `fulfilment_note`, `fulfilment_by`,
`fulfilment_at`; the order carries `readiness` (on `GET /sales-orders` and `/sales-orders/{id}`): `ready` when every item is ready, `short` when any
item is short, otherwise `pending`.

- A new order (and any item added by editing an order) starts `pending`. Editing an order's items sends it back to the warehouse.
- `PUT /sales-orders/{id}/status` to `invoiced` / `delivered` is **422** ("The warehouse has not confirmed that every item of this order is ready.")
  until every line is `ready`. Nothing changes — no stock leaves, no invoice.
- **Not required** for a counter sale (`POST /sales-orders/deliver`, `/invoices/quick-sale`: the goods are handed over on the spot), and orders that
  existed before this was introduced are treated as ready.

### `GET /api/v1/order-preparations`

Requires `order-preparations.view`. The warehouse's work queue: draft/picking orders with items still to prepare **in the warehouses the user works
in** (assigned to, manages, or reports into; Administrator and Owner see all). Each order lists only the items in the user's warehouses, plus the
order's overall `readiness`. `?state=pending` (an item not looked at yet) or `?state=short`. Paginated (`per_page`). `GET /order-preparations/{id}`
is one order (**403** if none of its items are in the user's warehouses).

### `POST /api/v1/order-preparations/{id}/ready`

Requires `order-preparations.prepare` (Warehouse Manager, Warehouse Employee, Administrator). Marks the user's items ready (all of theirs not yet ready,
or just `{ "line_ids": ["01m..."] }`). When this makes the **whole** order ready the rep is notified (`order.ready`). **200** — the order.
**403** — none of the (named) items are in the user's warehouses. **422** — the order is already invoiced/delivered or cancelled, or a `line_id` is not on it.

### `POST /api/v1/order-preparations/{id}/short`

Requires `order-preparations.prepare`. Body: `{ "lines": [{ "line_id": "01m...", "note": "Only 2 cartons left" }] }` (at least one). The items become
`short`, the order's `readiness` is `short`, and the rep and everyone who can move items (`order-preparations.reassign`) are notified (`order.short`).
**200** — the order. **403** / **422** as above.

### `POST /api/v1/order-preparations/{id}/lines/{line}/reassign`

Requires `order-preparations.reassign` (Administrator, Owner). Body: `{ "warehouse_id": "01m..." }`. Moves **that item** to another warehouse — which must
have enough of it (**422** otherwise, naming what it has and what is needed, in cartons or packs) and not be the one it is already in. The item goes back
to `pending` (its note cleared) for the new warehouse to prepare; that warehouse's manager and staff and the rep are notified (`order.reassigned`).
Only an order that is not yet invoiced can be changed (**422** otherwise). **200** — the order.

---

## Administrator: edit and delete in any state 🆕 NEW

An **Administrator** (the role, not a permission) can edit or delete a sales order, invoice, delivery, collection or return **in any state**. Everyone
else keeps the old rules (only a draft order can be edited or deleted; a delivery with collections cannot be cancelled...). Whatever the document did is
undone with it, so stock, the books, the customer's balance and the invoice always agree. All of it happens in one transaction: if any step cannot be
undone, **nothing changes** and the answer is **422** with the reason.

| Request (Administrator) | What happens |
|---|---|
| `DELETE /sales-orders/{id}` | Any state. Its returns, collections, delivery and stock movement are reversed (stock back in the batches it came from, cost of sale reversed, invoice voided, customer's balance restored) and the order is deleted. Its invoices stay, **void**, with `so_id: null` (invoices are never hard-deleted). |
| `PUT /sales-orders/{id}` on an `invoiced` / `delivered` order | The order is **re-issued**: the sale is reversed, the change applied, stock taken again, a **new invoice** issued (the old one is void), the order is back at the status it had (a delivery keeps its date), and the collections are put back on the new invoice with the same numbers, amounts, collectors and finance state. The items are marked `ready`: an edit does not send it back to the warehouse. |
| `PUT /sales-orders/{id}` that changes no item, price, discount, customer, warehouse, payment method or grace period (notes, dates, rep) | Made in place; nothing else is touched. |
| `PUT /sales-orders/{id}` on a draft, picking or cancelled order | As for a draft: nothing was dispatched, so there is nothing to undo. |
| `DELETE /collections/{id}` 🆕 | Permission `collections.delete` (only the Administrator role has it unless it is granted by name). Any state (pending, confirmed, rejected): the invoice's `paid` / `balance` / `status`, the customer's balance and the books (cash, bank or 1130 held) go back as before it. **204**. |
| `DELETE /returns/{id}` 🆕 | Permission `returns.delete` (same). A sales return in any state: the goods it put back are taken out of stock again, the invoice's `returned_total` / `balance` / `status`, the customer's balance (or the credit it gave him) and the credit note's entry are put back. **204**. A purchase return is **422**. |
| `POST /deliveries/{id}/cancel` | Goes through even with collections or returns on the order's invoice: they are undone and removed first. |
| `POST /invoices/{id}/void` | An invoice whose goods have left cancels its order and delivery too (stock back, cost reversed); collections and returns are undone and removed first. |

**Refused (422), nothing changed:**

- Editing items or prices of an order that has **returns** against it: "Delete the returns made against this order before changing its items." (Delete the
  returns, edit, then record them again.)
- A re-issue whose **new total is below what was already collected**: delete or lower the collections first.
- Stock a return put back, or a sale opened (loose packs), that has been **sold on since**: it cannot be taken back.

A removed collection or return leaves its own **audit log** entry (`DELETE`) with what it was; a deleted order too. Journal entries are never deleted: each
reversal is a new entry (`Collection … deleted: reversal of the receipt`, `Sales return … deleted…`, `Cancelled delivery: reversal of cost of goods sold…`),
so the ledger shows both and nets to zero. Money that was **really received** for a deleted or cancelled sale is not paid back by this: refund it
outside the system.

---

## Invoices

### `GET /api/v1/invoices`, `GET /api/v1/invoices/{id}`

Requires `invoices.view`. Includes `lines_count` (lines
are mirrored from the originating sales order — there's no separate
invoice-lines table) and `collections_count`.

```json
{
  "data": {
    "id": "01m...", "so_id": "01m...", "customer_id": "01m...",
    "issued_date": "2026-09-18", "due_date": null,
    "subtotal": "650.00", "tax_amount": "91.00", "total": "741.00",
    "paid": "300.00", "balance": "441.00", "status": "partial",
    "payment_method": null, "awaiting_collection": false,
    "lines_count": 3,
    "collections_count": 1
  }
}
```
`status`: `outstanding` (paid = 0) → `partial` (0 < paid < total) → `paid`
(paid ≥ total), 🆕 `returned` (nothing was paid and everything billed was returned: a fully returned invoice is no longer called `paid`), and `overdue` when a **credit** invoice's due date passes while it is unpaid (a scheduled command flips it). Invoices are never deleted, only voided — see
`POST /invoices/{id}/void` below (`void` is a status).

🆕 **Cash invoices are not debt.** An invoice from a cash sale (it carries a `payment_method` — the order named one, or it is an imported invoice of a
customer whose `pay_terms` is `Cash`, which gets the company's cash method; a sale on credit has `payment_method: null`) stays open until it is collected, but it is **never `overdue`**, it is **left out of the customer's debt** (statement `outstanding_total`, the AR aging
report, the dashboards' outstanding / overdue figures) and collecting it **does not touch the customer's credit `balance`**. It is reported separately as *awaiting
collection* (`awaiting_collection: true` while it still owes something; `awaiting_collection_total` on the statement and AR aging, a "Cash awaiting collection" KPI on the sales dashboard). There is no `is_cash` field any more: whether an invoice is a cash sale is whether it has a payment method. The migration gave every invoice that was flagged `is_cash` the company's Cash method.

🆕 **`GET /invoices/{id}`** also lists the invoice's `collections` (`id`, `number`, `amount`, `payment_method`, `reference`, `payment_date`, oldest first), so an invoice and its payments are seen together.

### `GET /api/v1/invoices/{id}/lines`, `/collections`

The invoice's lines (from its sales order, each with its `product`) and the
collections recorded against it, each as its own list. Same access as the
invoice show. Paginated like every list (**10 per page by default**, `?per_page=`, `?page=`, follow `links.next`); `search`, `filter[...]` and `sort_by` work as described in the README.

🆕 Each line also has `returnable_qty` (how many of its units can still be returned — see [Returns from an invoice](#returns-from-an-invoice--new)) and the `batches` / `from_old_batch` described under `GET /sales-orders/{id}/lines`.

There's no `POST /invoices` — they only come from the status-transition
endpoint above (or [import](#post-apiv1invoicesimport--new)).

### `POST /api/v1/invoices/{id}/void` 🆕 NEW

Invoices are never hard-deleted; this is their "delete". Requires `invoices.void`
(+ ownership if Sales Rep).

- sets `status: void` and `balance: 0`;
- posts the **reversing journal entry**: Dr Sales Revenue (4100) + Dr VAT
  Payable (2300) / Cr Accounts Receivable (1200);
- gives the receivable back off the customer's `balance` (for credit invoices, ordered or
  imported; floored at 0). 🆕 A **cash** invoice (one with a payment method) never raised the balance, so voiding it leaves the balance alone.

**422** if the invoice is already void, or if any money was collected against it
(`paid > 0` / collections exist — deal with those first). 🔄 **422** too when the invoice's goods have already left the warehouse
(its order has had stock deducted): voiding alone would leave the stock deducted and the cost of goods sold booked, so such an invoice
is undone by [cancelling its delivery](#post-apiv1deliveriesidcancel--new) instead. Imported invoices (no order) are still voided here.
**200** — the invoice.
Another tenant's invoice is **404**.

### `POST /api/v1/invoices/import` 🆕 NEW

Requires `invoices.import`. Brings in historical / opening invoices. Multipart `file` —
see [Importing from a spreadsheet](./README.md#importing-from-a-spreadsheet--new).
**Rows without an invoice number have no natural key, so re-importing them creates
duplicates**; a row with a `Number` that already exists is skipped (`update_existing` has no effect here).

Columns: `Number`, `Customer`* (exact customer name, must exist), `Customer Code` (used instead of the name when
given), `Issued Date`*, `Due Date`, `Subtotal`*, `Tax Amount`, `Paid`. Per row:

- the invoice is created with `total = subtotal + tax`, `balance = total − paid`
  and status `paid` / `partial` / `overdue` (due date passed and unpaid) /
  `outstanding`;
- it posts the same journal entry a live invoice does — Dr Receivable (1200) /
  Cr Sales Revenue (4100) + VAT Payable (2300) — and, if `Paid > 0`, a receipt
  Dr Cash (1110) / Cr Receivable (1200), so the books stay consistent;
- the customer's `balance` rises by what is still owed.

A Sales Rep can only import invoices for their own customers. `paid` may not
exceed the total.

🆕 An invoice of a customer whose `pay_terms` is `Cash` is imported as a **cash invoice** (it names the company's cash payment method): it is never `overdue`, adds nothing to the customer's credit `balance`, and waits to be collected.

🆕 **The company's *Invoice Data* sheet** has one row per product line (`Invoice Number`, `Date`, `Customer Code`,
`Product Code`, `Units`, `Price`, `Discount %`) and is read as whole documents, keeping the company's own numbers:

- **A sale (`SI-…`)** becomes what selling and delivering it would have left behind, with everything the sheet
  leaves out filled in: a **delivered sales order** (warehouse = *Main Warehouse*, the importer as its rep, `credit`
  or `cash` by the customer's payment terms, due after the customer's `credit_days` (30 when he has none) on credit and the same day for cash) with its
  lines (the product found by `Product Code`, so import products first; unit *Pack*; the discount as a percentage), a
  **delivery** (delivered on the invoice date) and the **invoice**, which keeps the company's number and is
  found for its customer by `Customer Code`; no VAT. Importing the sheet again skips the invoices already there.
  The invoice posts Dr Receivable / Cr Sales Revenue on its date. The stock sold leaves the warehouse's batches,
  earliest expiry first, in the stock ledger on the invoice date, posting Dr Cost of Goods Sold / Cr Inventory at what
  those batches cost. Units that no batch can cover (more sold than was delivered, or a service such as
  delivery) leave no stock, and come back in `warnings`.
- **A return (`RT-…`, negative prices)**: one *Sales Return* per line (product found by `Product Code`), credited at
  what the customer paid (Dr Sales Revenue / Cr Receivable), **put back into the product's latest batch**, and taken
  off the customer's oldest open invoices (their `returned_total` and `balance`; the first one is linked on the
  return). A credit with no open invoice left only lowers the customer's balance, and is reported in `warnings`.
- A document whose lines add up to nothing (everything given free, discount 100%) is recorded like any other sale, as a
  **zero-value order and an invoice of 0** (status `paid`, no receivable, no revenue): the goods did leave the warehouse,
  so they come out of stock and their cost is charged to Cost of Goods Sold. A document with no quantity on any line is
  skipped. The lines of one document must agree on customer and date (**422** otherwise).
- Rows the sheet's formulas leave behind below the last invoice (nothing but a formula) are ignored.

### `GET /api/v1/invoices/import-template` 🆕 NEW

Requires `invoices.import`. Downloads `invoices-import-template.xlsx`.

---

## Deliveries

### `GET /api/v1/deliveries`, `GET /api/v1/deliveries/{id}`

Requires `deliveries.view` (+ ownership if Sales Rep).

### `PUT /api/v1/deliveries/{id}/deliver`

Requires `deliveries.deliver` (+ ownership if Sales Rep). Marks a delivery
delivered directly — for one not already completed by its order's own
status transition to `delivered`.

**Request** (optional body)
```json
{ "invoice_data": "delivery-invoices/01m.../a1b2c3.jpg" }
```

`invoice_data` is the delivered invoice file (e.g. the copy signed by the
customer), uploaded first via `POST /deliveries/invoices`. A new path
replaces the previous file (which is deleted); omit it to keep the current
one. A path not from the upload endpoint is `422`.

```json
{
  "data": {
    "id": "01m...", "so_id": "01m...", "invoice_id": "01m...", "customer_id": "01m...",
    "driver": null, "delivery_date": "2026-09-18", "status": "delivered",
    "delivered_at": "2026-09-18T10:15:00+00:00", "notes": null,
    "invoice_data": "delivery-invoices/01m.../a1b2c3.jpg",
    "invoice_url": ".../api/v1/deliveries/01m.../invoice"
  }
}
```

### `POST /api/v1/deliveries/invoices`

Requires `deliveries.upload-invoice`. **Step 1 of attaching the delivered invoice.**
`multipart/form-data` with a single `invoice` file — `jpg`, `jpeg`, `png` or
`pdf`, max 5 MB.

**201**
```json
{
  "data": {
    "invoice_data": "delivery-invoices/01m.../a1b2c3.jpg",
    "original_name": "signed-invoice.jpg", "mime_type": "image/jpeg", "size": 204811
  }
}
```

### `GET /api/v1/deliveries/{id}/invoice`

Requires `deliveries.view` (+ ownership if Sales Rep). Downloads the delivered
invoice file (`delivery-invoice-{id}.jpg` etc.) — what `invoice_url` points
at. **404** — no file attached, or the delivery belongs to another account.

### `POST /api/v1/deliveries/{id}/cancel` 🆕 NEW

Requires `deliveries.cancel` (Administrator, Warehouse Manager, Accountant — not sales roles). Optional body `{ "reason": "..." }`.
Cancels a delivery whose goods have left the warehouse and undoes the sale in one step:

1. each batch the order took gets its cartons back (read off the stock ledger; a `sale_cancel` movement is written);
2. the cost of goods sold is reversed (Dr Inventory 1300 / Cr Cost of Goods Sold 5100, at the unit cost recorded then);
3. the invoice is voided (revenue and VAT reversed) and the customer's balance comes down;
4. the order becomes `cancelled`, the delivery `cancelled`, and `stock_deducted` is cleared.

**422** — already cancelled; the stock has not left the warehouse; **money was collected** against the invoice (reverse the
collections first); **goods were returned** against it. Another company's delivery is **404**. **200** — the delivery.

---

## Collections

The collection form is **customer → invoice → collect**: pick the customer, list what he still owes with `GET /customers/{id}/open-invoices`, then either
collect one invoice in one call (`POST /invoices/{id}/collect`) or record a payment on it (`POST /collections`).

### `GET /api/v1/collections/payment-methods` 🔄 CHANGED

**The one list of payment methods** — every form that takes or makes a payment (collections, customer payments, sales orders, supplier payments, expenses, payroll) fills its dropdown from here and sends the chosen **`payment_method_id`**. Requires `collections.view`; a signed-in user without it still gets the list, reduced to `id` and `name` (the same pick-list rule as `GET /warehouses`). Paginated (100 per page): only the company's **active** methods, by name.

```json
{
  "data": [
    { "id": "01m...", "name": "Bank Transfer", "kind": "bank_transfer", "active": true, "is_cash": false, "default": false,
      "account": { "id": "01m...", "code": "1120", "name": "Bank" } },
    { "id": "01m...", "name": "Cash", "kind": "cash", "active": true, "is_cash": true, "default": true,
      "account": { "id": "01m...", "code": "1110", "name": "Cash" } }
  ]
}
```

**Every method is tied to a chart account** (`account`): that is where its money goes — a collection debits it, a supplier payment, expense or payroll payment credits it. `kind` is `cash`, `bank_transfer`, `cheque`, `credit_card` or `other`; `default` marks the method used when a call may leave it out (the oldest active `cash` method). Every company starts with **Cash** (1110) and **Bank Transfer, Cheque, Credit Card, Other** (all on Bank 1120); the accounts that had been marked `accepts_payments` became methods of their own, and that flag is gone from the chart of accounts. Methods are managed with `GET/POST /payment-methods`, `GET/PUT/DELETE /payment-methods/{id}` — see [accounting.md](./accounting.md#payment-methods).

🔄 **Replaces** the `method` name (`Cash`, `Bank Transfer`, …) and `account_id` fields that the collection calls used to take: they are no longer read. A `payment_method_id` that is not on this list (another company's, retired, unknown) is **422** on `payment_method_id`.

### `GET /api/v1/customers/{id}/open-invoices` 🆕 NEW

Requires `collections.create` (so the people who record payments need no access to the customer list). The customer's invoices that still owe something
(`outstanding`, `partial`, `overdue`, balance above zero), **oldest due date first**, undated ones last; paginated like every list. A team-scoped user sees only the invoices of
their own orders. Another company's customer is **404**.

### `POST /api/v1/invoices/{id}/collect` 🆕 NEW

Requires `collections.create`. **Collects an invoice without typing the payment out**: with no body it takes the whole remaining balance, by the company's cash method, dated today.

```json
{ "amount": 120, "payment_method_id": "01m...", "reference": "TRX-9", "payment_date": "2026-12-01", "notes": null }
```

Every field is optional: `amount` (a partial payment; default the balance), 🔄 `payment_method_id` (from `GET /collections/payment-methods`; default the `default` method — Cash — and the money goes to that method's account), `reference`, `payment_date`, `notes`. It does exactly what `POST /collections` does (journal entry, invoice `paid` / `balance` / `status`, customer balance for credit invoices).
**201** — the collection. **422** — the invoice is already paid (`This invoice is already fully paid.`) or void (`A void invoice cannot be collected.`), or an `amount` above the balance. Another company's invoice is **404**.

### `POST /api/v1/customers/{id}/collections` 🆕 NEW

Requires `collections.create`. **One payment from a customer**, spread over his open invoices (outstanding, partial, overdue),
**oldest due date first** (invoices with no due date after the dated ones). Each invoice touched gets its own collection, so receipts, the
journal entry and the aging report work as for a single-invoice payment.

```json
{ "amount": 450, "payment_method_id": "01m...", "reference": null, "payment_date": null, "notes": null }
```

🔄 `payment_method_id` (optional, from `GET /collections/payment-methods`; left out, the default method — Cash) is how the customer paid; every collection created books to that method's account. `payment_date` left out is **today** (the day it is entered); send it for a back-dated receipt. **201** — the collections created,
in the order they were paid. **422** — an `amount` larger than what the customer owes (`The amount is more than this customer owes
(600.00).`) and nothing changes; a payment is never kept as credit on account. Another company's customer is **404**.

### `GET /api/v1/collections`

Requires `collections.view` (+ ownership if Sales Rep, via
the invoice's originating order).

### `GET /api/v1/collections/{id}`

Same permissions as the list. Includes the nested `invoice`, `customer` and
`collected_by` user. `403` for a Sales Rep requesting a collection on
another rep's order. **404** — the collection belongs to another account.

### `POST /api/v1/collections/import` 🆕 NEW

Requires `collections.import`. Multipart `file` — see
[Importing from a spreadsheet](./README.md#importing-from-a-spreadsheet--new). Brings in payments received.
Columns: `Date`*, `Customer Code` or `Customer` (name; **422** when two customers share it — give the code), `Amount`*,
`Method` (🔄 the **name of one of the company's payment methods** — `Cash`, `Bank Transfer`, … or one it added; default the cash method; an unknown name is a row error), `Reference`, `Invoices`, `Notes`.
A row is **one payment from one customer**, spread over that customer's open invoices exactly as
`POST /customers/{id}/collections` does — the invoices listed in `Invoices` (numbers separated by spaces or
commas) first, then the others, each oldest first — with one collection per invoice, dated on the payment date
(receipt, journal entry, invoice and customer balance). **A payment can exceed what the customer owes** (or the
customer may owe nothing): the part with no invoice to settle is booked as **customer credit** — a
`customer_credits` record, added to the customer's `credit_balance`, posted Dr the payment method's account / Cr
**Customer Credits (2500)** on the payment date — and listed in `warnings` so it can be looked at. (Something given
instead of money — free goods, a discount — is not money received, so what it cannot settle is only left out, with a
warning.) `Reference` is kept on every collection and credit of the payment; a row whose reference already exists
is skipped.

The company's *Collection cycle* ledger is read as is (Arabic headings): only rows with something in *المحصل*
(collected) are payments; the customer is found by name, told apart by *نوع العميل* (credit `آجل` / cash `نقدي`)
when two share a name; *بيان* (statement) gives the method — `insta…`/bank = Bank Transfer, `voda…` = Other,
`cheque` = Cheque, nothing or `cash` = Cash (each looked up among the company's payment methods). A statement about a **return** (`مرتجع`) is skipped (the invoice
sheet's return documents already carry that credit); one about **something given instead of money** (free goods,
bonus, discount, commission) settles the invoice with no payment method, debited to Sales Revenue instead of Cash or
Bank. The journal entry of any collection is now dated on its `payment_date` (it used to be dated when it was typed
in), and an invoice's balance after a payment keeps what returns already took off it.

### `GET /api/v1/collections/import-template` 🆕 NEW

Requires `collections.import`. Downloads `collections-import-template.xlsx`.

### `POST /api/v1/collections`

Requires `collections.create`. Records a payment against an
invoice.

**Request**
```json
{ "invoice_id": "01m...", "amount": 300, "payment_method_id": "01m...", "reference": null, "payment_date": "2026-09-18", "notes": null }
```
🔄 `payment_method_id` is optional (a method from `GET /collections/payment-methods`; left out, the default method — Cash); it replaces `method` and `account_id`. 🆕 `customer_id` is optional: when sent, the invoice must be one of that customer's (**422** on `invoice_id` otherwise) — the collection form sends both. `search` on `GET /collections` also matches the invoice number.

On success: the invoice's `paid`/`balance`/`status` update, the customer's
AR `balance` decreases by `amount` (floored at 0 — never goes negative even
if it's already less than the payment for some other reason; 🆕 **not** for a cash invoice, which never added to it), and a
balanced journal entry posts: Dr the payment method's account (Cash 1110 for Cash, Bank 1120 for Bank Transfer, …); Cr Accounts Receivable (1200). 🔄 The collection (and `GET /collections`, `/collections/{id}`) carries `payment_method: { id, name, kind }` and `account: { id, code, name }`.

**201** — the created collection.
**422** — `amount` ≤ 0, `amount` exceeds the invoice's remaining balance,
or the invoice is already `paid`.

### Finance confirms what a sales rep collects 🆕 NEW

What a sales rep collects is only a **request** until finance says it received the money. Every collection (and every collection resource) carries
`status`: `pending` (waiting for finance), `confirmed`, or `rejected`, with `confirmed_by` / `confirmed_at`, `rejected_by` / `rejected_at` and
`rejection_reason`.

- A collection taken by someone who **cannot confirm collections** (a Sales Rep, a Sales Manager) is `pending`. The invoice's `paid` / `balance` /
  `status` and the customer's balance move at once, as for any collection, but the money is posted to **Collections Held by Sales Reps (1130)**
  instead of cash or bank (Dr 1130, Cr Accounts Receivable 1200) — it is the rep's balance until finance has it.
- A collection taken by someone who **can** confirm (Accountant, Owner, Administrator), by an import, or one that brings in no money (a discount)
  is `confirmed` straight away and posts to the payment method's account as before.
- Everyone with `collections.confirm` is notified (`collection.pending`) when a collection is waiting; the rep is told (`collection.confirmed` /
  `collection.rejected`) what finance decided.

### `POST /api/v1/collections/{id}/confirm`

Requires `collections.confirm` (Accountant, Owner, Administrator). Finance has the money: it moves from 1130 to the payment method's account
(Dr that account, Cr 1130) and the collection becomes `confirmed`. **200** — the collection. **422** — it is not `pending`.

### `POST /api/v1/collections/{id}/reject`

Requires `collections.reject`. Body: `{ "reason": "The rep never handed it in" }` (**required**). Finance did not receive the money: the collection is
undone — the invoice is open for that amount again (`paid` / `balance` / `status`), the customer owes it again (not for a cash invoice), the books get
the opposite entry (Dr 1200, Cr 1130) — and kept as `rejected` with the reason. A rejected collection no longer counts anywhere (statement, dashboards)
and no longer stops its invoice or delivery from being voided or cancelled. **200** — the collection. **422** — it is not `pending`, or no `reason`.

### `GET /api/v1/collections/held`

Requires `collections.view`. What is still waiting for finance, per rep: `{ "data": [{ "collected_by": {user}, "collections_count": 2, "total": "500.00" }], "total": "500.00" }`.
A rep sees their own (and their team's); finance sees everyone's. List the collections themselves with `GET /collections?filter[status]=pending`.

---

## Returns

`Purchasing` role can use this endpoint too (no `sales.*` needed) — a
Purchase Return is squarely their job. Creating needs `returns.create`, listing
`returns.view` — both held by the sales roles and by `Purchasing`.

### `GET /api/v1/returns`

### `GET /api/v1/returns/{id}`

Requires `returns.view`. Includes the nested `invoice`,
`customer`, `supplier`, `product` and `warehouse`. **404** — the return belongs to another account.

### `POST /api/v1/returns`

🔄 **Posts to the ledger.** `amount` is the credit-note value, net of tax.

- **Customer returns** (Sales Return / Damaged / Expired Return / Wrong Item): **Dr Sales Revenue (4100) / Cr Accounts Receivable (1200)** for `amount`, and the customer's `balance` drops by `amount` (floored at zero). If `restocked` is true and the goods go back into stock, also **Dr Inventory (1300) / Cr Cost of Goods Sold (5100)** for what that stock cost, reversing the cost charged at delivery.
- **Purchase Return**: **Dr Accounts Payable (2100) / Cr Inventory (1300)** for `amount`, and what is owed the supplier drops by `amount`.
- 🔄 **With an `invoice_id`, the return is applied to that invoice** (a Purchase Return never has one): `returned_total` rises by the credit and its `balance` falls by what the customer still owed. Without one, the credit applies to the customer's balance only and no invoice is touched.
- 🆕 **Only what is owed comes off receivables.** If the customer had already paid (all or part of) the invoice, the credit beyond what was still owed is **customer credit**, not a negative receivable: **Cr Customer Credits (2500)** instead of Cr 1200 for that part, a row in the customer's credits (`method: "Other"`, `reference` = the return number) and `customer.credit_balance` rises by it, so the statement shows it as a credit. A credit sale returned in full before anything was paid becomes `returned`, not `paid`.
- 🆕 **A return cannot credit more than its invoice billed** (everything already returned counts): **422** `amount` — `…more than the {left} that is left…`. An invoice with nothing left to credit (free goods, say) takes goods back only with `amount: 0`.

Stock rules are unchanged: only a Purchase Return, or a restocked customer return, moves stock. 🔄 A Purchase Return cannot send back cartons that a manufacturing order has reserved (**422** with the free quantity).

**Request**
```json
{
  "invoice_id": null, "customer_id": null, "supplier_id": null,
  "product_id": "01m...", "warehouse_id": "01m...", "batch_no": "PRD-00001-B1",
  "type": "Sales Return", "qty": 3, "unit": "Carton", "amount": 60,
  "restocked": true, "reason": null, "return_date": "2026-09-20"
}
```
`type`: `Sales Return`, `Damaged`, `Expired Return`, `Wrong Item`, or
`Purchase Return`.

**Stock movement rule** — this is the one place the two return directions
genuinely differ, so read it carefully:
- **`Purchase Return`** (stock leaving, back to the supplier): **always**
  deducts `qty` from the matching batch, regardless of `restocked`.
  `supplier_id`, `product_id`, `warehouse_id`, and `batch_no` are all
  required for this type.
- **The other four types** (customer-facing): stock only moves when
  `restocked: true`, and it *adds* `qty` back to the matching batch.
  `restocked: false` (or omitted) means the returned goods were written
  off — no stock movement, no batch needed.
- A `Pack`-unit `qty` rounds up to whole cartons for the batch update,
  same rule as everywhere else (`ceil(qty / product.carton_qty)`).
- **The batch is never fabricated.** Unlike GRN, `returns` has no expiry
  field — if `product_id`/`warehouse_id`/`batch_no` point at a batch that
  doesn't exist, the request fails rather than guessing an expiry.

**201** — the created return, `status: "completed"`.

> 🔄 A return now also has a `number` (`RET-000123`), a `tax_amount` (the VAT credited back; `0` unless it was made from an invoice)
> and an `so_line_id` (the invoice line it was made against, if any).
**422** — the required fields for the type's stock movement are missing,
the source batch doesn't have enough stock (Purchase Return), or no
matching batch exists to restock into.
**403** — e.g. `Customer Service`, which lacks `returns.create`.

---

## Returns from an invoice 🆕 NEW

Pick the invoice, tick its lines and say how many come back; everything else is worked out from the invoice.

### `POST /api/v1/invoices/{id}/returns`

Requires `returns.create`.

```json
{
  "type": "Sales Return", "restocked": true, "reason": "Wrong pack", "return_date": null,
  "lines": [ { "line_id": "01m...", "qty": 1, "batch_no": null } ]
}
```

`type`: `Sales Return`, `Damaged`, `Expired Return` or `Wrong Item`. `lines[].line_id` is the id of one of the invoice's lines
(`GET /invoices/{id}/lines`) and `qty` counts that line's own unit. One return record is made per line.

🆕 **Return everything.** Send `"return_all": true` **instead of `lines`** (**422** if both are sent) to return whatever is still returnable on every line — each line's
billed quantity less what was already returned — with the same `type`, `restocked`, `reason` and `return_date`. Free-gift lines are skipped. **422** `invoice` (`Nothing is left to return on this invoice.`) once everything is back.
Each line of `GET /invoices/{id}/lines` carries `returnable_qty`, so a form can pre-fill the quantities and show what is left.

- **The credit** is what the customer paid for those units: line price after the line discount, less the line's share of the invoice
  discount (`amount`, net of tax), plus the VAT charged on them (`tax_amount`). Posted Dr Sales Revenue + Dr VAT Payable / Cr Receivable.
- **Limits:** no more than the line's billed quantity minus what was already returned (**422** `lines.N.qty`, "Only 1 of this line can
  still be returned."); a line from another invoice (**422** `lines.N.line_id`); a free-gift line cannot be returned; a void or imported invoice
  has nothing to return against (**422** `invoice`).
- **The invoice is updated:** `returned_total` rises by the credit and `balance` falls by what the customer still owed (status becomes `paid` when nothing is
  left owed — or `returned` when nothing was ever paid and the whole invoice came back), so AR aging and the customer balance agree. The customer's balance drops by the same amount.
- 🆕 **Goods returned after the customer paid** (all or part of the invoice) are **customer credit**: the part of the credit that is beyond what was still owed is booked
  Cr Customer Credits (2500) instead of Cr Receivable, recorded as a customer credit (no `payment_method` — it was never a payment —, `reference` = the return number) and added to the customer's
  `credit_balance`; it shows on the customer statement as a credit row. Applying that credit to a later invoice, or refunding it, is not built yet.
- **Stock:** with `restocked: true` the goods go back into the batch the order took them from (the first one, unless the line names a
  `batch_no`), with the cost reversed. With `false` (damaged, expired) nothing moves.

**201** — the return records. `GET /api/v1/invoices/{id}/returns` (`returns.view`) lists an invoice's returns, paginated like every list.

## `GET /api/v1/reports/ar-aging`

Requires `ar-aging.view`. Every customer with an
outstanding/partial/overdue invoice balance, bucketed by days overdue
(`current`, `days_1_30`, `days_31_60`, `days_61_90`, `days_90_plus`) —
`current` covers not-yet-due and undated invoices. 🆕 **Cash invoices are left out** (they are money to collect, not debt); their total is reported as `awaiting_collection_total`.

```json
{
  "data": {
    "as_of": "2026-09-20",
    "customers": [
      {
        "customer_id": "01m...", "customer_name": "Nile Valley Veterinary Clinic",
        "current": "741.00", "days_1_30": "0.00", "days_31_60": "0.00",
        "days_61_90": "0.00", "days_90_plus": "0.00", "total": "741.00"
      }
    ],
    "grand_total": "741.00",
    "awaiting_collection_total": "0.00"
  }
}
```

## `GET /api/v1/customers/{id}/statement` 🆕 NEW

Requires `customer-statement.view` (Sales Manager, Sales Rep, Accountant, Owner, Auditor) and access to the customer — a team-scoped user
gets **403** for another rep's customer; another company's customer is **404**. Everything that happened on one customer's account between
two dates, with the totals.

`?from=2026-11-01&to=2026-11-30` — both required, `YYYY-MM-DD`, both days included, `to` not before `from` (**422** otherwise).

```json
{
  "data": {
    "customer": { "id": "01m...", "code": "C-0007", "name": "Nile Valley Veterinary Clinic", "credit_balance": "75.00" },
    "from": "2026-11-01",
    "to": "2026-11-30",
    "summary": {
      "invoices_count": 2,
      "invoiced_total": "1600.00",
      "paid_total": "400.00",
      "returned_total": "100.00",
      "remaining_total": "1100.00",
      "outstanding_total": "1400.00"
    },
    "transactions": [
      { "type": "invoice", "id": "01m...", "number": "INV-000123", "date": "2026-11-05", "debit": "1000.00", "credit": "0.00",
        "invoice_id": "01m...", "invoice_number": "INV-000123", "status": "partial", "payment_method": null, "reference": null, "return_type": null },
      { "type": "collection", "id": "01m...", "number": "COL-000045", "date": "2026-11-12", "debit": "0.00", "credit": "400.00",
        "invoice_id": "01m...", "invoice_number": "INV-000123", "status": null, "payment_method": { "id": "01m...", "name": "Bank Transfer", "kind": "bank_transfer" }, "reference": "TRX-1", "return_type": null }
    ]
  }
}
```

**`transactions`** — every entry dated inside the range, oldest first (on one day: the invoice, then returns, then payments, then credit), not paginated.

| `type` | What it is | Dated by | Column |
|---|---|---|---|
| `invoice` | an invoice issued (void invoices are left out) | `issued_date` | `debit` = the invoice total |
| `collection` | a payment against an invoice | `payment_date` | `credit` = the amount; `payment_method`, `reference`, and the invoice it paid |
| `return` | goods the customer sent back (`return_type` says which kind) | `return_date` | `credit` = the credit note **including VAT** |
| `credit` | money received that settles no invoice (an overpayment, an advance) | `payment_date` | `credit` = the amount; `payment_method` (none for a credit from goods returned), `reference` |

A collection or a return is listed when **it** falls in the range, whichever invoice it belongs to — paying an old invoice this month shows up this month.

**`summary`**:

- `invoices_count` — how many invoices were issued **in the range** (void ones excluded).
- `invoiced_total` — what those invoices add up to.
- `paid_total` — **the money he paid during the range**: the sum of the `collection` rows in `transactions`, even when a payment was for an older invoice. Money that settles no invoice (`credit` rows) is not included.
- `returned_total` — what has been credited back so far against the invoices issued in the range.
- `remaining_total` — what is still unpaid now on the invoices issued in the range.
- `outstanding_total` — the customer's **whole debt right now**: the unpaid balance of every outstanding / partial / overdue **credit** invoice, of any date. This is "how much more he has to pay". 🆕 Cash invoices are not in it.
- 🆕 `awaiting_collection_total` — the unpaid balance of his **cash** invoices: money still to be picked up, not debt.

`customer.credit_balance` is money he has paid that settles no invoice yet (the `credit` rows); it is not netted off `outstanding_total`.

A team-scoped user (a Sales Rep by default) gets, like everywhere else, only the invoices and collections of **their own orders** (and the returns made against
them) — so their totals can be lower than the customer's real figures. Imported invoices have no sales order and are therefore visible only to users who see the whole company.
