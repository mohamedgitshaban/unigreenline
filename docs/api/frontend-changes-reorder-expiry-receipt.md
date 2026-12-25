# Front-end changes: reorder list, expiry filters, warehouse confirms a purchase receipt

Three pieces of work, all **additive** — nothing existing breaks and no endpoint was removed or renamed.
Field-by-field detail is in [purchasing.md](./purchasing.md), [analytics.md](./analytics.md) and [inventory.md](./inventory.md); this page is the to-do list.

Legend: **MUST** = the screen is wrong or breaks without it · **SHOULD** = needed to deliver the request · **COULD** = nice to have.

---

## 0. Before you start

| | |
|---|---|
| Backend deploy | No migrations, nothing to run. |
| New permissions | `reorder-suggestions.view`, `reorder-suggestions.export`. |
| Changed permission | `purchase-orders.receive` is now also held by **Warehouse Manager** and **Warehouse Employee**. This is set in the role seeder, so an **existing database needs an administrator to add it to those two roles** (roles screen / `PUT /roles/{id}`) — until then they get 403 and your Confirm button must stay hidden. |
| How to gate screens | Read the user's permission names from `GET /auth/me` → `permissions` and show a menu item or button only when the permission is there. Never gate on the role name. |

---

## 1. "Products to buy" list (reorder suggestions)

**Why:** the buyer needs to see what to purchase again without counting stock by hand.

**Who sees it:** `reorder-suggestions.view` — Purchasing, Owner, Auditor, Administrator. The Excel/CSV download needs `reorder-suggestions.export` as well — Owner, Auditor, Administrator (**not** Purchasing by default).

### API
`GET /api/v1/reorder-suggestions` — paginated (`?per_page=`, 15 by default; `data` + `links` + `meta` like every list).

```json
{ "data": [ {
  "product": { "id": "01m…", "name": "Ivermectin", "sku": "IVM-1", "brand": "Nile Pharma" },
  "supplier": { "id": "01m…", "name": "Nile Pharma" },
  "lead_time_days": 14,
  "min_stock_cartons": 20,
  "on_hand_cartons": 7,
  "on_order_cartons": 6,
  "suggested_cartons": 7,
  "covered_by_open_orders": false
} ], "links": {}, "meta": { "current_page": 1, "per_page": 15, "total": 1 } }
```

- A product is listed when its **usable stock is below `min_stock_cartons`**. Usable stock leaves out free-gift batches and batches already past their expiry date.
- `on_order_cartons` = cartons on purchase orders not yet received (`draft`, `sent`, `pending`, `pending_pricing`).
- `suggested_cartons` = `min_stock_cartons − on_hand_cartons − on_order_cartons`, never below `0`. **Show it as given; do not recompute it.**
- `covered_by_open_orders: true` means stock + open orders already reach the minimum (`suggested_cartons` is `0`). The row stays in the list on purpose.
- Sorted biggest gap first. `supplier` and `lead_time_days` can be `null`.
- Filters: `?warehouse_id=` (count one warehouse's stock and orders only), `?search=` (name, SKU, brand), `?filter[supplier_id]=`. `?export=csv|xlsx` downloads the same filtered list.
- Errors: **403** without the permission · **422** for a `warehouse_id` that is not the company's.

### Front-end to do
- **MUST** New page + menu item "Products to buy", shown only with `reorder-suggestions.view`.
- **MUST** Columns: product (name + SKU), supplier, lead time, on hand, minimum, on order, **suggested**. All quantities are **cartons** — say so in the header.
- **MUST** Rows with `covered_by_open_orders: true`: show a neutral "On its way" badge and grey out `suggested_cartons` (it is `0`), not a warning colour.
- **SHOULD** Filters: warehouse dropdown (the existing `GET /warehouses` lookup), supplier dropdown, search box; changing one resets to page 1.
- **SHOULD** Download button only with `reorder-suggestions.export`.
- **SHOULD** A short info tooltip on "On hand": *expired batches and free gifts are not counted*, so it can differ from the stock screens.
- **COULD** A "Create purchase order" action per row that opens the existing create-PO form with the product, `suggested_cartons` and supplier pre-filled. No new API: use `POST /purchase-orders` ([purchasing.md](./purchasing.md)); a buyer sends no costs, so the order waits in `pending_pricing`.

**Example:** minimum 20, on hand 7 (5 + 2 in two warehouses), 6 on a sent order → suggested `20 − 7 − 6 = 7`. With 15 on order instead, suggested is `0` and the row is marked "On its way".

> The "below minimum" numbers you already show elsewhere (the dashboard card, `GET /warehouses/{id}/products?below_minimum=1`) also count expired batches and free gifts as stock, so they can be lower than this list. Neither is wrong; this list counts only what can be sold.

---

## 2. Expiry page: near expiry and expired batches

**Why:** see which batches are close to their date, or past it, before they are wasted.

**Who sees it:** `expiry-analytics.view` (export: `expiry-analytics.export`) — **Administrator, Owner, Auditor only.** Purchasing and the warehouse roles do **not** have it, so hide the menu item without the permission. Warehouse staff keep using their own warehouse's batches list (see the last bullet).

### API
`GET /api/v1/analytics/expiry` — the endpoint already existed; with no parameters it answers **exactly as before**. New query parameters:

| Parameter | Meaning |
|---|---|
| `status=expiring` | batches expiring from **today** up to `days` days ahead (expired ones are left out) |
| `status=expired` | batches already past their date that still hold stock |
| `status=all` | every batch in stock — the default |
| `days=` | how far ahead `expiring` looks: `1`–`730`, **90** by default |
| `warehouse_id=` | one warehouse only |

Each row (paginated, `?per_page=`, soonest expiry first):

```json
{ "batch_id": "01m…", "product": { "id": "01m…", "name": "…", "sku": "…" }, "warehouse": { "id": "01m…", "name": "…" },
  "batch_no": "B-2041", "exp_date": "2027-01-10", "qty_cartons": 5, "days_left": 17 }
```

`product` and `warehouse` are the full product/warehouse objects. `days_left` is signed: `17` = in 17 days, `0` = today, `-1` = expired yesterday. Errors: **422** for an unknown `status`, `days` outside 1–730, or another company's `warehouse_id`.

### Front-end to do
- **MUST** New page + menu item, shown only with `expiry-analytics.view`.
- **MUST** Tabs **Expiring soon** (`status=expiring`) · **Expired** (`status=expired`) · **All**. Show the window next to the first tab ("within 90 days").
- **SHOULD** A window selector (30 / 60 / 90 / 180 days) that sends `days`; warehouse dropdown that sends `warehouse_id`.
- **SHOULD** Colour by `days_left`: `< 0` red, `0–30` amber, more than that neutral. Show a negative `days_left` as "expired N days ago".
- **SHOULD** Say in the UI that the dashboard's "expiring" card counts **30 days**, while this page starts at **90** — otherwise the two numbers look inconsistent.
- **COULD** For a warehouse user (no `expiry-analytics.view`) a small "Expiry" tab inside the warehouse screen using the existing `GET /warehouses/{id}/batches?alert=expiring|expired` (fixed 30-day window). Not changed by this work.

---

## 3. The warehouse confirms that a purchase order arrived

**Why:** when goods arrive, the warehouse itself — not Purchasing — confirms it and enters the batch and expiry date from the boxes (like the warehouse already confirms a sales order is ready).

**Who:** anyone with `purchase-orders.receive`. Purchasing/Owner/Administrator confirm **any** warehouse's order, as before. A **Warehouse Manager / Employee** confirms only orders addressed to a warehouse they manage or are assigned to.

### The flow
1. **List** — `GET /warehouses/{id}/incoming` (needs `warehouses.incoming`, which the warehouse roles have). 🆕 each line now carries `line_id`:
   ```json
   { "data": [ { "id": "01k…", "status": "sent", "order_date": "2026-12-20", "expected_date": "2026-12-27", "notes": null,
       "supplier": { "id": "01k…", "name": "Pharma Wholesale" }, "total_cartons": 25,
       "lines": [ { "line_id": "01k…", "product": { "id": "01k…", "name": "Ivermectin", "sku": "IVM-1" }, "qty_cartons": 25 } ] } ] }
   ```
   There are no prices or costs here and **no `po_number`** — identify an order by supplier + dates (+ its `id`).
2. **Confirm screen** — one block per line: batch number, expiry date, optional production date.
3. **Send** — `POST /api/v1/purchase-orders/{id}/receive`:
   ```json
   { "receipts": [ { "line_id": "01k…", "batch_no": "B-2041", "exp_date": "2027-12-31", "mfg_date": "2026-06-01" } ] }
   ```
   `rcv_date` is optional; `free_gifts[]` (bonus stock) is optional — see [purchasing.md](./purchasing.md).
4. **Answer** — for a warehouse user (no `purchase-orders.view`) it is **short and without money**:
   ```json
   { "data": { "id": "01k…", "po_number": null, "status": "received", "stock_added": true, "received_date": "2026-12-25", "warehouse": { "id": "01k…", "name": "Main" } } }
   ```
   For Purchasing/Owner/Administrator it is the full purchase order, as before. **Do not read `total`, `supplier` or `supplier_invoice` for a warehouse user — they are not there.**
5. Remove the order from the incoming list (it is now `received` and the default list hides it) and show a success message.

### Rules the screen must follow
- **All or nothing.** Every line of the order must be in `receipts` — there is no partial receipt. If the supplier delivered less than ordered, the warehouse cannot confirm; tell them to ask Purchasing to correct the order's quantities first.
- **Batch number is always required in the form.** A line ordered without a batch needs one typed here; the list does not tell you which lines have one, so ask for it on every line. What is typed wins.
- **Expiry date is required per line** and is never defaulted.
- **Orders in `pending_pricing`** are listed but cannot be confirmed yet (**422**) — disable the button and show "Waiting for pricing".
- The supplier-invoice upload (`POST /purchase-orders/invoices`, `invoice_data`) needs `purchase-orders.upload-invoice`, which the warehouse roles do not have — **hide the invoice section** without it.

### Errors
| Status | When | What to do |
|---|---|---|
| 403 | order addressed to another warehouse, or no `purchase-orders.receive` | "You can only confirm your own warehouse's orders" |
| 404 | order of another company | treat as not found |
| 422 | `pending_pricing`, already received, a line missing from `receipts`, or a field is invalid | show `message`; for field errors show `errors["receipts.0.exp_date"]` etc. under the matching input |

### Front-end to do
- **MUST** "Confirm received" button on each incoming order, shown only when the user has `purchase-orders.receive` **and** the order `status` is `draft`, `sent` or `pending`.
- **MUST** Confirm form as above (one block per `line_id`; batch + expiry required) and the error handling in the table.
- **MUST** Do not display or depend on any price, total or supplier balance in this flow for warehouse roles.
- **SHOULD** After success, refresh the incoming list and the warehouse overview cards (`open_purchase_orders`, `cartons_expected`).
- **SHOULD** Disable the submit button while the request is in flight: a second call is refused with 422 ("already been received"), which should read as success, not failure, after a double click.

---

## 4. Permission checklist for the menu

| Screen / button | Needs | Roles that have it by default |
|---|---|---|
| Products to buy | `reorder-suggestions.view` | Purchasing, Owner, Auditor, Administrator |
| Products to buy — download | `reorder-suggestions.export` | Owner, Auditor, Administrator |
| Expiry page | `expiry-analytics.view` | Owner, Auditor, Administrator |
| Expiry page — download | `expiry-analytics.export` | Owner, Auditor, Administrator |
| Incoming orders (warehouse) | `warehouses.incoming` | Warehouse Manager/Employee, Owner, Auditor, Administrator |
| Confirm received | `purchase-orders.receive` | Purchasing, Owner, Administrator, 🆕 Warehouse Manager, 🆕 Warehouse Employee |
| Supplier-invoice upload on the confirm form | `purchase-orders.upload-invoice` | Purchasing, Owner, Administrator |

The full matrix is generated in [permissions.md](./permissions.md).
