<?php
/**
 * Appointments API
 * GET: 查詢預約 (patient/doctor/admin)
 * POST: 建立預約 (patient/admin)
 * DELETE: 取消預約 (patient/admin)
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
        case 'DELETE':
            handle_delete($pdo);
            break;
        default:
            json_error('不支援的 HTTP 方法', 405);
    }
} catch (Throwable $e) {
    error_log('Appointments API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /appointments - 查詢預約
 * 參數: pid, did, schedule_id (可選)
 * 角色: patient, doctor, admin
 */
function handle_get(PDO $pdo): void
{
    require_role(['patient', 'doctor', 'admin']);
    
    $pid = isset($_GET['pid']) ? (int)$_GET['pid'] : null;
    $did = isset($_GET['did']) ? (int)$_GET['did'] : null;
    $schedule_id = isset($_GET['schedule_id']) ? (int)$_GET['schedule_id'] : null;
    
    $sql = 'SELECT * FROM v_patient_appointments WHERE 1=1';
    $params = [];
    
    if ($pid !== null) {
        $sql .= ' AND pid = ?';
        $params[] = $pid;
    }
    if ($did !== null) {
        $sql .= ' AND did = ?';
        $params[] = $did;
    }
    if ($schedule_id !== null) {
        $sql .= ' AND schedule_id = ?';
        $params[] = $schedule_id;
    }
    
    $sql .= ' ORDER BY work_date, shift';
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $appointments = $stmt->fetchAll();
    
    json_ok($appointments);
}

/**
 * POST /appointments - 建立預約
 * Body: {pid, schedule_id}
 * 角色: patient, admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['patient', 'admin']);
    
    $body = read_json_body();
    $pid = $body['pid'] ?? null;
    $schedule_id = $body['schedule_id'] ?? null;
    
    if ($pid === null || $schedule_id === null) {
        json_error('缺少必要參數 pid 或 schedule_id', 400);
    }
    
    $pid = (int)$pid;
    $schedule_id = (int)$schedule_id;
    
    $result = db_transaction(function (PDO $pdo) use ($pid, $schedule_id) {
        // 檢查病人是否存在 (FOR UPDATE: 序列化同一病人的並發掛號)
        $stmt = $pdo->prepare('SELECT pid FROM patient WHERE pid = ? FOR UPDATE');
        $stmt->execute([$pid]);
        if (!$stmt->fetch()) {
            json_error('病人不存在', 404);
        }
        
        // 鎖定班表並檢查
        $stmt = $pdo->prepare(
            'SELECT schedule_id, did, work_date, shift, max_quota 
             FROM work_schedule 
             WHERE schedule_id = ? 
             FOR UPDATE'
        );
        $stmt->execute([$schedule_id]);
        $schedule = $stmt->fetch();
        
        if (!$schedule) {
            json_error('班表不存在', 404);
        }
        
        // 檢查班表日期不可早於今天
        $today = date('Y-m-d');
        if ($schedule['work_date'] < $today) {
            json_error('班表日期已過，無法預約', 409);
        }
        
        // 檢查是否額滿
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) as cnt FROM appointment WHERE schedule_id = ?'
        );
        $stmt->execute([$schedule_id]);
        $booked = (int)$stmt->fetchColumn();
        
        if ($booked >= $schedule['max_quota']) {
            json_error('班表已額滿', 409);
        }
        
        // 檢查同一病人同一日同時段的重複掛號 (FOR UPDATE)
        $stmt = $pdo->prepare(
            'SELECT a.pid 
             FROM appointment a
             JOIN work_schedule ws ON a.schedule_id = ws.schedule_id
             WHERE a.pid = ? AND ws.work_date = ? AND ws.shift = ? FOR UPDATE'
        );
        $stmt->execute([$pid, $schedule['work_date'], $schedule['shift']]);
        if ($stmt->fetch()) {
            json_error('同一病人同一日同一時段已有預約', 409);
        }
        
        // 建立預約
        $stmt = $pdo->prepare(
            'INSERT INTO appointment (pid, schedule_id) VALUES (?, ?)'
        );
        $stmt->execute([$pid, $schedule_id]);
        
        return ['pid' => $pid, 'schedule_id' => $schedule_id];
    });
    
    json_ok($result, 201);
}

/**
 * DELETE /appointments - 取消預約
 * Body: {pid, schedule_id}
 * 角色: patient, admin
 */
function handle_delete(PDO $pdo): void
{
    require_role(['patient', 'admin']);
    
    $body = read_json_body();
    $pid = $body['pid'] ?? null;
    $schedule_id = $body['schedule_id'] ?? null;
    
    if ($pid === null || $schedule_id === null) {
        json_error('缺少必要參數 pid 或 schedule_id', 400);
    }
    
    $pid = (int)$pid;
    $schedule_id = (int)$schedule_id;
    
    $result = db_transaction(function (PDO $pdo) use ($pid, $schedule_id) {
        $stmt = $pdo->prepare(
            'DELETE FROM appointment WHERE pid = ? AND schedule_id = ?'
        );
        $stmt->execute([$pid, $schedule_id]);
        
        if ($stmt->rowCount() === 0) {
            json_error('預約不存在', 404);
        }
        
        return ['pid' => $pid, 'schedule_id' => $schedule_id];
    });
    
    json_ok($result);
}