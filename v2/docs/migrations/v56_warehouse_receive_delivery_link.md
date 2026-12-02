# Aluria Schema Addendum — v56: connect Gudang to Penerimaan Barang & Surat Jalan (P0-3)

Closes `docs/AUDIT_EKSPOR_IMPOR_ALURIA.md` P0-3: approving a Purchase Receive now opens a
`warehouse_lot` and posts a `stock_in`; approving a Sales Delivery (Surat Jalan) now posts a
FIFO `stock_out` against existing QC-passed lots. Matching is by exact (trimmed,
case-insensitive) `product_name` against the company's `product` master — P0-6 (items are
still free text, not a `product_id` relation) is **not** fixed here, so an item whose name
doesn't exactly match a product is skipped and noted on the audit log rather than blocking
the approval. A stock shortfall on delivery is handled the same way (best-effort FIFO, no
hard block) since most companies' existing lot data predates this fix and may not reflect
physical stock yet.

Also adds minimal QC hold: a new `warehouse_lot.qc_status` (`pending`/`passed`/`hold`).
`purchase_receive.qc_hold` (set at Penerimaan Barang creation) makes every lot opened by that
receive start at `hold` instead of `passed`; a held lot is excluded from FIFO stock-out until
released via `PATCH /warehouse-lot/{id}/release-qc` (new `warehouse.qc.release` permission —
this key's namespace, `warehouse.qc.*`, was reserved as Coming-Soon back in `v24` and left
unseeded).

`warehouse_transaction` / `warehouse_lot` gain `source_module` + `source_document_id` so
auto-posted rows are traceable back to their receive/delivery, and so a second `approve` call
on the same document (no prior guard against re-approving an already-Approved document) can't
double-post — `assertWarehouseSyncNotAlreadyApplied()` checks this before posting.

## Code

- `v2/helpers/warehouse_stock.php` (new): the shared stock-movement primitives
  (`warehouseLotDelta`, `applyWarehouseLotDelta`, moved verbatim from
  `warehouse-transaction/index.php`) plus `createWarehouseStockMovement`,
  `findProductIdByName`, `assertWarehouseSyncNotAlreadyApplied`, `receiveWarehouseStockIn`,
  `deliverWarehouseStockOutFifo`.
- `v2/warehouse/warehouse-transaction/index.php`: now requires the helper instead of
  declaring those three primitives inline.
- `v2/purchase/purchase-receive/index.php`: `createPurchaseReceive`/`updatePurchaseReceive`
  accept `location_id` (optional) and `qc_hold` (optional bool); `approvePurchaseReceive` now
  guards against re-approval and posts the stock_in inside the same DB transaction as the
  status change.
- `v2/sales/sales-delivery/index.php`: `approveSalesDelivery` now guards against re-approval
  and posts the FIFO stock_out inside the same DB transaction as the status change.
- `v2/warehouse/warehouse-lot/index.php`: new `qc_status` list filter; new
  `PATCH /warehouse-lot/{id}/release-qc`.

## Schema

```sql
ALTER TABLE `{SCHEMA}`.`warehouse_lot`
  ADD COLUMN `qc_status` ENUM('pending','passed','hold') NOT NULL DEFAULT 'passed' AFTER `product_id`,
  ADD COLUMN `source_module` VARCHAR(50) NULL AFTER `qc_status`,
  ADD COLUMN `source_document_id` CHAR(36) NULL AFTER `source_module`,
  ADD INDEX `idx_warehouse_lot_source` (`source_module`, `source_document_id`),
  ADD INDEX `idx_warehouse_lot_qc_status` (`company_id`, `product_id`, `qc_status`);

ALTER TABLE `{SCHEMA}`.`warehouse_transaction`
  ADD COLUMN `source_module` VARCHAR(50) NULL,
  ADD COLUMN `source_document_id` CHAR(36) NULL,
  ADD UNIQUE INDEX `uniq_warehouse_transaction_source` (`company_id`, `source_module`, `source_document_id`);

ALTER TABLE `{SCHEMA}`.`purchase_receive`
  ADD COLUMN `location_id` CHAR(36) NULL AFTER `ship_via_id`,
  ADD COLUMN `qc_hold` TINYINT(1) NOT NULL DEFAULT 0 AFTER `location_id`;
```

(`uniq_warehouse_transaction_source` is safe for existing manual rows: MySQL treats each
`NULL` as distinct for uniqueness, so any number of manually-created rows with
`source_module IS NULL` can coexist.)

### Permission seed (`{CORE_SCHEMA}.app_permission`, Aluria `app_id`)

```sql
INSERT INTO `{CORE_SCHEMA}`.`app_permission` (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, k.permission_key, 'Warehouse', k.label, CONCAT(k.label, ' (', k.permission_key, ')')
FROM (
  SELECT 'warehouse.qc.view' AS permission_key, 'View QC Hold' AS label
  UNION ALL SELECT 'warehouse.qc.release', 'Release QC Hold'
) k
WHERE NOT EXISTS (
  SELECT 1 FROM `{CORE_SCHEMA}`.`app_permission` p WHERE p.app_id = @app_id AND p.permission_key = k.permission_key
);
```

Grant to Business Owner only for now (same default the v53 addendum left for every
ambiguous key with no unambiguous `settings.*` source role to copy from) — broadening to
warehouse/logistics staff roles is a product decision, not resolved here.

## DEV (`aluria_dev` / `movira_core_dev`) — applied 2026-12-02 via `v2/scripts/apply_v56_warehouse_receive_delivery_link.php`

## PROD (`aluria` / `movira_core`) — NOT yet applied

Run the schema SQL above against `aluria` and the permission seed above against
`movira_core` (set `@app_id` to Aluria's app id first, and grant the two new permission
keys to the Business Owner role in each company as needed).
