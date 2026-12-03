<?php

function assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);
    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive WHERE id = '$purchase_receive_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }
}

function getAllPurchaseReceiveItems($conn, $purchase_receive_id, $company_id, $params = []) {
    assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id);

    $page   = max(1, (int)($params['page']  ?? 1));
    $limit  = min(15, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL ORDER BY pri.created_at ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_receive_item pri WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $items = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($items as &$item) {
            $item['lots'] = getPurchaseReceiveItemLots($conn, $item['id']);
        }
        unset($item);
        jsonResponse(200, 'Purchase receive items found', [
            'data'       => $items,
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Purchase receive items found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

function getDetailPurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $company_id) {
    assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id);

    $purchase_receive_item_id = mysqli_real_escape_string($conn, $purchase_receive_item_id);

    $from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE pri.id = '$purchase_receive_item_id' AND pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive item not found');
        return;
    }

    $item         = mysqli_fetch_assoc($result);
    $item['lots'] = getPurchaseReceiveItemLots($conn, $item['id']);
    jsonResponse(200, 'Purchase receive item found', $item);
}

function updatePurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $input, $username, $company_id) {
    assertPurchaseReceiveBelongsToCompany($conn, $purchase_receive_id, $company_id);

    $purchase_receive_item_id = mysqli_real_escape_string($conn, $purchase_receive_item_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive_item WHERE id = '$purchase_receive_item_id' AND purchase_receive_id = '$purchase_receive_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Purchase receive item not found');
        return;
    }

    $updates   = [];
    $has_lots  = array_key_exists('lots', $input);

    if (isset($input['product_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['product_name']));
        if ($val === '') { jsonResponse(400, 'product_name cannot be empty'); return; }
        $updates[] = "product_name = '$val'";
    }

    $numeric_fields = ['quantity', 'packaging_size', 'unit_price', 'vat', 'total'];
    foreach ($numeric_fields as $field) {
        if (isset($input[$field]) && $input[$field] !== '') {
            $updates[] = "$field = " . mysqli_real_escape_string($conn, (string)$input[$field]);
        }
    }

    if (empty($updates) && !$has_lots) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');

    $lot_rows = null;
    if ($has_lots) {
        // lots must sum to the item's quantity — the new quantity if this call
        // is also correcting it, otherwise the quantity already on record.
        if (isset($input['quantity']) && $input['quantity'] !== '') {
            $effective_quantity = $input['quantity'];
        } else {
            $qty_result          = mysqli_query($conn, "SELECT quantity FROM " . APP_SCHEMA . ".purchase_receive_item WHERE id = '$purchase_receive_item_id' LIMIT 1");
            $effective_quantity  = $qty_result ? mysqli_fetch_assoc($qty_result)['quantity'] : 0;
        }
        try {
            $lot_rows = validateAndBuildPurchaseReceiveLots($input['lots'], $effective_quantity, 0, isQcHoldEnabledForCompany($conn, $company_id));
        } catch (Exception $e) {
            jsonResponse(400, $e->getMessage());
            return;
        }
    }

    if (!empty($updates)) {
        $updates[] = "updated_by = '$username'";
        $updates[] = "updated_at = '$now'";
    }

    $conn->begin_transaction();
    try {
        if (!empty($updates) && !mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item SET " . implode(', ', $updates) . " WHERE id = '$purchase_receive_item_id' AND purchase_receive_id = '$purchase_receive_id'")) {
            throw new Exception(mysqli_error($conn));
        }

        if ($lot_rows !== null) {
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item_lot SET deleted_at = '$now'
                    WHERE purchase_receive_item_id = '$purchase_receive_item_id' AND deleted_at IS NULL")) {
                throw new Exception(mysqli_error($conn));
            }
            insertPurchaseReceiveItemLots($conn, $purchase_receive_item_id, $lot_rows, $username, $now);
        }

        $conn->commit();
        jsonResponse(200, 'Purchase receive item updated successfully');
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to update purchase receive item', safeErrorResponse($e));
    }
}

$purchase_receive_item_id = $parts[5] ?? null;

if ($purchase_receive_item_id) {
    switch ($method) {
        case 'GET':
            getDetailPurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $company_id);
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updatePurchaseReceiveItem($conn, $purchase_receive_id, $purchase_receive_item_id, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }
} else {
    switch ($method) {
        case 'GET':
            getAllPurchaseReceiveItems($conn, $purchase_receive_id, $company_id, $_GET);
            break;
        default:
            methodNotAllowed(['GET']);
    }
}
