<?php
/**
 * Schedules API
 * GET: 查詢醫師班表 (三角色)
 * POST: 建立班表 (admin)
 * PUT: 更新班表 (admin)
 * DELETE: 刪除班表 (admin)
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
        case 'DELETE':
            handle_delete($pdo);
            break;
        default:
            json_error('不支援的 HTTP 方法', 405);
    }
} catch (Throwable $e) {
    error_log('Schedules API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /schedules - 查詢醫師班表
 * 參數: did, work_date (可選)
 * 角色: patient, doctor, admin
 */
function handle_get(PDO $pdo): void
{
    require_role(['patient', 'doctor', 'admin']);
    
    $did = isset($_GET['did']) ? (int)$_GET['did'] : null;
    $work_date = isset($_GET['work_date']) ? $_GET['work_date'] : null;
    
    $sql = 'SELECT * FROM v_doctor_schedules WHERE 1=1';
    $params = [];
    
    if ($did !== null) {
        $sql .= ' AND did = ?';
        $params[] = $did;
    }
    if ($work_date !== null) {
        // 驗證日期格式
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $work_date)) {
            json_error('work_date 格式錯誤，應為 YYYY-MM-DD', 400);
        }
        $sql .= ' AND work_date = ?';
        $params[] = $work_date;
    }
    
    $sql .= ' ORDER BY work_date, shift';
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $schedules = $stmt->fetchAll();
    
    json_ok($schedules);
}

/**
 * POST /schedules - 建立班表
 * Body: {did, work_date, shift, max_quota}
 * 角色: admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $did = $body['did'] ?? null;
    $work_date = $body['work_date'] ?? null;
    $shift = $body['shift'] ?? null;
    $max_quota = $body['max_quota'] ?? null;
    
    if ($did === null || $work_date === null || $shift === null || $max_quota === null) {
        json_error('缺少必要參數 did, work_date, shift, max_quota', 400);
    }
    
    $did = (int)$did;
    $max_quota = (int)$max_quota;
    $shift = trim((string)$shift);
    
    // 驗證 max_quota > 0
    if ($max_quota <= 0) {
        json_error('max_quota 必須大於 0', 400);
    }
    
    // 驗證日期格式
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $work_date)) {
        json_error('work_date 格式錯誤，應為 YYYY-MM-DD', 400);
    }
    
    $result = db_transaction(function (PDO $pdo) use ($did, $work_date, $shift, $max_quota) {
        // 檢查醫師是否存在
        $stmt = $pdo->prepare('SELECT did FROM doctor WHERE did = ?');
        $stmt->execute([$did]);
        if (!$stmt->fetch()) {
            json_error('醫師不存在', 404);
        }
        
        // 嘗試插入，UNIQUE KEY 會防止重複
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO work_schedule (did, work_date, shift, max_quota) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$did, $work_date, $shift, $max_quota]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // Integrity constraint violation
                json_error('該醫師同一日同一時段已有班表', 409);
            }
            throw $e;
        }
        
        $schedule_id = (int)$pdo->lastInsertId();
        return ['schedule_id' => $schedule_id, 'did' => $did, 'work_date' => $work_date, 'shift' => $shift, 'max_quota' => $max_quota];
    });
    
    json_ok($result, 201);
}

/**
 * PUT /schedules - 更新班表
 * Body: {schedule_id, work_date, shift, max_quota}
 * 角色: admin
 */
function handle_put(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $schedule_id = $body['schedule_id'] ?? null;
    $work_date = $body['work_date'] ?? null;
    $shift = $body['shift'] ?? null;
    $max_quota = $body['max_quota'] ?? null;
    
    if ($schedule_id === null || $work_date === null || $shift === null || $max_quota === null) {
        json_error('缺少必要參數 schedule_id, work_date, shift, max_quota', 400);
    }
    
    $schedule_id = (int)$schedule_id;
    $max_quota = (int)$max_quota;
    $shift = trim((string)$shift);
    
    // 驗證 max_quota > 0
    if ($max_quota <= 0) {
        json_error('max_quota 必須大於 0', 400);
    }
    
    // 驗證日期格式
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $work_date)) {
        json_error('work_date 格式錯誤，應為 YYYY-MM-DD', 400);
    }
    
    $result = db_transaction(function (PDO $pdo) use ($schedule_id, $work_date, $shift, $max_quota) {
        // 檢查班表是否存在並取得目前預約數
        $stmt = $pdo->prepare(
            'SELECT ws.schedule_id, ws.did, ws.work_date, ws.shift, ws.max_quota, COUNT(a.pid) as booked_count
             FROM work_schedule ws
             LEFT JOIN appointment a ON ws.schedule_id = a.schedule_id
             WHERE ws.schedule_id = ?
             GROUP BY ws.schedule_id'
        );
        $stmt->execute([$schedule_id]);
        $schedule = $stmt->fetch();
        
        if (!$schedule) {
            json_error('班表不存在', 404);
        }
        
        // 檢查 max_quota 不可小於已預約數
        if ($max_quota < $schedule['booked_count']) {
            json_error('max_quota 不可小於已預約數 (' . $schedule['booked_count'] . ')', 409);
        }
        
        // 檢查是否與其他班表衝突 (did, work_date, shift 唯一)
        $stmt = $pdo->prepare(
            'SELECT schedule_id FROM work_schedule 
             WHERE did = ? AND work_date = ? AND shift = ? AND schedule_id != ?'
        );
        $stmt->execute([$schedule['did'], $work_date, $shift, $schedule_id]);
        if ($stmt->fetch()) {
            json_error('該醫師同一日同一時段已有其他班表', 409);
        }
        
        // 更新班表
        $stmt = $pdo->prepare(
            'UPDATE work_schedule SET work_date = ?, shift = ?, max_quota = ? WHERE schedule_id = ?'
        );
        $stmt->execute([$work_date, $shift, $max_quota, $schedule_id]);
        
        return ['schedule_id' => $schedule_id, 'work_date' => $work_date, 'shift' => $shift, 'max_quota' => $max_quota];
    });
    
    json_ok($result);
}

/**
 * DELETE /schedules - 刪除班表
 * Body: {schedule_id}
 * 角色: admin
 */
function handle_delete(PDO $pdo): void
{
    require_role(['admin']);
    
    $body = read_json_body();
    $schedule_id = $body['schedule_id'] ?? null;
    
    if ($schedule_id === null) {
        json_error('缺少必要參數 schedule_id', 400);
    }
    
    $schedule_id = (int)$schedule_id;
    
    $result = db_transaction(function (PDO $pdo) use ($schedule_id) {
        // 檢查班表是否存在且有無預約
        $stmt = $pdo->prepare(
            'SELECT ws.schedule_id, COUNT(a.pid) as booked_count
             FROM work_schedule ws
             LEFT JOIN appointment a ON ws.schedule_id = a.schedule_id
             WHERE ws.schedule_id = ?
             GROUP BY ws.schedule_id'
        );
        $stmt->execute([$schedule_id]);
        $schedule = $stmt->fetch();
        
        if (!$schedule) {
            json_error('班表不存在', 404);
        }
        
        // 若已有預約，不可刪除
        if ($schedule['booked_count'] > 0) {
            json_error('該班表已有預約，無法刪除', 409);
        }
        
        // 刪除班表
        $stmt = $pdo->prepare('DELETE FROM work_schedule WHERE schedule_id = ?');
        $stmt->execute([$schedule_id]);
        
        return ['schedule_id' => $schedule_id];
    });
    
    json_ok($result);
}