<?php
/**
 * Doctors API
 * GET: 查詢醫師 (三角色)
 * POST: 新增醫師 (admin)
 * PUT: 更新醫師 (admin)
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
    error_log('Doctors API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /doctors - 查詢醫師
 * 角色: patient, doctor, admin
 */
function handle_get(PDO $pdo): void
{
    require_role(['patient', 'doctor', 'admin']);
    
    $stmt = $pdo->query('SELECT did, doctor_name FROM doctor ORDER BY did');
    $doctors = $stmt->fetchAll();
    
    json_ok($doctors);
}

/**
 * POST /doctors - 新增醫師
 * Body: {doctor_name}
 * 角色: admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $doctor_name = $body['doctor_name'] ?? null;
    
    if ($doctor_name === null) {
        json_error('缺少必要參數 doctor_name', 400);
    }
    
    $doctor_name = trim((string)$doctor_name);
    
    if ($doctor_name === '') {
        json_error('doctor_name 不可為空', 400);
    }
    
    $result = db_transaction(function (PDO $pdo) use ($doctor_name) {
        // 檢查醫師姓名是否已存在 (FOR UPDATE: 鎖定行防止競態條件)
        $stmt = $pdo->prepare('SELECT did FROM doctor WHERE doctor_name = ? FOR UPDATE');
        $stmt->execute([$doctor_name]);
        if ($stmt->fetch()) {
            json_error('醫師姓名已存在', 409);
        }
        
        // 插入新醫師
        $stmt = $pdo->prepare('INSERT INTO doctor (doctor_name) VALUES (?)');
        $stmt->execute([$doctor_name]);
        
        $did = (int)$pdo->lastInsertId();
        
        return ['did' => $did, 'doctor_name' => $doctor_name];
    });
    
    json_ok($result, 201);
}

/**
 * PUT /doctors - 更新醫師
 * Body: {did, doctor_name}
 * 角色: admin
 */
function handle_put(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $did = $body['did'] ?? null;
    $doctor_name = $body['doctor_name'] ?? null;
    
    if ($did === null || $doctor_name === null) {
        json_error('缺少必要參數 did, doctor_name', 400);
    }
    
    $did = (int)$did;
    $doctor_name = trim((string)$doctor_name);
    
    if ($doctor_name === '') {
        json_error('doctor_name 不可為空', 400);
    }
    
    $result = db_transaction(function (PDO $pdo) use ($did, $doctor_name) {
        // 檢查醫師是否存在 (FOR UPDATE: 鎖定行)
        $stmt = $pdo->prepare('SELECT did FROM doctor WHERE did = ? FOR UPDATE');
        $stmt->execute([$did]);
        if (!$stmt->fetch()) {
            json_error('醫師不存在', 404);
        }
        
        // 檢查醫師姓名是否已被其他醫師使用 (FOR UPDATE: 鎖定行, 排除自身)
        $stmt = $pdo->prepare('SELECT did FROM doctor WHERE doctor_name = ? AND did <> ? FOR UPDATE');
        $stmt->execute([$doctor_name, $did]);
        if ($stmt->fetch()) {
            json_error('醫師姓名已存在', 409);
        }
        
        // 更新醫師姓名
        $stmt = $pdo->prepare('UPDATE doctor SET doctor_name = ? WHERE did = ?');
        $stmt->execute([$doctor_name, $did]);
        
        return ['did' => $did, 'doctor_name' => $doctor_name];
    });
    
    json_ok($result);
}