<?php

// Shared stock-movement logic used both by the manual Warehouse Transaction
// endpoint (v2/warehouse/warehouse-transaction/index.php) and by the automatic
// hooks fired when a Purchase Receive or Sales Delivery is approved (P0-3 fix:
// "Gudang tidak tersambung ke Penerimaan Barang dan Surat Jalan").

const WAREHOUSE_TRANSACTION_TYPES = ['stock_in', 'stock_out', 'adjustment', 'transfer'];

// Per-company on/off switches (v58/v59). No row means every default is on, so
// a company's behavior never changes until it explicitly opts out.
function getWarehouseCompanySetting($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT qc_hold_enabled, fifo_enabled, auto_stock_in_enabled
        FROM " . APP_SCHEMA . ".warehouse_company_setting WHERE company_id = '$company_id' LIMIT 1");
    $row = $result && mysqli_num_rows($result) > 0 ? mysqli_fetch_assoc($result) : null;
    return [
        'qc_hold_enabled'       => $row ? (bool)(int)$row['qc_hold_enabled'] : true,
        'fifo_enabled'          => $row ? (bool)(int)$row['fifo_enabled'] : true,
        'auto_stock_in_enabled' => $row ? (bool)(int)($row['auto_stock_in_enabled'] ?? 1) : true,
    ];
}

// stock_in/stock_out apply a fixed sign to a positive quantity; adjustment/
// transfer apply the caller-supplied quantity as-is (already signed) — a
// transfer is just two items in one transaction, a negative entry at the
// source lot and a positive entry at the destination lot.
function warehouseLotDelta(string $transaction_type, string $quantity): string {
    return match ($transaction_type) {
        'stock_in'  => ltrim($quantity, '-'),
        'stock_out' => bcmul(ltrim($quantity, '-'), '-1', 2),
        default     => $quantity,
    };
}

function applyWarehouseLotDelta($conn, $warehouse_lot_id, string $delta, $username, $company_id) {
    $warehouse_lot_id_sql = mysqli_real_escape_string($conn, $warehouse_lot_id);
    $now                  = date('Y-m-d H:i:s');

    $lot_result = mysqli_query($conn, "SELECT product_id, location_id FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE id = '$warehouse_lot_id_sql' AND company_id = '$company_id' LIMIT 1");
    $lot        = $lot_result ? mysqli_fetch_assoc($lot_result) : null;
    if (!$lot) return null;

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot
        SET end_balance = end_balance + ($delta), updated_by = '$username', updated_at = '$now'
        WHERE id = '$warehouse_lot_id_sql' AND company_id = '$company_id' AND end_balance + ($delta) >= 0");
    if (mysqli_affected_rows($conn) === 0) {
        throw new Exception("Insufficient stock for lot $warehouse_lot_id");
    }

    return $lot;
}

// Generic "post a stock movement" used by both the manual endpoint and the
// automatic hooks below. $items: [['warehouse_lot_id', 'product_id', 'quantity'], ...].
// $source_module/$source_document_id tag auto-generated transactions (e.g.
// 'purchase_receive' / the receive id) so they're traceable and so a repeat
// approve() never double-posts (see assertNotAlreadySynced()).
function createWarehouseStockMovement($conn, $company_id, $username, $transaction_date, $transaction_type, $items, $source_module = null, $source_document_id = null, $notes = null, $customer_id = null) {
    if (!in_array($transaction_type, WAREHOUSE_TRANSACTION_TYPES, true)) {
        throw new Exception('transaction_type must be one of ' . implode(', ', WAREHOUSE_TRANSACTION_TYPES));
    }
    if (empty($items)) return null;

    $transaction_date_sql   = mysqli_real_escape_string($conn, $transaction_date);
    $transaction_type_sql   = mysqli_real_escape_string($conn, $transaction_type);
    $source_module_sql      = $source_module !== null ? "'" . mysqli_real_escape_string($conn, $source_module) . "'" : 'NULL';
    $source_document_id_sql = $source_document_id !== null ? "'" . mysqli_real_escape_string($conn, $source_document_id) . "'" : 'NULL';
    $notes_sql               = $notes !== null && trim($notes) !== '' ? "'" . mysqli_real_escape_string($conn, $notes) . "'" : 'NULL';
    $customer_id_sql         = $customer_id !== null ? "'" . mysqli_real_escape_string($conn, $customer_id) . "'" : 'NULL';

    $warehouse_transaction_id = generateUUID();
    $now                      = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_transaction
            (id, company_id, transaction_date, transaction_type, customer_id, notes, source_module, source_document_id, created_by, created_at)
            VALUES ('$warehouse_transaction_id', '$company_id', '$transaction_date_sql', '$transaction_type_sql', $customer_id_sql, $notes_sql, $source_module_sql, $source_document_id_sql, '$username', '$now')";
    if (!mysqli_query($conn, $sql)) {
        throw new Exception(mysqli_error($conn));
    }

    $touched_lot_pairs = [];

    foreach ($items as $item) {
        $item_id          = generateUUID();
        $warehouse_lot_id = mysqli_real_escape_string($conn, $item['warehouse_lot_id']);
        $product_id       = mysqli_real_escape_string($conn, $item['product_id']);
        $quantity          = mysqli_real_escape_string($conn, (string)$item['quantity']);

        $item_sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_transaction_item
                     (id, warehouse_transaction_id, warehouse_lot_id, product_id, quantity, created_by, created_at)
                     VALUES ('$item_id', '$warehouse_transaction_id', '$warehouse_lot_id', '$product_id', $quantity, '$username', '$now')";
        if (!mysqli_query($conn, $item_sql)) {
            throw new Exception(mysqli_error($conn));
        }

        $delta = warehouseLotDelta($transaction_type, $quantity);
        $lot   = applyWarehouseLotDelta($conn, $warehouse_lot_id, $delta, $username, $company_id);
        if ($lot) {
            $touched_lot_pairs[$lot['product_id'] . '|' . $lot['location_id']] = $lot;
        }
    }

    foreach ($touched_lot_pairs as $lot) {
        checkReorderPointAndNotify($conn, $company_id, $lot['product_id'], $lot['location_id'], $username);
    }

    return $warehouse_transaction_id;
}

// Best-effort match: items on PO/SO-derived documents are still free-text
// product_name (P0-6, not fixed here), so this is the closest we can get
// without that refactor. Exact (trimmed, case-insensitive) match within the
// company's product master.
function findProductIdByName($conn, $company_id, $product_name) {
    $name_sql = mysqli_real_escape_string($conn, trim($product_name));
    if ($name_sql === '') return null;
    $result = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".product
        WHERE company_id = '$company_id' AND LOWER(TRIM(product_name)) = LOWER('$name_sql') AND deleted_at IS NULL LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return $row ? $row['id'] : null;
}

// A document can only be approved once in the happy path, but approve*() has
// no "already approved" guard today — without this, re-approving would post
// the stock movement twice. Call before flipping status to Approved.
function assertWarehouseSyncNotAlreadyApplied($conn, $company_id, $source_module, $source_document_id) {
    $source_module_sql      = mysqli_real_escape_string($conn, $source_module);
    $source_document_id_sql = mysqli_real_escape_string($conn, $source_document_id);
    $result = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = '$company_id' AND source_module = '$source_module_sql' AND source_document_id = '$source_document_id_sql' AND deleted_at IS NULL LIMIT 1");
    return !($result && mysqli_num_rows($result) > 0);
}

// Opens a brand-new, empty (0-balance) lot at the given location — on its own,
// not yet posted as any stock movement. Split out from receiveWarehouseStockIn()
// so a document with several LOT rows (several of these) can still post exactly
// ONE warehouse_transaction for all of them together — warehouse_transaction has
// a UNIQUE(company_id, source_module, source_document_id), so one source
// document can only ever own a single transaction row, no matter how many LOTs
// it opens. $qc_status: 'passed' makes the stock immediately available; 'hold'
// quarantines it until released via PATCH /warehouse-lot/{id}/release-qc
// (warehouse.qc.release).
function createWarehouseLotRecord($conn, $company_id, $username, $product_id, $location_id, $lot_date, $qc_status, $source_module, $source_document_id, $lot_number = null) {
    $warehouse_lot_id = generateUUID();
    $now              = date('Y-m-d H:i:s');
    $location_id_sql  = $location_id ? "'" . mysqli_real_escape_string($conn, $location_id) . "'" : 'NULL';
    $product_id_sql   = mysqli_real_escape_string($conn, $product_id);
    $lot_date_sql      = mysqli_real_escape_string($conn, $lot_date);
    $qc_status_sql     = mysqli_real_escape_string($conn, $qc_status);
    $lot_number_sql    = ($lot_number !== null && trim((string)$lot_number) !== '') ? "'" . mysqli_real_escape_string($conn, trim((string)$lot_number)) . "'" : 'NULL';

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_lot
            (id, company_id, location_id, product_id, lot_number, lot_date, beginning_balance, end_balance, qc_status, source_module, source_document_id, created_by, created_at)
            VALUES ('$warehouse_lot_id', '$company_id', $location_id_sql, '$product_id_sql', $lot_number_sql, '$lot_date_sql', 0, 0, '$qc_status_sql', '" . mysqli_real_escape_string($conn, $source_module) . "', '" . mysqli_real_escape_string($conn, $source_document_id) . "', '$username', '$now')";
    if (!mysqli_query($conn, $sql)) {
        throw new Exception(mysqli_error($conn));
    }

    return $warehouse_lot_id;
}

// Convenience wrapper for the single-lot case: opens one lot and immediately
// posts a stock_in for it as its own transaction. Do NOT call this more than
// once for the same $source_module/$source_document_id (see the UNIQUE
// constraint note above) — for multiple LOTs on one document, call
// createWarehouseLotRecord() per LOT instead and post them together with a
// single createWarehouseStockMovement() call.
function receiveWarehouseStockIn($conn, $company_id, $username, $product_id, $location_id, $quantity, $lot_date, $qc_status, $source_module, $source_document_id, $notes = null, $lot_number = null) {
    if ((float)$quantity <= 0) return null;

    $warehouse_lot_id = createWarehouseLotRecord($conn, $company_id, $username, $product_id, $location_id, $lot_date, $qc_status, $source_module, $source_document_id, $lot_number);

    createWarehouseStockMovement(
        $conn, $company_id, $username, $lot_date, 'stock_in',
        [['warehouse_lot_id' => $warehouse_lot_id, 'product_id' => $product_id, 'quantity' => $quantity]],
        $source_module, $source_document_id, $notes
    );

    return $warehouse_lot_id;
}

// FIFO consumption across existing, QC-passed lots — hooked into Sales
// Delivery approval. Best-effort: if available stock is short, it consumes
// what exists and reports the shortfall rather than blocking the approval
// (the warehouse side of this document may simply never have been synced
// before this fix shipped). Returns ['consumed' => float, 'shortfall' => float].
function deliverWarehouseStockOutFifo($conn, $company_id, $username, $product_id, $quantity, $transaction_date, $source_module, $source_document_id, $notes = null) {
    $remaining = (float)$quantity;
    if ($remaining <= 0) return ['consumed' => 0.0, 'shortfall' => 0.0];

    $product_id_sql = mysqli_real_escape_string($conn, $product_id);
    $lots_result = mysqli_query($conn, "SELECT id, end_balance FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = '$company_id' AND product_id = '$product_id_sql' AND qc_status = 'passed' AND end_balance > 0 AND deleted_at IS NULL
        ORDER BY lot_date ASC, created_at ASC");
    $lots = $lots_result ? mysqli_fetch_all($lots_result, MYSQLI_ASSOC) : [];

    $items = [];
    foreach ($lots as $lot) {
        if ($remaining <= 0) break;
        $available = (float)$lot['end_balance'];
        if ($available <= 0) continue;
        $take = min($available, $remaining);
        $items[] = ['warehouse_lot_id' => $lot['id'], 'product_id' => $product_id, 'quantity' => $take];
        $remaining -= $take;
    }

    if (!empty($items)) {
        createWarehouseStockMovement($conn, $company_id, $username, $transaction_date, 'stock_out', $items, $source_module, $source_document_id, $notes);
    }

    return ['consumed' => (float)$quantity - $remaining, 'shortfall' => max(0.0, $remaining)];
}
