# Inventory

All endpoints below require `Authorization: Bearer <token>` and are paginated
list-side with `?page=&per_page=` (default 15/page) where noted.

**Warehouse scoping**: unless a user holds the `Owner` or `Auditor` role, they
only see warehouses they're assigned to (`user_warehouses`). `GET /warehouses`
silently filters to what they can see; `GET/PUT /warehouses/{id}` returns
`403` for a warehouse they're not assigned to. `Administrator` bypasses every
check.

> 🆕 / 🔄 flags: **🆕 NEW** = a new endpoint or section, **🔄 CHANGED** = an
> existing endpoint that now accepts or returns more. Added in this update:
> packaging **units**, **minimum selling price**, **cost visible to
> Administrators only**, **free-gift stock**, product **availability by
> warehouse**, **import**, and **delete** for warehouses, products and categories.

---

## Units & product packaging 🆕 NEW

Every product is stored by the **carton** and knows its packaging ladder: the
units it is sold or bought in and how they nest. Example — product X where a
*package* holds 10 *packets* and a *carton* holds 3 *packages*:

| Unit | Holds | Base units (packets) |
|---|---|---|
| Packet | — (smallest) | 1 |
| Package | 10 Packets | 10 |
| Carton | 3 Packages | **30** (= the product's `carton_qty`) |

30 packets of stock = **1 carton**. Anywhere a quantity is entered in a unit
(purchase-order lines, sales-order lines, free gifts), the server converts it
through this ladder; stock is always held in whole cartons. Unit **names** are
admin-managed (below); what they mean is set **per product** with `units`.

`UnitSeeder` adds Packet, Package and Carton for every tenant (idempotent).
🔄 **A product's packaging is only its `units`.** The product no longer has
`pack_unit` or `carton_qty` columns: its pack unit is the **first (smallest)**
unit and its `carton_qty` the `base_qty` of the **last (largest)** one. Both are
still returned on every product response, read-only, worked out from `units`.
The migration gave every product that had no units a ladder from the old
columns (its pack unit, then a *Carton* unit holding `carton_qty` of it when
that was above 1).

### `GET /api/v1/units` 🆕 NEW

Requires `units.view`, . Paginated (50 per
page); `search` matches `name`. Without `units.view` it still answers, but with only
`id` and `name` per unit (the same pick-list rule as `GET /warehouses`).

```json
{ "data": [ { "id": "01m...", "name": "Packet", "active": true } ] }
```

### `GET /api/v1/units/{id}` 🆕 NEW

Same permissions. **404** for another tenant's unit.

### `POST /api/v1/units` 🆕 NEW

Requires `units.create`. `{ "name": "Pallet", "active": true }` — `name` unique
per tenant (**422** otherwise). **201**.

### `PUT /api/v1/units/{id}` 🆕 NEW

Requires `units.update`. Rename or set `active: false`.

### `DELETE /api/v1/units/{id}` 🆕 NEW

Requires `units.delete`. **204**. **409** while any product is packaged in
the unit — deactivate it instead.

### The `units` field on products 🔄 CHANGED

`POST/PUT /products` accept a `units` array, **largest unit first**; every
smaller unit says how many of it the unit above holds (here a carton holds 3
packages and a package holds 10 packets):

```json
"units": [
  { "unit_id": "01m...carton" },
  { "unit_id": "01m...package", "contains": 3 },
  { "unit_id": "01m...packet",  "contains": 10 }
]
```

- the first (largest) entry must have no `contains`; every other entry needs
  `contains` ≥ 2 (**422** on `units.N.contains`); unit ids must be distinct and in
  your tenant; 1–6 levels;
- 🔄 `units` is **required on create** (at least one entry). `pack_unit` and
  `carton_qty` are no longer accepted — anything sent for them is ignored. The
  pack unit is the last (smallest) unit and `carton_qty` is **derived** (here 3 × 10 = 30);
- on update, `units` **replaces the whole ladder** and re-derives `carton_qty`.
- 🆕 **a product with one unit is a single-unit product** (`units: [{ "unit_id": "..." }]`, `carton_qty` 1); with more than one it is multi-unit. Either can be changed into the other with `PUT`.
- 🆕 **changing the units re-counts the stock already on the shelf.** The packs on hand never change, only how they split into cartons and loose packs: a single-unit product with 100 packets in stock that gains a *Carton = 30 packets* unit now holds **3 cartons + 10 loose packets**, and a batch's `cost_per_carton` follows the carton's new size (the stock's value stays the same). Each batch gets one `unit_change` movement in the stock ledger. Adding a unit *between* existing ones (carton size unchanged) leaves stock alone. While the product has **reserved stock** or a **purchase order that has not been received** the carton size cannot change (**422** on `units`) — finish or cancel those first.

### `GET /api/v1/products/{id}/units` 🆕 NEW

Requires `products.view`. Every unit the product can be bought, stocked and sold in, **largest first** — the same order `units` is sent in; each smaller unit's `contains` is how many of it the unit above holds (**404** for another company's product). One entry means a single-unit product. A product that has no ladder yet lists its pack unit as its only unit.

```json
{
  "data": [
    { "unit_id": "01m...", "name": "Carton",  "contains": null, "base_qty": 30, "is_base_unit": false, "is_stock_unit": true,  "selling_price": "150.00" },
    { "unit_id": "01m...", "name": "Package", "contains": 3,    "base_qty": 10, "is_base_unit": false, "is_stock_unit": false, "selling_price": "50.00" },
    { "unit_id": "01m...", "name": "Packet",  "contains": 10,   "base_qty": 1,  "is_base_unit": true,  "is_stock_unit": false, "selling_price": "5.00" }
  ],
  "meta": { "multi_unit": true, "carton_qty": 30 }
}
```

Use a `unit_id` from this list on purchase-order and sales-order lines.

Product responses include (on show / index / store / update):

```json
"units": [
  { "unit_id": "01m...", "name": "Carton",  "contains": null, "base_qty": 30 },
  { "unit_id": "01m...", "name": "Package", "contains": 3,    "base_qty": 10 },
  { "unit_id": "01m...", "name": "Packet",  "contains": 10,   "base_qty": 1 }
]
```

---

## Warehouses for the people who run them 🆕 NEW

**Who sees a warehouse.** A user sees the warehouses they are *assigned* to (`user_warehouses`), the ones they *manage*
(`manager_id`), and — so a manager sees everything their people see — those of **everyone who reports to them**. Administrator, Owner and
Auditor see every warehouse of the company. Everything that filters by warehouse (batches, transfers, receipts, write-offs, the lenses below) uses this one rule.

**How to give a warehouse to its manager.** Three equivalent ways:

1. `PUT /api/v1/warehouses/{id}/users` (below) — set the people and the manager in one call.
2. Set `manager_id` when creating (`POST /warehouses`) or editing (`PUT /warehouses/{id}`) the warehouse — the manager is attached automatically.
3. Send `warehouse_ids` when creating or editing the *user* ([admin.md](./admin.md#post-apiv1users)).

### `GET /api/v1/warehouses/{id}/users` 🆕 NEW

Requires `warehouses.view` (and to see the warehouse). Who works there:

```json
{ "data": { "warehouse": { "id": "01k…", "name": "Main Depot" }, "manager_id": "01k…",
  "users": [ { "id": "01k…", "name": "Omar", "email": "omar@…", "role": "Warehouse Manager", "status": "active", "is_manager": true } ] } }
```

### `PUT /api/v1/warehouses/{id}/users` 🆕 NEW

Requires `warehouses.assign-users` (+ access to the warehouse). **Replaces** the people of the warehouse:

```json
{ "user_ids": ["01k…", "01k…"], "manager_id": "01k…" }
```

`user_ids` must be present (an empty list is fine); every id must belong to the company (**422** otherwise). `manager_id` is optional: send an id to name the manager, `null` to remove them, leave it out to keep the current one. The manager always works there too, so they stay in the list. Audit-logged; the new and the old manager are notified. Returns the same body as `GET …/users`.

### `GET /api/v1/warehouses/{id}/overview` 🆕 NEW

Requires `warehouses.overview`. Everything a warehouse manager looks at first:

```json
{ "data": {
  "warehouse": { "id": "01k…", "name": "Main Depot", "city": "Cairo", "status": "active", "manager_id": "01k…", "manager_name": "Omar" },
  "stock": { "products": 42, "batches": 77, "cartons": 3100, "reserved_cartons": 120, "available_cartons": 2980, "value": null },
  "alerts": { "low_stock_products": 3, "expired_batches": 1, "expiring_within_30_days": 5 },
  "incoming": { "open_purchase_orders": 2, "cartons_expected": 450 },
  "outgoing": { "open_sales_orders": 6, "to_prepare": 4, "to_deliver": 2 },
  "last_7_days": { "received_cartons": 300, "issued_cartons": 180 },
  "recent_movements": [ … the last 10 ledger lines … ] } }
```

`stock.value` is shown to the Administrator only (the same rule as batch costs); `null` for everyone else.

### `GET /api/v1/warehouses/{id}/incoming` 🆕 NEW

Requires `warehouses.incoming`. The **purchase orders on their way to this warehouse**, soonest expected first — so the warehouse knows what to expect before it arrives, and without seeing prices:

```json
{ "data": [ { "id": "01k…", "status": "sent", "order_date": "2026-10-18", "expected_date": "2026-10-24", "received_date": null, "notes": null,
  "supplier": { "id": "01k…", "name": "Pharma Wholesale" }, "total_cartons": 25,
  "lines": [ { "line_id": "01k…", "product": { "id": "01k…", "name": "Ivermectin", "sku": "IVM-1" }, "qty_cartons": 25 } ] } ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1 } }
```

By default every order not yet received or cancelled (`draft`, `sent`, `pending`, `pending_pricing`); `?status=received` (or a comma list) shows others, `?purchase_order_id=` one order, `?search=` the supplier name. Receiving the order itself is still `POST /purchase-orders/{id}/receive`; 🔄 the warehouse's own manager and employees hold `purchase-orders.receive` for it, so the warehouse **confirms the arrival** from this list: each line's `line_id` is the `receipts[].line_id` of that call (with the batch number and expiry date typed from the boxes). An order still in `pending_pricing` is listed but cannot be received yet (422).

🆕 `?source=production` lists instead the **production orders still to make stock for this warehouse** (everything not completed or cancelled, soonest planned finish first): `id`, `number`, `status`, `planned_finish`, `product`, `total_cartons`, `produced_cartons`.

### `GET /api/v1/warehouses/{id}/returns` 🆕 NEW

Requires `warehouses.incoming`. Goods **customers sent back into this warehouse**, newest first (returns to a supplier are not listed): `number`, `type`, `qty`, `unit`, `restocked` (back into stock, or written off), `return_date`, `batch_no`, `reason`, `product`, `customer` and the `invoice` they were made against.

### `GET /api/v1/warehouses/{id}/products` 🆕 NEW

Requires `warehouses.view`. The **products held in this warehouse** with `cartons` and `reserved_cartons`, `min_stock_cartons` and `at_or_below_minimum`. `?below_minimum=1` keeps those at or below their minimum; `?search=` matches name, SKU and brand. This is the list behind the overview's "Products" card.

### `POST /api/v1/warehouses/{id}/opening-stock` 🆕 NEW

Requires `goods-receipts.create`, and the warehouse must be one the user works in. Enters the stock a warehouse starts with, batch by batch, in one call; every line is received like a manual goods receipt (stock ledger line, value booked Dr Inventory / Cr Opening Balance Equity). All or nothing.

```json
{ "items": [ { "product_id": "01m...", "batch_no": "OB-1", "qty_cartons": 10, "cost_per_carton": 20, "exp_date": "2028-01-31", "mfg_date": null } ] }
```

**201** — the batches. **422** on any bad line (nothing is entered). Only **active** products can be received.

### `GET /api/v1/warehouses/{id}/outgoing` 🆕 NEW

Requires `warehouses.outgoing`. The **sales orders that will take stock out of this warehouse**, oldest first, showing only the lines for this warehouse (an order can draw from several), no prices:

```json
{ "data": [ { "id": "01k…", "status": "picking", "stage": "to_prepare", "order_date": "2026-10-20", "stock_deducted": false, "notes": null,
  "customer": { "id": "01k…", "name": "Green Valley" }, "sales_rep": { "id": "01k…", "name": "Karim" }, "total_cartons": 5,
  "lines": [ { "product": { "id": "01k…", "name": "Ivermectin", "sku": "IVM-1" }, "qty": 4, "unit": "Carton", "free_qty": 1, "is_gift": false, "batch_no": null, "cartons": 5 } ] } ],
  "meta": { … } }
```

`stage` is `to_prepare` for a `draft` or `picking` order and `to_deliver` once `invoiced` and waiting to be handed over. 🔄 Each order also carries its `number`, the requested `delivery_date` (soonest first) and its `invoice` (`id`, `number`, `status`, `total`, `balance`, or `null` before it is invoiced); `cartons` now counts paid cartons and gift cartons separately rounded. `?status=delivered` lists what already left. `?status=`, `?sales_order_id=` and `?search=` (customer name) narrow it. The warehouse manager is also **notified** when such an order is created or moves on, with a link to this list.

### Stock movement ledger 🆕 NEW

Every change to the quantity of a batch is a line of the ledger: cartons in (positive) or out (negative), the reason, the document behind it, who did it. It is written automatically wherever stock changes — manual receipts, purchase receipts, transfers, sales, returns, write-offs, production — so the movements of a batch always add up to what it holds. Stock that existed before the ledger was introduced appears once as an `opening_balance`.

| `type` | Meaning |
|---|---|
| `opening_balance` | stock already there when the ledger started |
| `goods_receipt` / `purchase_receipt` | manual receipt (`/inventory/grn`) / purchase-order receipt (reference = the order) |
| `transfer_in` / `transfer_out` | between warehouses (reference = the transfer; `counterpart_warehouse` = the other side) |
| `sale` / `sale_return` | sales deduction (reference = the sales order) / customer return put back |
| `sale_cancel` / `sale_return_cancel` | a sale put back (cancelled delivery, or an administrator deleting or re-issuing the order; reference = the sales order) / a customer return taken out again (an administrator deleted it; reference = the return) |
| `return_to_supplier` | purchase return |
| `write_off` | approved recap (reference = the recap) |
| `production_consumption` / `production_output` / `production_by_product` | manufacturing |
| `adjustment` | any other change |

**`GET /api/v1/warehouses/{id}/movements`** (`warehouses.movements`) and **`GET /api/v1/products/{id}/movements`** (`products.movements` — across the warehouses the caller may see):

```json
{ "data": [ { "id": "01k…", "occurred_at": "2026-10-21T10:02:11+00:00", "direction": "out", "qty_cartons": -5,
  "type": "sale", "type_label": "Sale", "warehouse": { "id": "01k…", "name": "Main Depot" },
  "product": { "id": "01k…", "name": "Ivermectin", "sku": "IVM-1" }, "batch_no": "B-77", "is_free_gift": false,
  "counterpart_warehouse": null, "reference_type": "sales_order", "reference_id": "01k…", "user": { "id": "01k…", "name": "Karim" }, "notes": null } ],
  "links": { … }, "meta": { … }, "summary": { "total_in": 107, "total_out": 30, "net": 77 } }
```

Filters: `product_id`, `warehouse_id` (product ledger), `type` (comma list), `direction` (`in`/`out`), `batch_no`, `reference_type`, `reference_id`, `from`, `to`, `search` (batch, product name, SKU). `summary` totals the whole filtered set, not only the page. `unit_cost` appears on each line for the Administrator only. `?export=csv|xlsx` needs `warehouses.export` / `products.export`.

## `GET /api/v1/warehouses`

Requires `warehouses.view` for the full list.

> 🔄 **CHANGED — open as a pick-list.** Without `warehouses.view` the endpoint no longer
> answers `403`: it returns only `id` and `name` per record (same paginated
> envelope, `?search=` on the name, `?per_page=`), enough to fill a dropdown —
> for example the sales-order form for a Sales Rep. `filter[...]`, sorting on
> other columns and `?export=` are ignored. The pick-list names **every** warehouse of the
> company, not only the ones the caller is assigned to.

**200**
```json
{
  "data": [
    {
      "id": "01m2r6k2789bd1c1k91z4mtzf4",
      "name": "Main Warehouse",
      "city": "Cairo",
      "governorate": "Cairo",
      "address": null,
      "manager_id": "01m2r6k1qpjr54v3949x7w97g1",
      "manager_name": "Khalid Omar",
      "temperature": "ambient",
      "capacity": 10000,
      "phone": null,
      "status": "active",
      "stock_value": "525400.00"
    }
  ],
  "links": { "...": "standard Laravel paginator links" },
  "meta": { "...": "standard Laravel paginator meta" }
}
```

## `GET /api/v1/warehouses/{id}`

Requires `warehouses.view` + the warehouse being visible to this user.

**200** — same shape as above, plus `"batches_count": 12`. The batches
themselves are paged by the endpoint below.

**403** — warehouse exists but isn't assigned to this user.

## `GET /api/v1/warehouses/{id}/batches`

🆕 `?alert=expired`, `?alert=expiring` (within 30 days) or `?alert=low_stock` (batches of products at or below their minimum here) narrow the list to what the overview's alert figures count.

Same access as the warehouse show (**403** if it isn't assigned to this
user). Paginated like every list (**10 per page by default**, `?per_page=`, `?page=`, follow `links.next`); `search`, `filter[...]` and `sort_by` work as described in the README. Each batch includes its `product`; `search` matches
`batch_no` and the product's name/SKU.

```json
{
  "data": [
    {
      "id": "01m...", "product": { "id": "01m...", "name": "Oxytetracycline 20% Injectable", "...": "" },
      "batch_no": "PRD-00001-B1", "mfg_date": "2026-06-17", "exp_date": "2028-03-17",
      "rcv_date": "2026-08-18", "qty_cartons": 150, "qty_packs": 0, "cost_per_carton": "900.00"
    }
  ],
  "links": { "...": "" }, "meta": { "...": "" }
}
```

## `POST /api/v1/warehouses`

Requires `warehouses.create`. `manager_name` is derived server-side from
`manager_id` — don't send it, it's ignored if you do.

**Request**
```json
{
  "name": "Main Warehouse", "city": "Cairo", "governorate": "Cairo",
  "address": null, "manager_id": null, "temperature": "ambient",
  "capacity": 10000, "phone": null, "status": "active"
}
```
Only `name`, `city`, `governorate` are required.

**201** — the created warehouse (same shape as show).

## `PUT /api/v1/warehouses/{id}`

Requires `warehouses.update` + visibility. All fields optional (partial update).

## `DELETE /api/v1/warehouses/{id}` 🆕 NEW

Requires `warehouses.delete` + visibility. **204**, audit-logged as `DELETE`.
**409** while the warehouse holds batches or has transfers, purchase orders or
sales orders against it. Another tenant's warehouse is **404**.

## `POST /api/v1/warehouses/import` 🆕 NEW

Requires `warehouses.import`. Multipart `file` (+ optional `update_existing`) — see
[Importing from a spreadsheet](./README.md#importing-from-a-spreadsheet--new).
Matched by **name**. Columns: `Name`*, `City`*, `Governorate`*, `Address`,
`Manager Email` (an existing user; their name is copied to `manager_name`),
`Temperature`, `Capacity`, `Phone`, `Status` (`active`/`inactive`/`maintenance`).

🆕 **The company's *Warehouse Master* sheet** (a title row, then the headings) is read too: `Warehouse Name` →
`Name`; it has no city or governorate, so a new warehouse gets empty ones. The Arabic columns, the
warehouse code and the notes are not stored.

## `GET /api/v1/warehouses/import-template` 🆕 NEW

Requires `warehouses.import`. Downloads `warehouses-import-template.xlsx`.

---

## `GET /api/v1/products`

Requires `products.view` for the full list. Not warehouse-scoped (catalog-wide).

> 🔄 **CHANGED — open as a pick-list.** Without `products.view` the endpoint no longer
> answers `403`: it returns only `id` and `name` per record (same paginated
> envelope, `?search=` on the name, `?per_page=`), enough to fill a dropdown —
> for example the sales-order form for a Sales Rep. `filter[...]`, sorting on
> other columns and `?export=` are ignored.

> 🔄 **CHANGED — cost is administrator-only.** `pack_cost_price` and
> `cost_price` are returned **only to Administrators**; every other user gets the
> selling prices and the new `min_selling_price` instead (same for batch
> `cost_per_carton`, and nested products in orders and lines).

## `GET /api/v1/products/{id}`

Includes `batches_count`; the batches themselves are paged by the endpoint
below.

## `GET /api/v1/products/{id}/batches`

Requires `products.view`. The product's batches as a normal paginated list —
**10 per page by default**, `?per_page=` to change it. Each batch includes its
`warehouse`. 🆕 Each batch also says `is_old_batch`: true when a newer receipt of the same product is in the same warehouse, so what the batch cost can differ from the newest stock (`cost_per_carton` stays visible to the Administrator only). `GET /warehouses/{id}/batches` says the same.

```
GET /api/v1/products/{id}/batches?per_page=10
GET /api/v1/products/{id}/batches?per_page=10&page=2
GET /api/v1/products/{id}/batches?sort_by=exp_date&sort_dir=asc          (earliest expiry first — FEFO)
GET /api/v1/products/{id}/batches?filter[warehouse_id]=01m...&filter[qty_cartons][gt]=0
```

```json
{
  "data": [
    {
      "id": "01m...",
      "warehouse": { "id": "01m...", "name": "Main Warehouse", "...": "full warehouse object" },
      "batch_no": "PRD-00001-B1",
      "mfg_date": "2026-06-30", "exp_date": "2028-03-30", "rcv_date": "2026-08-31",
      "qty_cartons": 150, "qty_packs": 0, "cost_per_carton": "900.00",
      "is_free_gift": false, "source_po_id": null
    }
  ],
  "links": {
    "first": ".../api/v1/products/01m.../batches?per_page=10&page=1",
    "last": ".../api/v1/products/01m.../batches?per_page=10&page=12",
    "prev": null,
    "next": ".../api/v1/products/01m.../batches?per_page=10&page=2"
  },
  "meta": { "current_page": 1, "last_page": 12, "per_page": 10, "total": 120, "...": "" }
}
```

🔄 **CHANGED** — batch fields: `is_free_gift` (🆕 `true` for bonus stock received
through a purchase order's `free_gifts`; it has `cost_per_carton: 0` and is sold
only by gift lines on a sales order) and `source_po_id` (🆕 the purchase order it
came with). `cost_per_carton` is returned to Administrators only.

`links.next` is `null` on the last page. `search` matches `batch_no` and the
warehouse name; sorting and `filter[...]` work as described in the README.
**404** — the product belongs to another account.

## `POST /api/v1/products` 🔄 CHANGED

> 🔄 **`sku` is optional.** Left out, the next free code is assigned (`PRD-00001`, `PRD-00002` …; codes typed by hand are skipped). A code you
> send is kept. **`lead_time_days`** (optional, days to get the product into the warehouse) is saved and returned.
> **`opening_stock`** (optional) receives stock with the product, in the same call and all or nothing:
> `{ "warehouse_id", "batch_no", "qty_cartons", "cost_per_carton", "exp_date", "mfg_date" }`. It needs `goods-receipts.create` and a warehouse the
> user works in (422 on `opening_stock.warehouse_id` otherwise). It is optional on purpose: a product has to exist before a purchase order can be raised for it.
> Product responses also show each unit's own `selling_price` (the pack price times how many packs the unit holds).

Requires `products.create`. 🔄 New: `min_selling_price`, `units` (see
[Units & product packaging](#units--product-packaging--new)).

**`min_selling_price`** (🔄 CHANGED, optional, per smallest unit like
`pack_selling_price`): the lowest price a seller may charge. It must not exceed
`pack_selling_price` (**422**). Sales-order lines are rejected below it — see
[sales.md](./sales.md). `null` = no floor. Every user sees it; cost stays
admin-only. The response also carries `min_selling_price_per_carton`.

**Request**
```json
{
  "category_id": "01m...", "supplier_id": null, "name": "Oxytetracycline 20% Injectable",
  "sku": "PRD-00001",
  "units": [{ "unit_id": "01m...carton" }, { "unit_id": "01m...vial", "contains": 20 }],
  "pack_cost_price": 45.00, "pack_selling_price": 65.00,
  "discount_pct": 0, "tax_pct": 14, "min_stock_cartons": 10, "reorder_level": 20
}
```
`sku` is unique. `category_id` must be a real category. 🔄 **`units` is required** — one entry is enough (a product packed in one unit, `carton_qty` 1). Each `unit_id` is the `id` of one of the company's units (`GET /units`); **422** on `units.N.unit_id` for a name, an unknown id or another company's unit. The smallest unit is what the pack price is for, and every product response returns it whole (`pack_unit: { id, name, active }`) beside `carton_qty`, both read-only. Renaming the unit renames it everywhere; a unit that products are packed in cannot be deleted (**409**). 🔄 `brand` is **read-only**: it is the name of the product's supplier
(`null` without one) and follows the supplier if it is renamed — anything sent as `brand` is ignored.

**201/200 response fields** — (`pack_cost_price` / `cost_price` appear for Administrators only) `cost_price` and `selling_price` are computed
server-side (`pack_price × carton_qty`), always present, always in sync:
```json
{
  "id": "01m...", "category_id": "01m...", "supplier_id": null,
  "name": "Oxytetracycline 20% Injectable", "sku": "PRD-00001", "brand": "EgyVet",
  "pack_unit": { "id": "01m...vial", "name": "Vial 100ml", "active": true }, "carton_qty": 20,
  "pack_cost_price": "45.00", "pack_selling_price": "65.00", "min_selling_price": "50.00",
  "cost_price": "900.00", "selling_price": "1300.00", "min_selling_price_per_carton": "1000.00",
  "discount_pct": "0.00", "tax_pct": "14.00",
  "min_stock_cartons": 10, "reorder_level": 20, "active": true
}
```

> Note: `supplier_id` is accepted but not yet validated against a real
> supplier record — the Purchasing module hasn't shipped. It'll start being
> checked once it does; existing values won't need migrating.

## `PUT /api/v1/products/{id}` 🔄 CHANGED

Requires `products.update`. All fields optional. 🔄 Also accepts
`min_selling_price` and `units` (replaces the whole ladder; leave it out to keep the current one). 🔄 `pack_unit` and `carton_qty` are no longer accepted.

## `GET /api/v1/brands` 🆕 NEW

Requires `products.view`. The brand names in use on products — the names of their suppliers: `{ "data": [ { "name": "Acme" } ] }`. `?search=` narrows it.

## `DELETE /api/v1/products/{id}` 🆕 NEW

Requires `products.delete`. **204**, audit-logged. **409** while the product has
batches, order lines, transfers or complaints against it — set `active: false`
instead. Another tenant's product is **404**.

## `GET /api/v1/products/{id}/availability` 🆕 NEW

Requires `products.availability` (so a Sales Rep can use it while
ordering). Every active warehouse that holds unexpired stock of the product,
largest first — the list a seller picks from when each sales-order line can draw
from a different warehouse.

```json
{
  "data": {
    "product_id": "01m...", "carton_qty": 30,
    "total_available_cartons": 70, "total_available_base_units": 2100,
    "warehouses": [
      { "id": "01m...", "name": "Main Warehouse", "city": "Cairo", "governorate": "Cairo",
        "available_cartons": 50, "available_base_units": 1500, "reserved_cartons": 10, "batches_count": 3, "nearest_expiry": "2027-03-01" }
    ]
  }
}
```

Counts include free-gift batches (`is_free_gift`); the sales order decides which
kind a line draws from. 🔄 **Reserved stock is not available:** cartons a confirmed
[manufacturing order](./manufacturing.md) has set aside are subtracted from
`available_cartons` (and shown as `reserved_cartons`), and no sales order, transfer,
write-off or purchase return can take them. Another tenant's product is **404**.

## `POST /api/v1/products/import` 🆕 NEW

Requires `products.import`. Multipart `file` (+ optional `update_existing`) — see
[Importing from a spreadsheet](./README.md#importing-from-a-spreadsheet--new).
Matched by **SKU**. Columns: `SKU`*, `Name`*, `Category`* (name **or** code, must
exist), `Supplier` (name, must exist; it is also the product's brand), `Pack Unit`*, `Carton Qty`*,
`Pack Cost Price`*, `Pack Selling Price`*, `Min Selling Price`, `Discount Pct`,
`Tax Pct`, `Min Stock Cartons`, `Reorder Level`, `Active` (`yes`/`no`/`1`/`0`).
Packaging ladders are not imported — set them with `PUT /products/{id}`.

🆕 **The company's *Product Master Sheet*** is read too: `Product Code` → `SKU`, `Product Name English` →
`Name` (the Arabic name when that is `NEEDED`), `Packaging` → `Pack Unit`, `Standard Cost` (or `Cost Price`) →
`Pack Cost Price`, `Sales price` (or `Retail Price`) → `Pack Selling Price`, `Minimum Stock` → `Min Stock Cartons`,
`Active Status` → `Active`, and `Tax Category` = *Non Taxable* → `Tax Pct` 0. **This sheet is the source of the
categories, so a category that does not exist yet is created** (a template upload still rejects an unknown one).
A cell that is `NEEDED` falls back to: category = the product's *Product Nature* (`Oil`, `Powder`, `Service` …;
`Uncategorized` when that is empty too), pack unit `Pack`, 1 pack per carton (the sheet has no carton size),
prices 0. The product's **supplier** is the factory named on its production orders on the *Production* sheet (when
that supplier exists). Size, nature, unit of measure, default warehouse / factory, reorder and
min/max cost columns are not stored.

## `GET /api/v1/products/import-template` 🆕 NEW

Requires `products.import`. Downloads `products-import-template.xlsx`.

---

## `GET /api/v1/categories`

Requires `categories.view`.

## `GET /api/v1/categories/{id}`

Requires `categories.view`. **404** — the category belongs to another account.

## Sub-classes 🆕 NEW

A category can sit under another: **class → sub-class** (two levels, no more). Categories carry `parent_id`, a `parent` (`id`, `name`) and `children_count`.
`POST`/`PUT /categories` accept `parent_id` (the parent must be a top-level class of the same company; **422** otherwise, and a class that has
sub-classes cannot become one). `GET /categories?filter[parent_id]={id}` lists a class's sub-classes and `?filter[parent_id][null]=true` the
top-level ones. A product is placed in a sub-class like any category. A class that still has sub-classes cannot be deleted (**409**).
Category names stay unique per company, sub-classes included. Reports by class, sub-class, brand and supplier:
[`GET /reports/sales-breakdown`](./analytics.md).

## `POST /api/v1/categories`

Requires `categories.create`. Only `name` is required; unique per account.

```json
{ "name": "Antibiotics", "code": null, "description": null, "active": true }
```

## `PUT /api/v1/categories/{id}`

Requires `categories.update`, and the category must belong to your account
(**403** otherwise). Partial update — send only the fields you're changing;
same fields and rules as `POST`. `name` stays unique per account, but keeping
a category's own current name is fine.

```json
{ "name": "Antibiotics & Antimicrobials", "active": false }
```

**200** — the updated category. **422** if `name` is taken by another category.

## `DELETE /api/v1/categories/{id}` 🆕 NEW

Requires `categories.delete`. **204**. **409** while any product uses the
category — set `active: false` instead.

---

## `POST /api/v1/inventory/grn`

Manual goods receipt — stock that didn't come from a purchase order (that flow
arrives with the Purchasing module). Requires `goods-receipts.create` + the warehouse
being visible to this user.

**Request**
```json
{
  "product_id": "01m...", "warehouse_id": "01m...", "batch_no": "BATCH-001",
  "qty_cartons": 50, "cost_per_carton": 120.00,
  "exp_date": "2027-12-31", "mfg_date": null, "rcv_date": null
}
```
`exp_date` is **required** — there is no fallback/fabricated expiry.

🆕 **Damaged or destroyed on arrival.** Optional `damaged_cartons` and `destroyed_cartons` (together at most `qty_cartons`): the whole delivery is
received into the batch, and a **draft write-off** (a [recap](./recap.md)) is raised for the damaged cartons (reason `damaged`) and another for
those to be destroyed (reason `other`). The ids come back as `write_offs`. The manager approves them as usual; nothing is posted until then.
Only **active** products can be received.
Re-receiving the same `batch_no` for the same product+warehouse tops up that
batch's quantity instead of creating a duplicate row; a different `batch_no`
always creates a new one, even for the same product+warehouse.

**201** — the resulting batch (created or topped-up):
```json
{
  "data": {
    "id": "01m...", "product_id": "01m...", "warehouse_id": "01m...",
    "batch_no": "BATCH-001", "mfg_date": null, "exp_date": "2027-12-31",
    "rcv_date": "2026-09-17", "qty_cartons": 50, "qty_packs": 0, "cost_per_carton": "120.00"
  }
}
```

**422** — missing `exp_date`, or `product_id`/`warehouse_id` don't exist.
**403** — warehouse not assigned to this user.

🔄 **Ledger.** A receipt with a value (`qty_cartons × cost_per_carton` above zero)
posts **Dr Inventory (1300) / Cr Opening Balance Equity (3300)**, so the stock
asset in the books matches what is on the shelf. A receipt from a purchase
order does not use this endpoint — it posts against Accounts Payable instead
(see [purchasing.md](./purchasing.md)). Clear 3300 against capital or the
supplier with a manual journal entry once you know where the stock came from.

---

## FEFO stock deduction

The First-Expired-First-Out deduction algorithm (spec §5.1) is a service
(`FefoStockService`) used by Sales Orders — see
[sales.md](./sales.md#put-apiv1sales-ordersidstatus) for where it's wired
up (`PUT /sales-orders/{id}/status`). Any endpoint that uses it can return
`422` with this shortfall shape if stock is insufficient:
```json
{
  "message": "Insufficient stock to satisfy every line.",
  "shortfalls": [
    { "product_id": "01m...", "warehouse_id": "01m...", "needed": 16, "available": 15 }
  ]
}
```

🔄 **CHANGED — free-gift stock.** FEFO now keeps two pools per product and
warehouse: regular stock and **free-gift** stock (`is_free_gift`). A normal line
draws only from regular stock; a *gift* line (`is_gift: true` on a sales-order
line) draws only from gift stock. So gift stock can never be sold at a price by
accident, and a gift line can never eat paid stock. Transfers keep a batch's
gift flag.

---

## Stock requests 🆕 NEW

A warehouse asks for stock: **from another warehouse** (becomes a transfer), **from Purchasing** (becomes a draft purchase order) or **from
Manufacturing** (becomes a draft production order). Numbers run `SRQ-000001` …

| Endpoint | Permission | |
|---|---|---|
| `GET /stock-requests`, `GET /stock-requests/{id}` | `stock-requests.view` | the requests for or from a warehouse the user works in (everything for Administrator / Owner / Auditor), plus those addressed to Purchasing or Manufacturing for people who can raise those documents |
| `POST /stock-requests` | `stock-requests.create` | `{ "warehouse_id", "source": "warehouse" \| "purchasing" \| "manufacturing", "from_warehouse_id" (for `warehouse`), "product_id", "qty_cartons", "needed_by", "notes" }` — `warehouse_id` is the warehouse that needs the stock and must be one the user works in |
| `POST /stock-requests/{id}/approve` | `stock-requests.approve` | grants it (below) |
| `POST /stock-requests/{id}/reject` | `stock-requests.reject` | `{ "reason" }` (required) |
| `POST /stock-requests/{id}/cancel` | `stock-requests.cancel` | the person who asked, or anyone who may grant it |

Who may grant: for a warehouse request, anyone who works in the warehouse being asked; for Purchasing, someone who can create purchase orders; for
Manufacturing, someone who can create production orders. Granting does the work:

- **warehouse** — the cartons are transferred, earliest-expiring batches first, one transfer per batch used (`result` is the first). **422** `shortfalls` if the warehouse does not hold enough free cartons; the request stays open.
- **purchasing** — a draft purchase order for the requesting warehouse, with the product's supplier (or `{ "supplier_id" }` in the body; **422** if there is none). It has no cost, so it waits for pricing like any order a buyer raises.
- **manufacturing** — a draft production order from the best approved recipe for the product (or `{ "bom_id" }`; **422** if none).

A granted request is `fulfilled` with `result: { type: transfer | purchase_order | production_order, id }`. Only an open request can be decided (**422** "This request is already …"). The manager of the warehouse being asked is notified when a request arrives, and the requester when it is granted or rejected.

## `GET /api/v1/transfers`

Requires `transfers.view`.

## `GET /api/v1/transfers/{id}/print` 🆕 NEW

Requires `transfers.print`. The stock-transfer slip for the truck: both warehouses (address, manager), the product, batch and cartons, notes and signature boxes (*Sent by*, *Carrier*, *Received by*) — no prices. `?format=json` for the data. See [Printing documents](./README.md#printing-documents--new).

## `GET /api/v1/transfers/{id}`

Requires `transfers.view`. Includes the nested `product`, `from_warehouse`,
`to_warehouse` and `created_by`. **404** — the transfer belongs to another
account.

## `POST /api/v1/transfers`

> 🔄 Cartons reserved by a manufacturing order cannot be transferred away: the
> source batch must hold enough **free** (on hand, not reserved) cartons (**422**
> `shortfalls` otherwise).

Requires `transfers.create` + both warehouses visible to this user (unlike
Sales Orders — a transfer is warehouse-staff work, so the same assignment
check as GRN and the warehouse endpoints applies to *both* sides).
Executes immediately and atomically — there's no separate "complete"
step; `status` is always `"completed"` in the response.

**Request**
```json
{
  "product_id": "01m...", "from_warehouse_id": "01m...", "to_warehouse_id": "01m...",
  "batch_no": "PRD-00001-B1", "qty_cartons": 20, "transfer_date": "2026-09-20", "notes": null
}
```
`from_warehouse_id` and `to_warehouse_id` must differ (`422` otherwise,
enforced at the DB level too). The batch's expiry date carries over if a
new batch has to be created in the destination warehouse; if a batch with
the same `batch_no` already exists there, its quantity is topped up
instead. Both warehouses' `stock_value` are recalculated afterward.

**201** — the created transfer.
**422** — insufficient stock in the source batch (same shortfall shape as
above, one entry), or `from_warehouse_id === to_warehouse_id`.
