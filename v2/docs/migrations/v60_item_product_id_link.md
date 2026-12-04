# Aluria Schema Addendum — v60: link document items to the product master (P0-6)

Closes `docs/AUDIT_EKSPOR_IMPOR_ALURIA.md` P0-6: every document "item" table
(`purchase_order_item`, `purchase_receive_item`, `purchase_invoice_item`,
`sales_order_item`, `sales_sppb_item`, `sales_delivery_item`, `sales_invoice_item`,
`sales_profit_item`) currently stores only a free-text `product_name`, with no
relation back to the `product` master. v56's warehouse auto-sync
(`approvePurchaseReceive()` / `approveSalesDelivery()`) has to fall back to
matching `product_name` by exact (trimmed, case-insensitive) text against
`product.product_name`, which silently skips any item whose text doesn't match.

This addendum adds a nullable `product_id CHAR(36)` column (+ index) to all 8
item tables. It is purely additive and backward compatible:

- `product_id` is optional on every create/update item payload. When a client
  sends it, the backend validates the product exists for this company and
  overwrites the item's `product_name` with the master's current name (so the
  stored snapshot always matches the resolved product, not arbitrary client
  text) rather than trusting both fields independently.
- When omitted (or on existing rows created before this migration), the item
  behaves exactly as before — free-text `product_name`, `product_id` NULL.
- `approvePurchaseReceive()` / `approveSalesDelivery()` now prefer
  `item.product_id` when set, and only fall back to the existing
  `findProductIdByName()` text-match when it's NULL (legacy/unmigrated rows).

Not fixed here: backfilling `product_id` on existing rows (a separate,
read-only matching report — `v2/scripts/report_v60_legacy_product_name_matches.php`
— counts how many legacy rows would resolve unambiguously, ambiguously, or not
at all, but performs no writes; any backfill is a follow-up decision). The
`product` master itself is unchanged.

## Code

- `v2/purchase/purchase-order/index.php`: `createPurchaseOrder()` accepts
  optional `items[].product_id`; `getDetailPurchaseOrder()` returns it
  (already covered by `SELECT poi.*`).
- `v2/purchase/purchase-receive/index.php`: `createPurchaseReceive()` accepts
  optional `items[].product_id`; `approvePurchaseReceive()` prefers
  `item.product_id` over `findProductIdByName()` when set.
- `v2/purchase/purchase-invoice/index.php`: `createPurchaseInvoice()` accepts
  optional `items[].product_id`.
- `v2/sales/sales-order/index.php`: `createSalesOrder()` accepts optional
  `items[].product_id`.
- `v2/sales/sales-sppb/index.php`: `createSalesSppb()` and `updateSalesSppb()`
  (which rewrites items on update) both accept optional `items[].product_id`.
- `v2/sales/sales-delivery/index.php`: `createSalesDelivery()` accepts optional
  `items[].product_id`; `approveSalesDelivery()` prefers `item.product_id` over
  `findProductIdByName()` when set.
- `v2/sales/sales-invoice/index.php`: `createSalesInvoice()` accepts optional
  `items[].product_id`.
- `v2/sales/sales-profit/index.php`: `createSalesProfit()` and
  `updateSalesProfit()` (which rewrites items on update) both accept optional
  `items[].product_id`.
- `v2/scripts/report_v60_legacy_product_name_matches.php` (new): read-only dry
  run reporting, per table, how many `product_id IS NULL` rows would match the
  company's `product` master exactly once, ambiguously, or not at all.

## Schema

```sql
ALTER TABLE `{SCHEMA}`.`purchase_order_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_purchase_order_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`purchase_receive_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_purchase_receive_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`purchase_invoice_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_purchase_invoice_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`sales_order_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_sales_order_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`sales_sppb_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_sales_sppb_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`sales_delivery_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_sales_delivery_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`sales_invoice_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_sales_invoice_item_product_id` (`product_id`);

ALTER TABLE `{SCHEMA}`.`sales_profit_item`
  ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`,
  ADD INDEX `idx_sales_profit_item_product_id` (`product_id`);
```

No `{CORE_SCHEMA}` changes and no permission seed in this addendum.

## DEV (`aluria_dev` / `movira_core_dev`) — applied 2026-12-04 via `v2/scripts/apply_v60_item_product_id_link.php`

## PROD (`aluria` / `movira_core`) — NOT yet applied

Run the schema SQL above against `aluria`. No permission or core-schema changes
are needed for this addendum.
