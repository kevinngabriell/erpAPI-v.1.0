<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

// Per-company on/off switch for the QC hold workflow (v58). A missing row means
// every default is on, so reads never need to write a row first.
function getWarehouseSetting($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT qc_hold_enabled, fifo_enabled
        FROM " . APP_SCHEMA . ".warehouse_company_setting WHERE company_id = '$company_id' LIMIT 1");
    $row = $result && mysqli_num_rows($result) > 0 ? mysqli_fetch_assoc($result) : null;

    jsonResponse(200, 'Warehouse setting found', [
        'qc_hold_enabled' => $row ? (bool)(int)$row['qc_hold_enabled'] : true,
        'fifo_enabled'    => $row ? (bool)(int)$row['fifo_enabled'] : true,
    ]);
}

function updateWarehouseSetting($conn, $input, $username, $company_id) {
    if (!array_key_exists('qc_hold_enabled', $input) && !array_key_exists('fifo_enabled', $input)) {
        jsonResponse(400, 'qc_hold_enabled or fifo_enabled is required');
        return;
    }

    $qc_hold_enabled = array_key_exists('qc_hold_enabled', $input) ? (int)(bool)$input['qc_hold_enabled'] : 1;
    $fifo_enabled    = array_key_exists('fifo_enabled', $input) ? (int)(bool)$input['fifo_enabled'] : 1;
    $now             = date('Y-m-d H:i:s');

    $updates = [];
    if (array_key_exists('qc_hold_enabled', $input)) $updates[] = "qc_hold_enabled = $qc_hold_enabled";
    if (array_key_exists('fifo_enabled', $input))    $updates[] = "fifo_enabled = $fifo_enabled";
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_company_setting
            (company_id, qc_hold_enabled, fifo_enabled, created_by, created_at)
            VALUES ('$company_id', $qc_hold_enabled, $fifo_enabled, '$username', '$now')
            ON DUPLICATE KEY UPDATE " . implode(', ', $updates);

    if (mysqli_query($conn, $sql)) {
        getWarehouseSetting($conn, $company_id);
    } else {
        jsonResponse(500, 'Failed to update warehouse setting', safeDbError($conn));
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

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    switch ($method) {
        case 'GET':
            getWarehouseSetting($conn, $company_id);
            break;
        case 'PUT':
            if (!userHasPermission($conn, $app_role_id, 'master.company_setting.manage')) {
                jsonResponse(403, 'You do not have permission to manage this master data');
                break;
            }
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateWarehouseSetting($conn, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT']);
    }

} catch (Exception $e) {
    handleModuleException($e);
}
