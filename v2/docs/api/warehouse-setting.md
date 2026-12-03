# Warehouse Setting API

> **Last updated:** 2026-12-03 WIB (v59)
> **Base URL:** `/api/v2/warehouse-setting`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

Per-company on/off switches for optional warehouse workflow behavior (v58/v59). There is
always exactly one logical setting per company — no `{id}` path segment, no list/pagination.

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/warehouse-setting` | Get the authenticated company's warehouse setting |
| PUT    | `/api/v2/warehouse-setting` | Update it |

---

### GET `/api/v2/warehouse-setting`

Any authenticated user may read this (the frontend needs it to decide whether to show the
QC-hold checkbox at all, not just to gate who can flip it).

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Warehouse setting found",
  "data": {
    "qc_hold_enabled": true,
    "fifo_enabled": true,
    "auto_stock_in_enabled": true
  }
}
```

A company that has never saved a setting gets all three back as `true` (every feature defaults
on — existing behavior is unchanged until a company explicitly opts out).

---

### PUT `/api/v2/warehouse-setting`

Requires the `master.company_setting.manage` permission (same key the Company Setting Menu
module uses — Business Owner only by default per `v53`).

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| qc_hold_enabled | boolean | No | When `false`, every Purchase Receive lot for this company is forced to `qc_hold = false` server-side regardless of what the request sends — the QC-hold workflow is fully disabled, not just hidden in the UI. |
| auto_stock_in_enabled | boolean | No | When `false`, approving a Purchase Receive no longer opens `warehouse_lot`/`warehouse_transaction` rows automatically — the document is still marked Approved, but the warehouse team must record the stock_in themselves through the manual Stock In page. |
| fifo_enabled | boolean | No | When `false`, approving a Sales Delivery (Surat Jalan) no longer draws stock out FIFO automatically — the document is still marked Approved, but the warehouse team must record the stock_out themselves through the manual Stock Out to Customer page (which already supports picking any lot manually). |

At least one of the three fields is required. Omitted fields keep their current value (or the
default, on first write).

#### Response `200 OK`

Same shape as `GET`, reflecting the values after the update.

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "qc_hold_enabled, fifo_enabled or auto_stock_in_enabled is required",
  "data": []
}
```

#### Response `403 Forbidden`

```json
{
  "status_code": 403,
  "status_message": "You do not have permission to manage this master data",
  "data": []
}
```
