# Aluria Schema Addendum — v57: per-LOT splitting on Purchase Receive

Adds the ability to split a single Purchase Receive item's quantity across multiple physical LOTs (e.g. 1000kg arriving as 10 x 100kg drums, each with its own supplier batch number and its own QC outcome), instead of always opening exactly one anonymous `warehouse_lot` per item on approval. Driven by a real warehouse pain point: LOT numbers were getting scrambled because the FE had no way to record them at receiving time at all.

## Schema changes

1. **`aluria_dev.warehouse_lot.lot_number`** (new, nullable `VARCHAR(100)`) — free-text supplier/internal batch label, no uniqueness constraint (different suppliers may reuse the same code). Indexed for lookup.
2. **`aluria_dev.purchase_receive_item_lot`** (new table) — one row per LOT a `purchase_receive_item` is split into, entered on the receive before approval:
   ```sql
   CREATE TABLE aluria_dev.purchase_receive_item_lot (
       id VARCHAR(50) NOT NULL PRIMARY KEY,
       purchase_receive_item_id VARCHAR(50) NOT NULL,
       lot_number VARCHAR(100) NULL,
       quantity DECIMAL(15,3) NOT NULL,
       qc_hold TINYINT(1) NOT NULL DEFAULT 0,
       created_by VARCHAR(50) NOT NULL,
       created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       updated_by VARCHAR(50) NULL,
       updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
       deleted_at DATETIME NULL,
       KEY idx_pril_item (purchase_receive_item_id)
   ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
   ```
   `qc_hold` is per-LOT by design, not inherited from the document-level `purchase_receive.qc_hold` — a batch can fail QC independently of its siblings on the same receipt.

Ran idempotently (information_schema guard, matching `v35`/prior sessions) against `aluria_dev` on 2026-12-02, via direct `mysqli` through `v2/connection/db.php`. Both collation/charset pinned to `utf8mb4_general_ci` up front (see `v35`'s collation footnote — every sibling table uses it, and MySQL 8's connection-default collation diverges from it if left unpinned).

**DEV RESULT:** both applied cleanly. `DESCRIBE` confirmed afterward — `warehouse_lot.lot_number` sits right after `product_id`; `purchase_receive_item_lot` created with all columns as specified.

No `movira_core_dev` (CORE_SCHEMA) changes — no new permission keys needed, this reuses the existing `purchase.*`/`warehouse.*` permission surface.

## Code changes (same session)

- `v2/helpers/warehouse_stock.php`: `receiveWarehouseStockIn()` gained a trailing `$lot_number = null` param, written onto the new `warehouse_lot.lot_number` column.
- `v2/purchase/purchase-receive/index.php`:
  - New helpers `validateAndBuildPurchaseReceiveLots()` (normalizes `items[].lots[]`, rejecting a request if the lot quantities for an item don't sum exactly to that item's `quantity`; falls back to one implicit, unlabeled lot using the document-level `qc_hold` when `lots` is omitted — old clients are unaffected), `insertPurchaseReceiveItemLots()`, `getPurchaseReceiveItemLots()`.
  - `createPurchaseReceive()`: calls the above per item.
  - `getDetailPurchaseReceive()`: each returned item now carries `lots`.
  - `approvePurchaseReceive()`: loops each item's LOT rows (not the item once) — one `receiveWarehouseStockIn()` call per row, each with its own `qc_status` derived from that row's `qc_hold` and its `lot_number`.
- `v2/purchase/purchase-receive/items.php`: list/detail endpoints return `lots` per item; `PUT .../items/{item_id}` now also accepts `lots` (replaces — soft-deletes existing rows, inserts the new set — wrapped in its own transaction), validated the same way.
- `v2/warehouse/warehouse-lot/index.php`: `GET` gained `source_module`/`source_document_id` filters, so the FE can look up exactly which LOTs a given Purchase Receive opened (`?source_module=purchase_receive&source_document_id={id}`) — there was no way to do this before beyond scanning by date/product.

See `docs/api/purchase-receive.md` and `docs/api/warehouse-lot.md` for the updated request/response shapes.
