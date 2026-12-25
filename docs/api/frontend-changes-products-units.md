# Front-end changes: products are packaged only by `units`

`pack_unit` and `carton_qty` are no longer stored on a product or sent to the API. A product's packaging is only its `units`, **largest unit first**. Its pack unit is the last (smallest) unit, and its carton size (`carton_qty`) is the `base_qty` of the first (largest) unit.

**Why:** the pack unit and the carton size were stored twice, once on the product and once in its `units`. The product columns are gone, so `units` is the only source.

## API changes

### `POST /api/v1/products`
- `units` is now **required**, with at least one entry. List the largest unit first, with no `contains`. Every smaller unit needs `contains` (at least 2), the number of it that the unit above holds ("Carton; Vial contains 20": a carton holds 20 vials).
- `pack_unit` and `carton_qty` are **no longer accepted**. They are ignored if sent.
- A product packed in **one unit only** is valid. Its `carton_qty` is `1`, and the one unit is both the pack unit and the stock unit.

```json
{ "units": [ { "unit_id": "01m...vial" } ] }
```
gives `carton_qty` 1.

```json
{ "units": [ { "unit_id": "01m...carton" }, { "unit_id": "01m...vial", "contains": 20 } ] }
```
gives `carton_qty` 20.

```json
{ "units": [ { "unit_id": "01m...carton" }, { "unit_id": "01m...package", "contains": 3 }, { "unit_id": "01m...packet", "contains": 10 } ] }
```
gives `carton_qty` 30 (3 × 10).

### `PUT /api/v1/products/{id}`
- Send `units` to change the packaging. It **replaces the whole ladder**, and the stock on hand is re-counted in the new carton as described in section 20 of `frontend-changes.md`.
- Leave `units` out to keep the current ladder.
- `pack_unit` and `carton_qty` are ignored.

### Responses
- `units` on a product, and `GET /products/{id}/units`, come back **largest first**, the same order they are sent in. Each smaller unit's `contains` is how many of it the unit above holds, and the largest unit's `contains` is `null`.
- Every product still returns `pack_unit` (`{ id, name, active }`) and `carton_qty`, but they are now **read-only**, worked out from `units`.
- `cost_price`, `selling_price` and `min_selling_price_per_carton` still use `carton_qty`.
- Renaming a unit shows the new name on its products automatically.

### New 422 errors
| Field | When |
|---|---|
| `units` | missing on create |
| `units.N.unit_id` | not one of the company's units, or unknown |

### Product import sheet
- The `Pack Unit` and `Carton Qty` columns stay as they are.
- They now build the product's units: the pack unit, plus a `Carton` unit holding `Carton Qty` of it when that is above 1. A `Carton Qty` of 1 gives a product packed in its pack unit alone.

### Existing products
The migration gave every product that had no units a ladder from its old columns (its pack unit, then a `Carton` unit holding `carton_qty` of it when that was above 1). No stock quantity changed.

### Unchanged
Product lists, purchase-order and sales-order lines, and stock requests. `base_qty` and prices of every unit are the same as before; only the order of `units` and the meaning of `contains` in responses changed.

## Front-end to do

- **MUST** Product create form: remove the `pack_unit` and `carton_qty` fields and send `units`. For a plain product send one entry; for a carton of N send the carton unit, then the pack unit with `contains: N`.
- **MUST** Wherever `units` or `GET /products/{id}/units` is shown or loaded into the edit form, expect **largest first** and `contains` on the smaller unit ("carton, then pack contains 12").
- **MUST** Product edit form: stop sending `pack_unit` and `carton_qty`. To change either one, send the whole `units` ladder.
- **MUST** Handle the 422 on `units` and `units.N.unit_id` on both forms.
- **SHOULD** Show `pack_unit` and `carton_qty` as read-only text on the product screen.
