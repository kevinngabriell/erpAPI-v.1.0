# Aluria Schema Addendum — v58: per-company toggle for QC hold

QA feedback on P0-3 (see `docs/TEST_SCENARIOS_P0-3_WAREHOUSE_SYNC.md` §A/§C): not every
company wants the QC hold workflow — some have no QC process at all and just want every
received lot immediately sellable. v56/v57 made QC hold/release a hard-wired feature for
every company. This adds a per-company on/off switch, defaulting to **on** so existing
behavior is unchanged for everyone until a company explicitly turns it off.

`fifo_enabled` is added to the same table for symmetry (the FIFO stock-out ordering is also
company-specific per QA feedback), but is **schema-only in this pass** — `deliverWarehouseStockOutFifo()`
is not wired to read it yet, because disabling FIFO has no defined alternative behavior
(Sales Delivery has no manual per-lot selection UI/API at all today — see
`sales/sales-delivery/index.php`). Wiring it needs that manual-allocation feature built first;
tracked as a follow-up, not done here.

## Schema changes

1. **`aluria_dev.warehouse_company_setting`** (new table) — one row per company, created
   lazily on first `PUT`. A missing row means "all defaults" (`qc_hold_enabled = 1`,
   `fifo_enabled = 1`), so reads never need to insert a row.
   ```sql
   CREATE TABLE aluria_dev.warehouse_company_setting (
       company_id VARCHAR(50) NOT NULL PRIMARY KEY,
       qc_hold_enabled TINYINT(1) NOT NULL DEFAULT 1,
       fifo_enabled TINYINT(1) NOT NULL DEFAULT 1,
       created_by VARCHAR(50) NOT NULL,
       created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       updated_by VARCHAR(50) NULL,
       updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
   ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
   ```

Ran idempotently (information_schema guard, matching `v56`/`v57`) against `aluria_dev`,
via direct `mysqli` through `v2/connection/db.php`.

No `movira_core_dev` (CORE_SCHEMA) changes — reuses the existing `master.company_setting.manage`
permission key (already seeded, Business Owner only per `v53`) for the write side; no new
permission key needed.

## Code changes (same session)

- `v2/warehouse/warehouse-setting/index.php` (new): `GET` (any authenticated user — the FE
  needs this to decide whether to show the QC-hold checkbox at all) returns
  `{ qc_hold_enabled, fifo_enabled }`, defaulting to `true`/`true` when no row exists. `PUT`
  upserts (gated on `master.company_setting.manage`), accepts either field independently.
- `v2/purchase/purchase-receive/index.php`: `validateAndBuildPurchaseReceiveLots()` now reads
  the company's `qc_hold_enabled` once and forces every lot's `qc_hold` to `false` when it's
  off, regardless of what the request sent — so a disabled company can never end up with a
  held lot even if an older/unaware client still sends `qc_hold: true`.
- `v2/docs/api/warehouse-setting.md` (new): request/response shapes for the new endpoint.

See `docs/api/warehouse-setting.md` for the endpoint contract.
