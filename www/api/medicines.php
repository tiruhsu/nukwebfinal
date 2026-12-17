<?php
/**
 * Medicines API
 * GET: 查詢藥品 (三角色)
 * POST: 新增藥品 (admin)
 * PUT: 更新藥品 (admin)
 * 無 DELETE，改用 is_active=0 停用
 */

require_once __DIR__ . '/db.php';

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $pdo = get_pdo();
    
    switch ($method) {
        case 'GET':
            handle_get($pdo);
            break;
        case 'POST':
            handle_post($pdo);
            break;
        case 'PUT':
            handle_put($pdo);
            break;
        default:
            json_error('不支援的 HTTP 方法', 405);
    }
} catch (Throwable $e) {
    error_log('Medicines API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /medicines - 查詢藥品
 * 參數: active_only=1 (可選，只查啟用的)
 * 角色: patient, doctor, admin
 */
function handle_get(PDO $pdo): void
{
    require_role(['patient', 'doctor', 'admin']);
    
    $active_only = isset($_GET['active_only']) && $_GET['active_only'] === '1';
    
    $sql = 'SELECT * FROM v_medicines WHERE 1=1';
    $params = [];
    
    if ($active_only) {
        $sql .= ' AND is_active = 1';
    }
    
    $sql .= ' ORDER BY mid';
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $medicines = $stmt->fetchAll();
    
    json_ok($medicines);
}

/**
 * POST /medicines - 新增藥品
 * Body: {medicine_name, unit_price >= 0, is_nhi}
 * 角色: admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $medicine_name = $body['medicine_name'] ?? null;
    $unit_price = $body['unit_price'] ?? null;
    $is_nhi = $body['is_nhi'] ?? null;
    
    if ($medicine_name === null || $unit_price === null || $is_nhi === null) {
        json_error('缺少必要參數 medicine_name, unit_price, is_nhi', 400);
    }
    
    $medicine_name = trim((string)$medicine_name);
    $unit_price = (int)$unit_price;
    $is_nhi = (int)$is_nhi;
    
    if ($medicine_name === '') {
        json_error('medicine_name 不可為空', 400);
    }
    
    if ($unit_price < 0) {
        json_error('unit_price 不可為負數', 400);
    }
    
    if (!in_array($is_nhi, [0, 1], true)) {
        json_error('is_nhi 必須為 0 或 1', 400);
    }
    
    $stmt = $pdo->prepare(
        'INSERT INTO medicine (medicine_name, unit_price, is_nhi, is_active) VALUES (?, ?, ?, 1)'
    );
    $stmt->execute([$medicine_name, $unit_price, $is_nhi]);
    
    $mid = (int)$pdo->lastInsertId();
    
    json_ok(['mid' => $mid, 'medicine_name' => $medicine_name, 'unit_price' => $unit_price, 'is_nhi' => $is_nhi, 'is_active' => 1], 201);
}

/**
 * PUT /medicines - 更新藥品
 * Body: {mid, medicine_name, unit_price, is_nhi, is_active}
 * 角色: admin
 * 注意：改價不影響既有 snapshot_price
 */
function handle_put(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $mid = $body['mid'] ?? null;
    $medicine_name = $body['medicine_name'] ?? null;
    $unit_price = $body['unit_price'] ?? null;
    $is_nhi = $body['is_nhi'] ?? null;
    $is_active = $body['is_active'] ?? null;
    
    if ($mid === null || $medicine_name === null || $unit_price === null || $is_nhi === null || $is_active === null) {
        json_error('缺少必要參數 mid, medicine_name, unit_price, is_nhi, is_active', 400);
    }
    
    $mid = (int)$mid;
    $medicine_name = trim((string)$medicine_name);
    $unit_price = (int)$unit_price;
    $is_nhi = (int)$is_nhi;
    $is_active = (int)$is_active;
    
    if ($medicine_name === '') {
        json_error('medicine_name 不可為空', 400);
    }
    
    if ($unit_price < 0) {
        json_error('unit_price 不可為負數', 400);
    }
    
    if (!in_array($is_nhi, [0, 1], true)) {
        json_error('is_nhi 必須為 0 或 1', 400);
    }
    
    if (!in_array($is_active, [0, 1], true)) {
        json_error('is_active 必須為 0 或 1', 400);
    }
    
    // 檢查藥品是否存在
    $stmt = $pdo->prepare('SELECT mid FROM medicine WHERE mid = ?');
    $stmt->execute([$mid]);
    if (!$stmt->fetch()) {
        json_error('藥品不存在', 404);
    }
    
    $stmt = $pdo->prepare(
        'UPDATE medicine SET medicine_name = ?, unit_price = ?, is_nhi = ?, is_active = ? WHERE mid = ?'
    );
    $stmt->execute([$medicine_name, $unit_price, $is_nhi, $is_active, $mid]);
    
    json_ok(['mid' => $mid, 'medicine_name' => $medicine_name, 'unit_price' => $unit_price, 'is_nhi' => $is_nhi, 'is_active' => $is_active]);
}