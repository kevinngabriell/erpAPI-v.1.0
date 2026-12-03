# Aluria Schema Addendum — v59: per-company toggles for auto stock-in and FIFO auto stock-out

Follow-up to `v58` (QC hold toggle). Request from the same QA pass: some companies' warehouse
team wants to record stock movements themselves rather than have approval auto-post them —
"Penerimaan Barang → stok masuk otomatis" should be a switch, and so should the FIFO
auto-consumption on Sales Delivery approval.

This gives both a real, defined "off" behavior instead of `v58`'s placeholder `fifo_enabled`
column: when off, the approval **skips the automatic warehouse posting entirely** (no
`warehouse_lot`/`warehouse_transaction` rows opened, no FIFO consumption) and the document is
still marked Approved — the warehouse team then records the movement themselves through the
existing manual **Stock In** (`AddNewInhouse`) / **Stock Out to Customer**
(`AddNewOutcustomer`, which already lets the user manually pick any lot — "auto-allocate" there
is just a convenience button, never an enforced constraint) pages. No new manual-entry feature
needed — it already exists and already supports this.

## Schema changes

1. **`aluria_dev.warehouse_company_setting.auto_stock_in_enabled`** (new, `TINYINT(1) NOT NULL DEFAULT 1`) —
   gates the automatic `warehouse_lot` + `stock_in` posting in `approvePurchaseReceive()`.
2. **`fifo_enabled`** (already added in `v58`, unused until now) — now gates the automatic FIFO
   `stock_out` posting in `approveSalesDelivery()`.

```sql
ALTER TABLE aluria_dev.warehouse_company_setting
  ADD COLUMN auto_stock_in_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER fifo_enabled;
```

Ran idempotently (information_schema guard) against `aluria_dev`, via direct `mysqli` through
`v2/connection/db.php`. No `movira_core_dev` changes.

## Code changes (same session)

- `v2/helpers/warehouse_stock.php`: new `getWarehouseCompanySetting($conn, $company_id)` —
  single read of all three toggles, defaulting every one to `true` when no row exists.
  `purchase-receive/index.php`'s `isQcHoldEnabledForCompany()` now delegates to it instead of
  querying directly.
- `v2/purchase/purchase-receive/index.php`: `approvePurchaseReceive()` — the whole
  lot-opening + `stock_in` posting block (unmatched-product/shortfall audit logs included) is
  now skipped when `auto_stock_in_enabled` is `false`. The `purchase_receive_item_lot` rows
  (what was typed in at receiving) are untouched either way — this only gates whether that
  plan is auto-turned into real `warehouse_lot`/`warehouse_transaction` rows at approval.
- `v2/sales/sales-delivery/index.php`: `approveSalesDelivery()` — the FIFO stock-out loop is
  now skipped the same way when `fifo_enabled` is `false`.
- `v2/warehouse/warehouse-setting/index.php`: `GET`/`PUT` now also read/write
  `auto_stock_in_enabled`.

See `docs/api/warehouse-setting.md` (updated) for the endpoint contract.
