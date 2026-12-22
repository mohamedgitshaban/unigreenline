# Front-end handoff: warehouse readiness, finance confirmation, journal references, admin override

Six backend changes to the sales flow. This page is the to-do list for the front end. The field-by-field detail is in [sales.md](./sales.md), [accounting.md](./accounting.md), [inventory.md](./inventory.md) and [permissions.md](./permissions.md).

Everything is **additive** on the wire except where marked **BREAKING**.

Legend: **MUST** = the screen is wrong or breaks without it · **SHOULD** = needed to deliver the request · **COULD** = nice to have.

| # | Change | Where | Breaking? |
|---|---|---|---|
| 1 | `order_date` is **required** on a sales order; the payment method is **optional** everywhere | [§1](#1-order-date-required-payment-method-optional) | **Yes**: `order_date` |
| 2 | **Warehouse readiness**: the warehouse must say the items are ready (or short) before an order can be invoiced; an admin moves a short item to another warehouse | [§2](#2-warehouse-readiness-before-an-order-is-invoiced) | **Yes**: invoicing a new order is refused until it is ready |
| 3 | **Finance confirms collections**: what a sales rep collects is *pending* until finance confirms it | [§3](#3-finance-confirms-what-a-sales-rep-collects) | No |
| 4 | **Journal ledger**: translated `description` and a detailed `reference` | [§4](#4-journal-ledger-translated-description-and-full-reference) | No |
| 5 | **Administrator edits and deletes in any state**, with stock and accounting reversed | [§5](#5-administrator-edit-and-delete-in-any-state) | No |
| 6 | New permissions and notifications | [§6](#6-permissions-notifications-and-error-messages) | No |

---

## 0. Before you start

| | |
|---|---|
| Backend deploy | Run `php artisan migrate`. It adds `status` and the confirmation columns to `collections`, `fulfilment_*` to `sales_order_lines`, `ref_type` / `description_key` / `description_params` to `journal_entries`, and the chart account **1130 Collections Held by Sales Reps** for every company. Then run **`php artisan accounting:backfill-journal-references`** once to bring the old journal entries up to date (add `--dry-run` first to see what it changes). |
| Roles | The migrations grant the new permissions to existing roles (see [§6](#6-permissions-notifications-and-error-messages)). Re-running the roles seeder is **not** needed and would reset custom roles. |
| Existing data | Existing collections become `confirmed`. Existing order lines count as `ready`, so orders already in flight are not blocked. |
| Who is "admin" | The **Administrator** role. The Owner role is not an administrator for §5. |
| Language | Send `Accept-Language: ar` or `en`. Error messages, notifications and journal descriptions follow it. |

---

## 1. Order date required, payment method optional

### Sales orders

- `POST /api/v1/sales-orders`, `POST /api/v1/sales-orders/deliver` and `POST /api/v1/invoices/quick-sale`: **`order_date` is required** (a date). Without it the answer is **422** with an error on `order_date`.
  - **MUST**: mark the field required in the form and show the 422 error under it.
- `payment_method_id` stays **optional**. Leave it out or send `null`: the order is on **credit**. Send a method id (from `GET /api/v1/collections/payment-methods`): the order is a **cash** sale paid that way.
  - **MUST**: do not block the form when no payment method is chosen. An empty choice means credit; say so in the UI ("On credit").
- `PUT /api/v1/sales-orders/{id}`: `order_date` is optional there (it is only sent when it changes). `payment_method_id: null` puts the order back on credit.

### Collections

`payment_method_id` is now optional on `POST /api/v1/collections`, `POST /api/v1/invoices/{id}/collect` and `POST /api/v1/customers/{id}/collections`. Left out, the company's **default method (Cash)** is used and the money goes to cash account 1110.

- **SHOULD**: preselect the default method in the dropdown, but let the user leave it as is.

---

## 2. Warehouse readiness: before an order is invoiced

**The flow**

```
sales rep creates the order            every item is "pending"
        │
        ▼
warehouse prepares it ──► "ready"  ──► every item ready ──► rep is notified, order can be invoiced / delivered
        │
        └──────────────► "short"   ──► rep and admins are notified
                                          │
                                          ▼
                         admin moves the short item to another warehouse
                                          │
                                          ▼
                         item is "pending" again for that warehouse ──► (back to the top)
```

**New fields**

| Where | Field | Values |
|---|---|---|
| Each order line (`GET /sales-orders/{id}/lines`, order resources, preparation resources) | `fulfilment_status` | `pending`, `ready`, `short` |
| | `fulfilment_note` | text the warehouse left (why it is short) or `null` |
| | `fulfilment_by` | the user who marked it (object) or `null` |
| | `fulfilment_at` | ISO date-time or `null` |
| Order (`GET /sales-orders`, `GET /sales-orders/{id}`) | `readiness` | `ready` when every item is ready, `short` when any item is short, otherwise `pending` |

**Rules the UI must respect**

- A **new order** starts `pending`. Editing an order's items (draft) sends it back to `pending`.
- `PUT /sales-orders/{id}/status` to `invoiced` or `delivered` is **422** until the order is `ready`: *"The warehouse has not confirmed that every item of this order is ready."* Nothing changes when this happens.
  - **MUST**: disable "Invoice" / "Deliver" on an order whose `readiness` is not `ready` and show a badge (pending / short / ready). Still handle the 422, because the data can change between the page load and the click.
- **Counter sales** (`POST /sales-orders/deliver`, `POST /invoices/quick-sale`) skip this: the goods are handed over on the spot.
- Orders that existed before this change count as `ready`.

### The warehouse queue screen (new)

#### `GET /api/v1/order-preparations`

Permission `order-preparations.view` (Warehouse Manager, Warehouse Employee, Administrator). Paginated (`per_page`, `page`).

- Lists `draft` / `picking` orders that still have items to prepare **in the warehouses the user works in** (assigned to, manages, or reports into). Administrator and Owner see every warehouse.
- Each order shows only the items **in the user's warehouses**, plus the order's overall `readiness`.
- `?state=pending` (items not looked at yet) or `?state=short`.

```json
{
  "data": [
    {
      "id": "01m...", "number": "SO-000123", "status": "draft", "order_date": "2026-12-22",
      "customer": { "id": "01m...", "name": "Al Noor Pharmacy" },
      "sales_rep": { "id": "01m...", "name": "Sara" },
      "notes": null,
      "readiness": "pending",
      "lines": [
        { "id": "01m...", "product": { "...": "" }, "qty": 4, "unit": "Carton", "warehouse": { "...": "" },
          "fulfilment_status": "pending", "fulfilment_note": null, "fulfilment_by": null, "fulfilment_at": null }
      ]
    }
  ],
  "links": { "...": "" }, "meta": { "...": "" }
}
```

#### `GET /api/v1/order-preparations/{id}`

One order in the same shape. **403** if none of its items are in the user's warehouses.

#### `POST /api/v1/order-preparations/{id}/ready`

Permission `order-preparations.prepare`. Says the items are ready.

```json
{}
```
or only some of them:
```json
{ "line_ids": ["01m...", "01m..."] }
```

- With no body, **all the user's items** that are not ready yet are marked ready.
- When this makes the **whole** order ready, the sales rep gets the notification `order.ready`.
- **200**: the order (same shape as `GET /order-preparations/{id}`).
- **403**: none of the (named) items are in the user's warehouses.
- **422**: the order is already invoiced or delivered (*"This order has already been invoiced."*), is cancelled (*"This order is cancelled."*), or a `line_id` is not on it (*"One of these items is not on this order."*).

#### `POST /api/v1/order-preparations/{id}/short`

Permission `order-preparations.prepare`. Says some items are **not enough** in the warehouse.

```json
{ "lines": [ { "line_id": "01m...", "note": "Only 2 cartons left" } ] }
```

- `lines` is required (at least one). `note` is optional but should be asked for.
- The items become `short`, the order's `readiness` becomes `short`, and the sales rep **and everyone who can move items** (`order-preparations.reassign`) get the notification `order.short`.
- **200** / **403** / **422** as above.

#### `POST /api/v1/order-preparations/{id}/lines/{line}/reassign`

Permission `order-preparations.reassign` (**Administrator, Owner**). The admin moves **one item** to another warehouse.

```json
{ "warehouse_id": "01m..." }
```

- The target warehouse must **have enough** of the product. If not: **422** *"That warehouse does not have enough of this item: 3 carton available, 5 carton needed."* (the unit can be cartons or packs).
- **422** if it is the warehouse the item is already in (*"The item is already in that warehouse."*), or the order is already invoiced.
- The item goes back to `pending` (its note is cleared) for the new warehouse to prepare. That warehouse's manager and staff and the rep get the notification `order.reassigned`.
- **200**: the order.

**UI to build**

- **MUST**: a warehouse screen: the queue, the order with its items, **Ready** and **Not enough** buttons (a note box for the second one). Show the buttons only with `order-preparations.prepare`.
- **MUST**: for an admin on a `short` item, a **Move to another warehouse** action: pick a warehouse, call `reassign`, show the 422 message if that warehouse is short too. Show it only with `order-preparations.reassign`.
- **MUST**: on the sales order screen, a readiness badge and a disabled Invoice button until `ready`.
- **SHOULD**: show the warehouse's note on a short item to the rep.

---

## 3. Finance confirms what a sales rep collects

A collection recorded by a sales rep is a **request**. The invoice and the customer's balance move at once, as before, but the money is **held** until finance says it received it.

**New fields on every collection** (`GET /collections`, `GET /collections/{id}`, the response of `POST /collections` and `POST /invoices/{id}/collect`, and the `collections` list inside an invoice):

| Field | Meaning |
|---|---|
| `status` | `pending`: waiting for finance. `confirmed`: finance has the money. `rejected`: finance did not receive it. |
| `confirmed_by`, `confirmed_at` | who confirmed it and when (`null` otherwise) |
| `rejected_by`, `rejected_at`, `rejection_reason` | who rejected it, when and why (`null` otherwise) |

**Who gets which status**

| Recorded by | Status | The money is posted to |
|---|---|---|
| A user who **cannot** confirm collections (Sales Rep, Sales Manager) | `pending` | **1130 Collections Held by Sales Reps** (Dr 1130, Cr 1200) |
| A user who **can** confirm (Accountant, Owner, Administrator), a spreadsheet import, or a settlement with no money (a discount) | `confirmed` at once | the payment method's account: cash 1110, bank 1120... |

"It counts in the sales balance" = the rep's held balance is the sum of their `pending` collections (`GET /collections/held`).

### `POST /api/v1/collections/{id}/confirm`

Permission `collections.confirm` (Accountant, Owner, Administrator). Finance has the money. The money moves from 1130 to the payment method's account and the collection becomes `confirmed`.

- **200**: the collection. **422**: it is not `pending` (*"Only a pending collection can be confirmed or rejected."*).
- The rep gets the notification `collection.confirmed`.

### `POST /api/v1/collections/{id}/reject`

Permission `collections.reject` (Accountant, Owner, Administrator).

```json
{ "reason": "The rep never handed it in" }
```

- `reason` is **required**. Finance did not receive the money, so the collection is **undone**: the invoice is open for that amount again (`paid`, `balance`, `status`), the customer owes it again, and the books get the opposite entry. The collection is kept with `status: "rejected"` and the reason.
- A rejected collection counts nowhere (statements, dashboards, totals).
- **200**: the collection. **422**: not `pending`, or no `reason`.
- The rep gets the notification `collection.rejected` with the reason.

### `GET /api/v1/collections/held`

Permission `collections.view`. What is still waiting for finance, per rep.

```json
{
  "data": [
    { "collected_by": { "id": "01m...", "name": "Sara" }, "collections_count": 2, "total": "500.00" }
  ],
  "total": "500.00"
}
```

A rep sees their own (and their team's). Finance sees everyone's. To list the collections themselves: `GET /api/v1/collections?filter[status]=pending`.

**UI to build**

- **MUST**: a status badge on every collection (pending / confirmed / rejected) in the list, the detail and the invoice's collections. Show the rejection reason.
- **MUST**: a finance screen: *Collections waiting for confirmation* (`filter[status]=pending`) with **Confirm** and **Reject** buttons (a required reason box for Reject). Show them only with `collections.confirm` / `collections.reject`.
- **SHOULD**: on the rep's screen, a "held with me" total from `GET /collections/held`, and a clear text that a pending collection is not yet confirmed by finance.
- **SHOULD**: show the notifications (`collection.pending` to finance, `collection.confirmed` / `collection.rejected` to the rep).
- A **cash** invoice or an invoice whose collection is `pending` keeps its `paid` / `balance` as before; only the money's account differs.

---

## 4. Journal ledger: translated description and full reference

`GET /api/v1/journal-entries` and `GET /api/v1/journal-entries/{id}`.

### `description` is translated

Entries posted by a business flow (invoices, collections, returns, deliveries, purchases, payroll...) are worded **in the language of the request** (`Accept-Language`), and they name the documents by their **number**, never their id:

- en: `"Invoice INV00007 for sales order SO00012"`
- ar: `"الفاتورة INV00007 لأمر البيع SO00012"`

A **manual** entry keeps the text it was typed with, in any language. **MUST**: just display `description` as sent. Do not translate it on the client, and do not build it from `ref`.

### `reference` is the document behind the entry

`ref` is still the document's id (or the free text of a manual entry). New: `reference`, `null` for a manual entry and an object otherwise.

```json
{
  "id": "01m...", "ref": "01m...(invoice id)",
  "description": "Invoice INV00007 for sales order SO00012",
  "entry_date": "2026-12-22", "type": "system", "posted": true, "lines_count": 3,
  "reference": {
    "type": "invoice",
    "type_label": "Invoice",
    "id": "01m...(invoice id)",
    "number": "INV00007",
    "document": { "id": "01m...", "number": "INV00007", "total": "741.00", "customer": { "...": "" }, "...": "" }
  }
}
```

| Field | Meaning |
|---|---|
| `reference.type` | one of `invoice`, `collection`, `sales_order`, `return`, `customer_credit`, `purchase_order`, `supplier_payment`, `stock_batch`, `expense`, `payroll_run`, `recap`, `production_order`, `loan`, `fixed_asset` |
| `reference.type_label` | its name in the request's language ("Invoice" / "فاتورة") |
| `reference.number` | the document's number (an expense shows its reference, a payroll run its period, a stock batch its batch number; a write-off and a customer credit have none) |
| `reference.document` | the document's **own API resource**, exactly as its own `GET .../{id}` returns it, so you can show **all its data** in a side panel. It is **`null`** when the document was deleted, belongs to another company, or the viewer may not see it (the viewer needs the document's own view permission). |

**UI to build**

- **MUST**: handle `reference.document: null`. Show `type_label` and `number` only (the entry is still readable). Do not show an error.
- **SHOULD**: make the reference a link or a drawer that renders `reference.document` with the same component you use for that document's own screen, keyed by `reference.type`.
- **SHOULD**: a "Reference" column in the ledger list showing `type_label` + `number`.
- **COULD**: filter the ledger client-side by `reference.type`.
- Deleted documents (see §5) leave their journal entries in place, with `document: null`.

---

## 5. Administrator: edit and delete in any state

An **Administrator** can edit or delete a **sales order, invoice, delivery, collection or return in any state**. Everyone else keeps the old rules (only a draft order can be edited or deleted; a delivery with collections cannot be cancelled; and so on).

Whatever the document did is **undone with it**, so stock, the books, the customer's balance and the invoice always agree: stock goes back into the batches it came from, the cost of sale and the revenue are reversed, and the customer owes what they owed before.

Every request is **all or nothing**: if a step cannot be undone, the answer is **422** with the reason and **nothing changes**.

### What each action does

| Request (as Administrator) | Result |
|---|---|
| `DELETE /api/v1/sales-orders/{id}` | **Any state.** The order's returns, collections and delivery are removed, its stock goes back, its cost of sale and invoice are reversed, and the order is deleted. Its invoices **stay, void**, with `so_id: null` (invoices are never hard-deleted). **204**. |
| `PUT /api/v1/sales-orders/{id}` on an `invoiced` or `delivered` order, changing items, prices, discount, customer, warehouse, payment method or grace period | The order is **re-issued**: the sale is reversed, the change applied, stock taken again, a **new invoice** issued (the old one is void), the order is back at the status it had (a delivery keeps its date), and the **collections are put back on the new invoice** with the same numbers, amounts, collectors and finance state (one waiting for finance is still waiting). The items are marked `ready`: the edit does not go back to the warehouse queue. **200**: the order. |
| `PUT /api/v1/sales-orders/{id}` changing only notes, dates or the rep | Done in place. Nothing else is touched. |
| `PUT /api/v1/sales-orders/{id}` on a draft, picking or cancelled order | As before: nothing was dispatched, so there is nothing to undo. |
| 🆕 `DELETE /api/v1/collections/{id}` | Permission `collections.delete`. Any state (pending, confirmed, rejected): the invoice's `paid` / `balance` / `status`, the customer's balance and the books go back as before the collection. **204**. |
| 🆕 `DELETE /api/v1/returns/{id}` | Permission `returns.delete`. A **sales** return in any state: the goods it put back are taken out of stock again, the invoice's `returned_total` / `balance` / `status`, the customer's balance (or the credit the return gave) and the credit note are put back. **204**. A purchase return is **422** (*"Only sales returns can be deleted here."*). |
| `POST /api/v1/deliveries/{id}/cancel` | Goes through **even with collections or returns** on the order's invoice: they are undone and removed first. |
| `POST /api/v1/invoices/{id}/void` | An invoice whose goods have left also cancels its order and delivery (stock back, cost reversed). Its collections and returns are undone and removed first. |

### Refusals (422, nothing changed)

| Situation | Message (en) |
|---|---|
| Editing items or prices of an order that has **returns** | "Delete the returns made against this order before changing its items." |
| A re-issue whose **new total is below what was collected** | "The customer already paid 400.00 on this order, which is more than its new total of 220.00. Delete or lower the collections first." |
| Stock the sale or a return moved has been **sold on since** | "Some of the stock this document moved has been used since, so it cannot be taken back." |
| A return's customer credit has been used | "The customer has already used the credit this return gave, so it cannot be deleted." |
| Deleting a purchase return here | "Only sales returns can be deleted here." |

### Things the UI must know

- **The invoice changes on a re-issue.** The old invoice becomes `void` and a **new invoice with a new id and number** takes its place. After a successful `PUT /sales-orders/{id}`, **reload the order and its invoices** (`GET /sales-orders/{id}/invoices`) and do not keep the old invoice id. Collections keep their numbers but get the new `invoice_id`.
- **Void invoices with no order.** After an order is deleted its invoices stay with `sales_order: null`, `status: "void"`. Show them as void; do not treat a missing order as an error. (Imported invoices already look like this.)
- **Money really received is not paid back by the system.** Deleting a collection, cancelling a delivery or deleting an order removes the collection as if it had never been recorded. If the customer actually paid, the refund is done outside the system. **SHOULD**: say so in the confirmation dialog.
- **The Administrator sees the edit and delete actions on every state.** For everyone else keep the current rule (draft only for edit and delete). Decide with the role, not the status: `GET /api/v1/permissions` and the user's roles tell you.
- **Confirm before you send.** These actions are heavy. **SHOULD**: a confirmation dialog that lists what will be undone ("stock goes back, the invoice becomes void, 2 collections are removed...").
- **New permissions** `collections.delete` and `returns.delete` are held by the Administrator only (not given by the grid, only by name). Show the delete buttons on collections and returns only with them.

---

## 6. Permissions, notifications and error messages

### New permissions

Use `GET /api/v1/permissions` (as today) to show or hide buttons.

| Permission | Who has it | Use |
|---|---|---|
| `order-preparations.view` | Warehouse Manager, Warehouse Employee, Administrator, and any role that has the "view" column of a module | the warehouse queue |
| `order-preparations.prepare` | Warehouse Manager, Warehouse Employee, Administrator | **Ready** / **Not enough** |
| `order-preparations.reassign` | Administrator, Owner | move a short item to another warehouse |
| `collections.confirm` | Accountant, Owner, Administrator | confirm a pending collection |
| `collections.reject` | Accountant, Owner, Administrator | reject a pending collection |
| `collections.delete` | Administrator | delete a collection in any state |
| `returns.delete` | Administrator | delete a sales return in any state |

On the roles screen these appear under their resources (`order-preparations`, `collections`, `returns`). `confirm`, `reject`, `reassign` and `delete` here are granted **by name only**: ticking the "approve" or "delete" column of a module does not grant them.

### New notification types

Each notification (`GET /api/v1/notifications`) carries a `type`, a ready-made `title` and `body` in the request's language, and a `link` (`{ module, entity, id, url }`) to the document.

| `type` | To | When |
|---|---|---|
| `order.ready` | the sales rep | the warehouse made the whole order ready |
| `order.short` | the rep and everyone with `order-preparations.reassign` | the warehouse said an item is short |
| `order.reassigned` | the rep, and the new warehouse's manager and staff | an admin moved an item to another warehouse |
| `collection.pending` | everyone with `collections.confirm` | a rep recorded a collection |
| `collection.confirmed` | the rep | finance confirmed it |
| `collection.rejected` | the rep | finance rejected it (the body has the reason) |

**SHOULD**: open the sales order screen for `order.*` and the collection screen for `collection.*` from `link.entity` and `link.id`.

### Quick reference of the new endpoints

| Method and path | Permission |
|---|---|
| `GET /api/v1/order-preparations` | `order-preparations.view` |
| `GET /api/v1/order-preparations/{id}` | `order-preparations.view` |
| `POST /api/v1/order-preparations/{id}/ready` | `order-preparations.prepare` |
| `POST /api/v1/order-preparations/{id}/short` | `order-preparations.prepare` |
| `POST /api/v1/order-preparations/{id}/lines/{line}/reassign` | `order-preparations.reassign` |
| `POST /api/v1/collections/{id}/confirm` | `collections.confirm` |
| `POST /api/v1/collections/{id}/reject` | `collections.reject` |
| `GET /api/v1/collections/held` | `collections.view` |
| `DELETE /api/v1/collections/{id}` | `collections.delete` |
| `DELETE /api/v1/returns/{id}` | `returns.delete` |

Changed (same path, more behaviour): `PUT /sales-orders/{id}/status` (readiness check), `PUT` and `DELETE /sales-orders/{id}` (administrator), `POST /deliveries/{id}/cancel` and `POST /invoices/{id}/void` (administrator), `GET /journal-entries` and `/journal-entries/{id}` (translated `description`, `reference`), every collection resource (`status` and friends).

---

## 7. Test checklist

1. Create an order without `order_date`: 422 on `order_date`. Without `payment_method_id`: created, on credit.
2. As a sales rep, create an order and try to invoice it: 422 "The warehouse has not confirmed...". As a warehouse employee, mark it ready; the rep gets `order.ready`; invoicing works.
3. Mark one item **short**; the rep and an admin get `order.short`. As admin, move it to a warehouse that has stock; it is `pending` again there. Move it to one without stock: 422 with the numbers.
4. As a rep, collect on an invoice: the collection is `pending`, the invoice's `paid` moved, finance gets `collection.pending`, `GET /collections/held` shows the amount. As an accountant, **confirm** one and **reject** another (with a reason): the rejected invoice is open again.
5. Open the journal: `description` follows `Accept-Language`; each entry has `reference` with `type_label`, `number` and `document`; delete a document (§5) and see `document: null` on its entries.
6. As Administrator, edit the items of a delivered, collected order: a new invoice with the collection on it, stock changed, old invoice void. Try the same with a return on the order: 422. Delete the return, retry.
7. As Administrator, delete a delivered order: stock back, invoice void with no order, collections and returns gone.
8. As an Accountant or Sales Manager: edit or delete a non-draft order, delete a collection or a return: refused.
