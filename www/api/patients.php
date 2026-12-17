<?php
/**
 * Patients API
 * GET: 查詢病人 (doctor/admin)
 * POST: 新增病人 (patient/admin)
 * PUT: 更新病人 (patient/admin)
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
    error_log('Patients API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /patients - 查詢病人
 * 參數: pid (可選)
 * 角色: doctor, admin
 */
function handle_get(PDO $pdo): void
{
    require_role(['doctor', 'admin']);
    
    $pid = isset($_GET['pid']) ? (int)$_GET['pid'] : null;
    
    $sql = 'SELECT pid, patient_name FROM patient WHERE 1=1';
    $params = [];
    
    if ($pid !== null) {
        $sql .= ' AND pid = ?';
        $params[] = $pid;
    }
    
    $sql .= ' ORDER BY pid';
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $patients = $stmt->fetchAll();
    
    json_ok($patients);
}

/**
 * POST /patients - 新增病人
 * Body: {patient_name}
 * 角色: patient, admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['patient', 'admin']);
    
    $body = read_json_body();
    $patient_name = $body['patient_name'] ?? null;
    
    if ($patient_name === null) {
        json_error('缺少必要參數 patient_name', 400);
    }
    
    $patient_name = trim((string)$patient_name);
    
    if ($patient_name === '') {
        json_error('patient_name 不可為空', 400);
    }
    
    $stmt = $pdo->prepare('INSERT INTO patient (patient_name) VALUES (?)');
    $stmt->execute([$patient_name]);
    
    $pid = (int)$pdo->lastInsertId();
    
    json_ok(['pid' => $pid, 'patient_name' => $patient_name], 201);
}

/**
 * PUT /patients - 更新病人
 * Body: {pid, patient_name}
 * 角色: patient, admin
 */
function handle_put(PDO $pdo): void
{
    require_role(['patient', 'admin']);
    
    $body = read_json_body();
    $pid = $body['pid'] ?? null;
    $patient_name = $body['patient_name'] ?? null;
    
    if ($pid === null || $patient_name === null) {
        json_error('缺少必要參數 pid, patient_name', 400);
    }
    
    $pid = (int)$pid;
    $patient_name = trim((string)$patient_name);
    
    if ($patient_name === '') {
        json_error('patient_name 不可為空', 400);
    }
    
    // 檢查病人是否存在
    $stmt = $pdo->prepare('SELECT pid FROM patient WHERE pid = ?');
    $stmt->execute([$pid]);
    if (!$stmt->fetch()) {
        json_error('病人不存在', 404);
    }
    
    $stmt = $pdo->prepare('UPDATE patient SET patient_name = ? WHERE pid = ?');
    $stmt->execute([$patient_name, $pid]);
    
    json_ok(['pid' => $pid, 'patient_name' => $patient_name]);
}