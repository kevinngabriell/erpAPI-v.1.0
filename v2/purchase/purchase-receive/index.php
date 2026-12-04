<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/word_export.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';

use PhpOffice\PhpWord\PhpWord;

// Validates and normalizes items[].lots[] for one receive item. When $lots_input
// is empty/absent, falls back to a single implicit lot covering the whole item
// quantity (backward-compatible with the pre-split API shape), using
// $default_qc_hold (the document-level qc_hold) as its QC state. When lots are
// given, their quantities must sum exactly to $item_quantity — otherwise stock
// posted at approve time silently wouldn't match what was actually received.
// $qc_hold_enabled is the company's warehouse-setting toggle (v58) — when false,
// every row is forced to qc_hold = 0 regardless of what the request sent, so a
// company that turned QC hold off can never end up with a held lot even via an
// older/unaware client that still sends qc_hold: true.
function validateAndBuildPurchaseReceiveLots($lots_input, $item_quantity, $default_qc_hold, $qc_hold_enabled = true) {
    $rows = [];
    if (is_array($lots_input) && count($lots_input) > 0) {
        $sum = '0';
        foreach ($lots_input as $lot) {
            if (!isset($lot['quantity']) || (float)$lot['quantity'] <= 0) {
                throw new Exception('items.lots.quantity must be greater than 0');
            }
            $qty = (string)$lot['quantity'];
            $sum = bcadd($sum, $qty, 3);
            $rows[] = [
                'lot_number' => (isset($lot['lot_number']) && trim((string)$lot['lot_number']) !== '') ? trim((string)$lot['lot_number']) : null,
                'quantity'   => $qty,
                'qc_hold'    => ($qc_hold_enabled && !empty($lot['qc_hold'])) ? 1 : 0,
            ];
        }
        if (bccomp($sum, (string)$item_quantity, 3) !== 0) {
            throw new Exception("items.lots quantity total ($sum) must equal item quantity ($item_quantity)");
        }
    } else {
        $rows[] = ['lot_number' => null, 'quantity' => (string)$item_quantity, 'qc_hold' => ($qc_hold_enabled && !empty($default_qc_hold)) ? 1 : 0];
    }
    return $rows;
}

// Reads the company's QC-hold toggle (warehouse_company_setting, v58). No row
// means the default — enabled — so every company's behavior is unchanged until
// they explicitly turn it off.
function isQcHoldEnabledForCompany($conn, $company_id) {
    return getWarehouseCompanySetting($conn, $company_id)['qc_hold_enabled'];
}

function insertPurchaseReceiveItemLots($conn, $purchase_receive_item_id, $rows, $username, $now) {
    foreach ($rows as $row) {
        $id             = generateUUID();
        $lot_number_sql = $row['lot_number'] !== null ? "'" . mysqli_real_escape_string($conn, $row['lot_number']) . "'" : 'NULL';
        $quantity_sql   = mysqli_real_escape_string($conn, (string)$row['quantity']);
        $qc_hold_sql    = $row['qc_hold'] ? 1 : 0;

        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive_item_lot
                (id, purchase_receive_item_id, lot_number, quantity, qc_hold, created_by, created_at)
                VALUES ('$id', '$purchase_receive_item_id', $lot_number_sql, $quantity_sql, $qc_hold_sql, '$username', '$now')";
        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }
    }
}

function getPurchaseReceiveItemLots($conn, $purchase_receive_item_id) {
    $purchase_receive_item_id = mysqli_real_escape_string($conn, $purchase_receive_item_id);
    $result = mysqli_query($conn, "SELECT id, lot_number, quantity, qc_hold FROM " . APP_SCHEMA . ".purchase_receive_item_lot
            WHERE purchase_receive_item_id = '$purchase_receive_item_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

function getPurchaseStatusIdByName($conn, $status_name) {
    $status_name = mysqli_real_escape_string($conn, $status_name);
    $result = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".purchase_status WHERE status_name = '$status_name' AND deleted_at IS NULL LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return $row ? $row['id'] : null;
}

function getAllPurchaseReceives($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "pr.company_id = '$company_id' AND pr.deleted_at IS NULL";
    if ($search) {
        $where .= " AND po.po_display_number LIKE '%$search%' ESCAPE '\\\\'";
    }
    if (isset($params['purchase_order_id']) && trim($params['purchase_order_id']) !== '') {
        $purchase_order_id = mysqli_real_escape_string($conn, $params['purchase_order_id']);
        $where .= " AND pr.purchase_order_id = '$purchase_order_id'";
    }
    if (isset($params['supplier_id']) && trim($params['supplier_id']) !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $params['supplier_id']);
        $where .= " AND pr.supplier_id = '$supplier_id'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND pr.status_id = '$status_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND pr.receiving_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND pr.receiving_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".purchase_receive pr LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON pr.purchase_order_id = po.id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pr.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";

    $result       = mysqli_query($conn, "SELECT pr.*, po.po_display_number, s.supplier_name, sv.ship_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY pr.created_at DESC " . sqlLimitClause($paging));
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase receives found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Purchase receives found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createPurchaseReceive($conn, $input, $username, $company_id) {
    $required = ['purchase_order_id', 'supplier_id', 'receiving_date', 'ship_date', 'ship_via_id', 'items'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!is_array($input['items']) || count($input['items']) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }

    $qc_hold_enabled = isQcHoldEnabledForCompany($conn, $company_id);
    $qc_hold = ($qc_hold_enabled && !empty($input['qc_hold'])) ? 1 : 0;

    foreach ($input['items'] as $item) {
        $item_required = ['product_name', 'quantity', 'packaging_size', 'unit_price'];
        foreach ($item_required as $field) {
            if (!isset($item[$field]) || (is_string($item[$field]) && trim($item[$field]) === '')) {
                jsonResponse(400, "items.$field is required");
                return;
            }
        }
        try {
            validateAndBuildPurchaseReceiveLots($item['lots'] ?? null, $item['quantity'], $qc_hold, $qc_hold_enabled);
        } catch (Exception $e) {
            jsonResponse(400, $e->getMessage());
            return;
        }
        if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
            $product_id_check = mysqli_real_escape_string($conn, $item['product_id']);
            $product_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id_check' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($product_check) === 0) {
                jsonResponse(404, 'Product not found');
                return;
            }
        }
    }

    $purchase_order_id = mysqli_real_escape_string($conn, $input['purchase_order_id']);
    $supplier_id        = mysqli_real_escape_string($conn, $input['supplier_id']);
    $receiving_date     = mysqli_real_escape_string($conn, $input['receiving_date']);
    $ship_date          = mysqli_real_escape_string($conn, $input['ship_date']);
    $ship_via_id        = mysqli_real_escape_string($conn, $input['ship_via_id']);

    // Where received stock lands once approved, and whether it should be
    // quarantined for QC first (P0-3) — both optional, resolved at approve time.
    $location_id_sql = 'NULL';
    if (isset($input['location_id']) && trim($input['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $input['location_id']);
        $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$location_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($location_check) === 0) {
            jsonResponse(404, 'Warehouse location not found');
            return;
        }
        $location_id_sql = "'$location_id'";
    }

    $po_check = mysqli_query($conn, "SELECT po_display_number FROM " . APP_SCHEMA . ".purchase_order WHERE id = '$purchase_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($po_check) === 0) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }
    $po_display_number = mysqli_fetch_assoc($po_check)['po_display_number'];

    $status_id = getPurchaseStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default purchase status "Draft" is not configured');
        return;
    }

    $purchase_receive_id = generateUUID();
    $now                 = date('Y-m-d H:i:s');

    $conn->begin_transaction();
    try {
        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive
                (id, company_id, purchase_order_id, supplier_id, receiving_date, ship_date, ship_via_id, location_id, qc_hold, status_id, created_by, created_at)
                VALUES ('$purchase_receive_id', '$company_id', '$purchase_order_id', '$supplier_id', '$receiving_date', '$ship_date', '$ship_via_id', $location_id_sql, $qc_hold, '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['items'] as $item) {
            $item_id        = generateUUID();
            $product_name   = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity       = mysqli_real_escape_string($conn, (string)$item['quantity']);
            $packaging_size = mysqli_real_escape_string($conn, (string)$item['packaging_size']);
            $unit_price     = mysqli_real_escape_string($conn, (string)$item['unit_price']);
            $vat            = isset($item['vat']) && $item['vat'] !== '' ? mysqli_real_escape_string($conn, (string)$item['vat']) : '0';
            $total          = isset($item['total']) && $item['total'] !== '' ? mysqli_real_escape_string($conn, (string)$item['total']) : bcadd(roundMoneyHalfUp(bcmul($quantity, $unit_price, 6), 2), $vat, 2);

            // product_id is optional; when provided it was already validated against
            // this company's product master above, and the item's product_name is
            // overwritten with the master's current name so the stored snapshot
            // always matches the resolved product (P0-6).
            $product_id_sql = 'NULL';
            if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
                $product_id_val = mysqli_real_escape_string($conn, $item['product_id']);
                $product_row = mysqli_query($conn, "SELECT product_name FROM " . APP_SCHEMA . ".product WHERE id = '$product_id_val' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
                $product_row = $product_row ? mysqli_fetch_assoc($product_row) : null;
                if ($product_row) {
                    $product_name    = mysqli_real_escape_string($conn, $product_row['product_name']);
                    $product_id_sql  = "'$product_id_val'";
                }
            }

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive_item
                         (id, purchase_receive_id, product_name, product_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                         VALUES ('$item_id', '$purchase_receive_id', '$product_name', $product_id_sql, $quantity, $packaging_size, $unit_price, $vat, $total, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }

            $lot_rows = validateAndBuildPurchaseReceiveLots($item['lots'] ?? null, $quantity, $qc_hold, $qc_hold_enabled);
            insertPurchaseReceiveItemLots($conn, $item_id, $lot_rows, $username, $now);
        }

        insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'created', $username);

        $conn->commit();

        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'purchase_receive',
            'source_document_id' => $purchase_receive_id,
            'title'              => 'Purchase Receive Menunggu Approval',
            'body'               => "Dokumen Purchase Receive untuk PO *$po_display_number* tanggal $receiving_date membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'purchase_receive'),
        ]);

        jsonResponse(201, 'Purchase receive created successfully', ['purchase_receive_id' => $purchase_receive_id]);
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to create purchase receive', safeErrorResponse($e));
    }
}

function getDetailPurchaseReceive($conn, $purchase_receive_id, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $from   = APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pr.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";
    $result = mysqli_query($conn, "SELECT pr.*, po.po_display_number, s.supplier_name, sv.ship_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }

    $purchase_receive = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $items_result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL ORDER BY pri.created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];
    foreach ($items as &$item) {
        $item['lots'] = getPurchaseReceiveItemLots($conn, $item['id']);
    }
    unset($item);
    $purchase_receive['items'] = $items;

    jsonResponse(200, 'Purchase receive found', $purchase_receive);
}

function updatePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive WHERE id = '$purchase_receive_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }

    $updates = [];

    $string_fields = ['supplier_id', 'ship_via_id'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    $date_fields = ['receiving_date', 'ship_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            $val = mysqli_real_escape_string($conn, $input[$field]);
            $updates[] = "$field = '$val'";
        }
    }

    if (array_key_exists('location_id', $input)) {
        $val = trim((string)$input['location_id']);
        if ($val === '') {
            $updates[] = "location_id = NULL";
        } else {
            $val = mysqli_real_escape_string($conn, $val);
            $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$val' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($location_check) === 0) {
                jsonResponse(404, 'Warehouse location not found');
                return;
            }
            $updates[] = "location_id = '$val'";
        }
    }

    if (isset($input['qc_hold'])) {
        $qc_hold_enabled = isQcHoldEnabledForCompany($conn, $company_id);
        $updates[] = "qc_hold = " . (($qc_hold_enabled && !empty($input['qc_hold'])) ? 1 : 0);
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive SET " . implode(', ', $updates) . " WHERE id = '$purchase_receive_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Purchase receive updated successfully');
    } else {
        jsonResponse(500, 'Failed to update purchase receive', safeDbError($conn));
    }
}

function deletePurchaseReceive($conn, $purchase_receive_id, $username, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive WHERE id = '$purchase_receive_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item 
        SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' 
        WHERE purchase_receive_id = '$purchase_receive_id' AND deleted_at IS NULL");

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive 
        SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' 
        WHERE id = '$purchase_receive_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Purchase receive deleted successfully');
    } else {
        jsonResponse(500, 'Failed to delete purchase receive', safeDbError($conn));
    }
}

function approvePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);
    $check = mysqli_query($conn, "SELECT pr.created_by, pr.location_id, pr.qc_hold, pr.receiving_date, ps.status_name, po.po_display_number
            FROM " . APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }
    $purchase_receive = mysqli_fetch_assoc($check);

    if ($purchase_receive['status_name'] === 'Approved') {
        jsonResponse(400, 'Purchase receive is already approved');
        return;
    }

    $status_id = getPurchaseStatusIdByName($conn, 'Approved');
    if (!$status_id) {
        jsonResponse(500, 'Purchase status "Approved" is not configured');
        return;
    }

    $now   = date('Y-m-d H:i:s');
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    $conn->begin_transaction();
    try {
        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive
                SET status_id = '$status_id', approved_by = '$username', approved_at = '$now', updated_by = '$username', updated_at = '$now'
                WHERE id = '$purchase_receive_id' AND company_id = '$company_id'")) {
            throw new Exception(mysqli_error($conn));
        }

        // P0-3: approving a receive normally opens warehouse lots and posts a
        // stock_in automatically — items only match product-by-name (P0-6
        // is a separate, unresolved gap), so unmatched items are skipped and
        // noted in the audit log rather than blocking the approval. v59: a
        // company can turn this off and post the stock_in itself afterward
        // through the manual Stock In page instead.
        if (getWarehouseCompanySetting($conn, $company_id)['auto_stock_in_enabled']) {
            if (!assertWarehouseSyncNotAlreadyApplied($conn, $company_id, 'purchase_receive', $purchase_receive_id)) {
                throw new Exception('Warehouse stock for this receive was already posted');
            }

            $items_result = mysqli_query($conn, "SELECT id, product_name, product_id, quantity FROM " . APP_SCHEMA . ".purchase_receive_item
                    WHERE purchase_receive_id = '$purchase_receive_id' AND deleted_at IS NULL");
            $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

            // Each PO item line can be split across several physical LOTs (e.g.
            // 1000kg arriving as 10 x 100kg drums, each with its own supplier
            // batch number and its own QC outcome). warehouse_transaction has a
            // UNIQUE(company_id, source_module, source_document_id), so this
            // document can only ever own ONE transaction row — every LOT opened
            // here is posted as one line item of that single transaction, not as
            // separate transactions per LOT (or per item).
            $unmatched        = [];
            $stock_in_items   = [];
            foreach ($items as $item) {
                // P0-6: prefer the item's own product_id when set; only fall back to
                // the legacy product_name text-match for rows created before v60.
                $product_id = $item['product_id'] ?: findProductIdByName($conn, $company_id, $item['product_name']);
                if (!$product_id) {
                    $unmatched[] = $item['product_name'];
                    continue;
                }

                $lots = getPurchaseReceiveItemLots($conn, $item['id']);
                foreach ($lots as $lot) {
                    $qc_status        = !empty($lot['qc_hold']) ? 'hold' : 'passed';
                    $warehouse_lot_id = createWarehouseLotRecord(
                        $conn, $company_id, $username, $product_id, $purchase_receive['location_id'],
                        $purchase_receive['receiving_date'], $qc_status, 'purchase_receive', $purchase_receive_id,
                        $lot['lot_number']
                    );
                    if ((float)$lot['quantity'] > 0) {
                        $stock_in_items[] = ['warehouse_lot_id' => $warehouse_lot_id, 'product_id' => $product_id, 'quantity' => $lot['quantity']];
                    }
                }
            }

            if (!empty($stock_in_items)) {
                createWarehouseStockMovement(
                    $conn, $company_id, $username, $purchase_receive['receiving_date'], 'stock_in',
                    $stock_in_items, 'purchase_receive', $purchase_receive_id,
                    "Purchase Receive {$purchase_receive['po_display_number']}"
                );
            }

            if (!empty($unmatched)) {
                insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'warehouse_sync_partial', $username,
                    'Produk tidak ditemukan di master produk, stok tidak otomatis bertambah untuk: ' . implode(', ', $unmatched));
            }
        } else {
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'warehouse_sync_skipped', $username,
                'Stok masuk otomatis dimatikan untuk perusahaan ini — input stok secara manual lewat Stock In.');
        }

        insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'approved', $username, $notes);
        invalidateApprovalTokens($conn, 'purchase_receive', $purchase_receive_id);

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to approve purchase receive', safeErrorResponse($e));
        return;
    }

    $approver_name = resolveDisplayName($conn, $username);
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_approved',
        'source_module'      => 'purchase_receive',
        'source_document_id' => $purchase_receive_id,
        'title'              => 'Purchase Receive Disetujui',
        'body'               => "Dokumen Purchase Receive untuk PO *{$purchase_receive['po_display_number']}* telah *disetujui* oleh $approver_name.",
        'created_by'         => $username,
        'recipients'         => [$purchase_receive['created_by']],
    ]);

    jsonResponse(200, 'Purchase receive approved successfully');
}

function rejectPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);
    $check = mysqli_query($conn, "SELECT pr.created_by, po.po_display_number FROM " . APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id
            WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }
    $purchase_receive = mysqli_fetch_assoc($check);

    $status_id = getPurchaseStatusIdByName($conn, 'Rejected');
    if (!$status_id) {
        jsonResponse(500, 'Purchase status "Rejected" is not configured');
        return;
    }

    $now   = date('Y-m-d H:i:s');
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive
            SET status_id = '$status_id', updated_by = '$username', updated_at = '$now'
            WHERE id = '$purchase_receive_id' AND company_id = '$company_id'")) {
        insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'rejected', $username, $notes);
        invalidateApprovalTokens($conn, 'purchase_receive', $purchase_receive_id);

        $rejector_name = resolveDisplayName($conn, $username);
        $reason_text   = $notes ? " Alasan: $notes." : '';
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_rejected',
            'source_module'      => 'purchase_receive',
            'source_document_id' => $purchase_receive_id,
            'title'              => 'Purchase Receive Ditolak',
            'body'               => "Dokumen Purchase Receive untuk PO *{$purchase_receive['po_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
            'created_by'         => $username,
            'recipients'         => [$purchase_receive['created_by']],
        ]);

        jsonResponse(200, 'Purchase receive rejected successfully');
    } else {
        jsonResponse(500, 'Failed to reject purchase receive', safeDbError($conn));
    }
}

function revisePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);
    $check = mysqli_query($conn, "SELECT ps.status_name FROM " . APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }

    $purchase_receive = mysqli_fetch_assoc($check);
    if ($purchase_receive['status_name'] !== 'Rejected') {
        jsonResponse(400, 'Only rejected purchase receives can be revised');
        return;
    }

    $status_id = getPurchaseStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default purchase status "Draft" is not configured');
        return;
    }

    $now   = date('Y-m-d H:i:s');
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive
            SET status_id = '$status_id', updated_by = '$username', updated_at = '$now'
            WHERE id = '$purchase_receive_id' AND company_id = '$company_id'")) {
        insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'revised', $username, $notes);
        jsonResponse(200, 'Purchase receive revised successfully');
    } else {
        jsonResponse(500, 'Failed to revise purchase receive', safeDbError($conn));
    }
}

function exportPurchaseReceive($conn, $purchase_receive_id, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $from   = APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";
    $result = mysqli_query($conn, "SELECT pr.*, po.po_display_number, s.supplier_name, s.supplier_address, sv.ship_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }
    $purchase_receive = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT product_name, quantity, packaging_size, unit_price, vat, total
            FROM " . APP_SCHEMA . ".purchase_receive_item
            WHERE purchase_receive_id = '$purchase_receive_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $document = new PhpWord();
    $section  = $document->addSection();

    $section->addText('PURCHASE RECEIVE', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
    $section->addTextBreak();

    $info_table = $section->addTable(['cellMargin' => 80]);
    $info_rows = [
        ['PO No :', $purchase_receive['po_display_number'] ?? '-', 'Supplier :', $purchase_receive['supplier_name'] ?? '-'],
        ['Tgl Terima :', formatIndonesianDate($purchase_receive['receiving_date'] ?? null), 'Alamat :', $purchase_receive['supplier_address'] ?? '-'],
        ['Tgl Kirim :', formatIndonesianDate($purchase_receive['ship_date'] ?? null), 'Via :', $purchase_receive['ship_name'] ?? '-'],
    ];
    foreach ($info_rows as $row) {
        $info_table->addRow();
        $info_table->addCell(2200)->addText($row[0]);
        $info_table->addCell(3300)->addText($row[1]);
        $info_table->addCell(1800)->addText($row[2]);
        $info_table->addCell(3300)->addText($row[3]);
    }

    $section->addTextBreak();

    $border_style = ['borderSize' => 6, 'borderColor' => '000000'];
    $item_table   = $section->addTable($border_style);

    $item_table->addRow();
    foreach (['NO', 'PRODUK', 'QTY', 'PACKING', 'HARGA @', 'VAT', 'TOTAL'] as $header) {
        $item_table->addCell(1300, $border_style)->addText($header, ['bold' => true], ['alignment' => 'center']);
    }

    $grand_total = 0;
    $no          = 1;
    foreach ($items as $item) {
        $item_table->addRow();
        $item_table->addCell(1300, $border_style)->addText((string)$no++, [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText($item['product_name']);
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['quantity'], 0), [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText((string)$item['packaging_size'], [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText(formatUnitPrice($item['unit_price']), [], ['alignment' => 'right']);
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['vat'], 2), [], ['alignment' => 'right']);
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['total'], 2), [], ['alignment' => 'right']);
        $grand_total += (float)$item['total'];
    }

    $item_table->addRow();
    $item_table->addCell(6500, $border_style + ['gridSpan' => 6])->addText('TOTAL', ['bold' => true], ['alignment' => 'right']);
    $item_table->addCell(1300, $border_style)->addText(number_format($grand_total, 2), ['bold' => true], ['alignment' => 'right']);

    $section->addTextBreak(3);

    $footer_table = $section->addTable(['cellMargin' => 80]);
    $footer_table->addRow();
    $footer_table->addCell(4500)->addText('DIBUAT OLEH,');
    $footer_table->addCell(4500)->addText('DISETUJUI OLEH,');
    $footer_table->addRow();
    $footer_table->addCell(4500)->addTextBreak(2);
    $footer_table->addCell(4500)->addTextBreak(2);
    $footer_table->addRow();
    $footer_table->addCell(4500)->addText('(' . ($purchase_receive['created_by_name'] ?? '-') . ')');
    $footer_table->addCell(4500)->addText('(' . ($purchase_receive['approved_by_name'] ?? '-') . ')');

    streamDocx($document, 'PurchaseReceive-' . sanitizeFilename($purchase_receive['po_display_number']) . '-' . date('Ymd', strtotime($purchase_receive['receiving_date'])) . '.docx');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = $authUser['sub'] ?? $authUser['user_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_receive_id = !empty($action) ? $action : null;
$sub_action           = $parts[4] ?? '';

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_receive_id && $sub_action === 'items') {
        require __DIR__ . '/items.php';

    } elseif ($purchase_receive_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportPurchaseReceive($conn, $purchase_receive_id, $company_id);

    } elseif ($purchase_receive_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                approvePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                rejectPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                revisePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($purchase_receive_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseReceive($conn, $purchase_receive_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deletePurchaseReceive($conn, $purchase_receive_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseReceives($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseReceive($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
