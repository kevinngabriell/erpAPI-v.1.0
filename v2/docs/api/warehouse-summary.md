# Warehouse Summary API

> **Last updated:** 2026-12-03 WIB
> **Base URL:** `/api/v2/warehouse-summary`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

Backs the 4 stat cards on the Warehouse overview page (Total Barang, Barang Akan Expired,
Barang Masuk, Barang Keluar).

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/warehouse-summary` | Get the authenticated company's warehouse stat-card summary |

---

### GET `/api/v2/warehouse-summary`

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Warehouse summary found",
  "data": {
    "totalItems": 12,
    "expiringItems": 0,
    "receivedItems": 5,
    "issuedItems": 1
  }
}
```

| Field | Description |
|-------|-------------|
| totalItems | Distinct products with a positive `warehouse_lot.end_balance` somewhere in the company. |
| expiringItems | Always `0` — `warehouse_lot` has no `expiry_date` column yet, so there's nothing to count. Not removed from the payload so the frontend keeps a stable shape; the frontend marks this card as not-live rather than implying it's tracked. |
| receivedItems | Count of today's `stock_in` rows in `warehouse_transaction` (same definition as `dashboard.stock_movements_today.view`'s `stock_in`). |
| issuedItems | Count of today's `stock_out` rows in `warehouse_transaction`. |
