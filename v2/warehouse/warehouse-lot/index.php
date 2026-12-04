<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllWarehouseLots($conn, $company_id, $params) {
    $page   = max(1, (int)($params['page']  ?? 1));
    $limit  = min(15, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $where = "wl.company_id = '$company_id' AND wl.deleted_at IS NULL";
    if (isset($params['product_id']) && trim($params['product_id']) !== '') {
        $product_id = mysqli_real_escape_string($conn, $params['product_id']);
        $where .= " AND wl.product_id = '$product_id'";
    }
    if (isset($params['location_id']) && trim($params['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $params['location_id']);
        $where .= " AND wl.location_id = '$location_id'";
    }
    if (isset($params['qc_status']) && in_array($params['qc_status'], ['pending', 'passed', 'hold'], true)) {
        $where .= " AND wl.qc_status = '" . $params['qc_status'] . "'";
    }
    if (isset($params['source_module']) && trim($params['source_module']) !== '') {
        $where .= " AND wl.source_module = '" . mysqli_real_escape_string($conn, $params['source_module']) . "'";
    }
    if (isset($params['source_document_id']) && trim($params['source_document_id']) !== '') {
        $where .= " AND wl.source_document_id = '" . mysqli_real_escape_string($conn, $params['source_document_id']) . "'";
    }

    $from = APP_SCHEMA . ".warehouse_lot wl
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wl.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wl.updated_by";

    $result       = mysqli_query($conn, "SELECT wl.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY wl.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".warehouse_lot wl WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Warehouse lots found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Warehouse lots found', [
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

function createWarehouseLot($conn, $input, $username, $company_id) {
    $required = ['product_id', 'lot_date', 'beginning_balance', 'end_balance'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $product_id        = mysqli_real_escape_string($conn, $input['product_id']);
    $lot_date          = mysqli_real_escape_string($conn, $input['lot_date']);
    $beginning_balance = mysqli_real_escape_string($conn, (string)$input['beginning_balance']);
    $end_balance       = mysqli_real_escape_string($conn, (string)$input['end_balance']);

    $product_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".product WHERE id = '$product_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($product_check) === 0) {
        jsonResponse(404, 'Product not found');
        return;
    }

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

    $warehouse_lot_id = generateUUID();
    $now              = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_lot
            (id, company_id, location_id, product_id, lot_date, beginning_balance, end_balance, created_by, created_at)
            VALUES ('$warehouse_lot_id', '$company_id', $location_id_sql, '$product_id', '$lot_date', $beginning_balance, $end_balance, '$username', '$now')";

    if (mysqli_query($conn, $sql)) {
        jsonResponse(201, 'Warehouse lot created successfully', ['warehouse_lot_id' => $warehouse_lot_id]);
    } else {
        jsonResponse(500, 'Failed to create warehouse lot', safeDbError($conn));
    }
}

function getDetailWarehouseLot($conn, $warehouse_lot_id, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $from   = APP_SCHEMA . ".warehouse_lot wl
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = wl.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = wl.updated_by";
    $result = mysqli_query($conn, "SELECT wl.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE wl.id = '$warehouse_lot_id' AND wl.company_id = '$company_id' AND wl.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }

    jsonResponse(200, 'Warehouse lot found', mysqli_fetch_assoc($result));
}

function updateWarehouseLot($conn, $warehouse_lot_id, $input, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }

    $updates = [];

    if (isset($input['location_id'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['location_id']));
        $updates[] = "location_id = " . ($val === '' ? 'NULL' : "'$val'");
    }

    if (isset($input['lot_date'])) {
        $updates[] = "lot_date = '" . mysqli_real_escape_string($conn, $input['lot_date']) . "'";
    }
    if (isset($input['beginning_balance']) && $input['beginning_balance'] !== '') {
        $val = mysqli_real_escape_string($conn, (string)$input['beginning_balance']);
        $updates[] = "beginning_balance = $val";
    }
    if (isset($input['end_balance']) && $input['end_balance'] !== '') {
        $val = mysqli_real_escape_string($conn, (string)$input['end_balance']);
        $updates[] = "end_balance = $val";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET " . implode(', ', $updates) . " WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Warehouse lot updated successfully');
    } else {
        jsonResponse(500, 'Failed to update warehouse lot', safeDbError($conn));
    }
}

function deleteWarehouseLot($conn, $warehouse_lot_id, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'")) {
        jsonResponse(200, 'Warehouse lot deleted successfully');
    } else {
        jsonResponse(500, 'Failed to delete warehouse lot', safeDbError($conn));
    }
}

// Releases a lot held for QC (qc_status 'pending'/'hold') so FIFO stock-out
// can draw from it again — the other half of P0-3's "QC hold" claim.
function releaseWarehouseLotQc($conn, $warehouse_lot_id, $username, $company_id) {
    $warehouse_lot_id = mysqli_real_escape_string($conn, $warehouse_lot_id);

    $check = mysqli_query($conn, "SELECT qc_status FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = '$warehouse_lot_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Warehouse lot not found');
        return;
    }
    $lot = mysqli_fetch_assoc($check);
    if ($lot['qc_status'] === 'passed') {
        jsonResponse(400, 'Warehouse lot is not on QC hold');
        return;
    }

    $now = date('Y-m-d H:i:s');
    if (mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET qc_status = 'passed', updated_by = '$username', updated_at = '$now' WHERE id = '$warehouse_lot_id' AND company_id = '$company_id'")) {
        insertAuditLog($conn, $company_id, 'warehouse_lot', $warehouse_lot_id, 'qc_released', $username);
        jsonResponse(200, 'Warehouse lot QC released successfully');
    } else {
        jsonResponse(500, 'Failed to release warehouse lot QC', safeDbError($conn));
    }
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = $authUser['sub'] ?? $authUser['user_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$warehouse_lot_id = !empty($action) ? $action : null;
$sub_action        = $parts[4] ?? '';

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($warehouse_lot_id && $sub_action === 'release-qc') {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
        if (!userHasPermission($conn, $app_role_id, 'warehouse.qc.release')) {
            jsonResponse(403, 'You do not have permission to release QC hold');
        }
        releaseWarehouseLotQc($conn, $warehouse_lot_id, $username, $company_id);

    } elseif ($warehouse_lot_id) {
        switch ($method) {
            case 'GET':
                getDetailWarehouseLot($conn, $warehouse_lot_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateWarehouseLot($conn, $warehouse_lot_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteWarehouseLot($conn, $warehouse_lot_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllWarehouseLots($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createWarehouseLot($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
