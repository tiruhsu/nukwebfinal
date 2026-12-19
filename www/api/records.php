<?php
/**
 * Medical Records API
 * GET: 查詢病歷 (三角色)
 * POST: 建立病歷 (doctor/admin)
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
        default:
            json_error('不支援的 HTTP 方法', 405);
    }
} catch (Throwable $e) {
    error_log('Records API error: ' . $e->getMessage());
    json_error('伺服器內部錯誤', 500);
}

/**
 * GET /records - 查詢病歷
 * 參數: pid, did, rid (可選)
 * 角色: patient, doctor, admin
 * 回傳: 每筆病歷附上 prescriptions 陣列
 */
function handle_get(PDO $pdo): void
{
    require_role(['patient', 'doctor', 'admin']);
    
    $pid = isset($_GET['pid']) ? (int)$_GET['pid'] : null;
    $did = isset($_GET['did']) ? (int)$_GET['did'] : null;
    $rid = isset($_GET['rid']) ? (int)$_GET['rid'] : null;
    
    $sql = 'SELECT * FROM v_medical_records WHERE 1=1';
    $params = [];
    
    if ($pid !== null) {
        $sql .= ' AND pid = ?';
        $params[] = $pid;
    }
    if ($did !== null) {
        $sql .= ' AND did = ?';
        $params[] = $did;
    }
    if ($rid !== null) {
        $sql .= ' AND rid = ?';
        $params[] = $rid;
    }
    
    $sql .= ' ORDER BY rid DESC';
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll();
    
    // 為每筆病歷附上處方細節
    if (!empty($records)) {
        $rids = array_column($records, 'rid');
        $placeholders = str_repeat('?,', count($rids) - 1) . '?';
        
        $stmt = $pdo->prepare(
            "SELECT * FROM v_prescription_details WHERE rid IN ($placeholders) ORDER BY rid, mid"
        );
        $stmt->execute($rids);
        $prescriptions = $stmt->fetchAll();
        
        // 依 rid 分組
        $prescription_map = [];
        foreach ($prescriptions as $presc) {
            // 使用白名單挑選保留的欄位：mid, medicine_name, snapshot_price, quantity, dosage, is_nhi, line_copay
            $whitelist = ['mid', 'medicine_name', 'snapshot_price', 'quantity', 'dosage', 'is_nhi', 'line_copay'];
            $filtered = [];
            foreach ($whitelist as $key) {
                if (array_key_exists($key, $presc)) {
                    $filtered[$key] = $presc[$key];
                }
            }
            $rid_key = $presc['rid'];
            $prescription_map[$rid_key][] = $filtered;
        }
        
        foreach ($records as &$record) {
            $record['prescriptions'] = $prescription_map[$record['rid']] ?? [];
        }
    }
    
    json_ok($records);
}

/**
 * Calculate prescription copay based on NHI status
 * @param int $unit_price Unit price of medicine
 * @param int $quantity Quantity prescribed
 * @param int $is_nhi 1 if NHI covered, 0 otherwise
 * @return int Calculated copay fee (0 if NHI, otherwise unit_price * quantity)
 */
function calculate_prescription_copay(int $unit_price, int $quantity, int $is_nhi): int
{
    return $is_nhi === 1 ? 0 : $unit_price * $quantity;
}

/**
 * Calculate total amount from registration fee and copay fee
 * @param int $reg_fee Registration fee
 * @param int $copay_fee Copay fee
 * @return int Total amount
 */
function calculate_total_amount(int $reg_fee, int $copay_fee): int
{
    return $reg_fee + $copay_fee;
}

/**
 * POST /records - 建立病歷
 * Body: {pid, did, reg_fee, prescriptions: [{mid, quantity, dosage}]}
 * 角色: doctor, admin
 */
function handle_post(PDO $pdo): void
{
    require_role(['doctor', 'admin']);
    
    $body = read_json_body();
    $pid = $body['pid'] ?? null;
    $did = $body['did'] ?? null;
    $reg_fee = $body['reg_fee'] ?? null;
    $prescriptions = $body['prescriptions'] ?? [];
    
    if ($pid === null || $did === null || $reg_fee === null) {
        json_error('缺少必要參數 pid, did, reg_fee', 400);
    }
    
    $pid = (int)$pid;
    $did = (int)$did;
    $reg_fee = (int)$reg_fee;
    
    if ($reg_fee < 0) {
        json_error('reg_fee 不可為負數', 400);
    }
    
    if (!is_array($prescriptions) || empty($prescriptions)) {
        json_error('prescriptions 至少需要一筆', 400);
    }
    
    $result = db_transaction(function (PDO $pdo) use ($pid, $did, $reg_fee, $prescriptions) {
        // 檢查病人是否存在
        $stmt = $pdo->prepare('SELECT pid FROM patient WHERE pid = ?');
        $stmt->execute([$pid]);
        if (!$stmt->fetch()) {
            json_error('病人不存在', 404);
        }
        
        // 檢查醫師是否存在
        $stmt = $pdo->prepare('SELECT did FROM doctor WHERE did = ?');
        $stmt->execute([$did]);
        if (!$stmt->fetch()) {
            json_error('醫師不存在', 404);
        }
        
        // 驗證處方：不重複 mid、quantity > 0、藥品存在且 is_active=1
        $seen_mids = [];
        $copay_fee = 0;
        $prescription_details = [];
        
        foreach ($prescriptions as $index => $presc) {
            $mid = $presc['mid'] ?? null;
            $quantity = $presc['quantity'] ?? null;
            $dosage = $presc['dosage'] ?? '';
            
            if ($mid === null || $quantity === null) {
                json_error("第 " . ($index + 1) . " 筆處方缺少 mid 或 quantity", 400);
            }
            
            $mid = (int)$mid;
            $quantity = (int)$quantity;
            $dosage = trim((string)$dosage);
            
            if ($quantity <= 0) {
                json_error("第 " . ($index + 1) . " 筆處方 quantity 必須大於 0", 400);
            }
            
            if (in_array($mid, $seen_mids, true)) {
                json_error("第 " . ($index + 1) . " 筆處方 mid 重複", 400);
            }
            $seen_mids[] = $mid;
            
            // 檢查藥品是否存在且啟用
            $stmt = $pdo->prepare('SELECT mid, unit_price, is_nhi FROM medicine WHERE mid = ? AND is_active = 1');
            $stmt->execute([$mid]);
            $medicine = $stmt->fetch();
            
            if (!$medicine) {
                json_error("第 " . ($index + 1) . " 筆處方藥品不存在或已停用", 400);
            }
            
            // 計算自費金額 (使用 helper 函數)
            $unit_price = (int)$medicine['unit_price'];
            $is_nhi = (int)$medicine['is_nhi'];
            
            $copay_fee += calculate_prescription_copay($unit_price, $quantity, $is_nhi);
            
            $prescription_details[] = [
                'mid' => $mid,
                'quantity' => $quantity,
                'dosage' => $dosage,
                'snapshot_price' => $unit_price,
            ];
        }
        
        $total_amount = calculate_total_amount($reg_fee, $copay_fee);
        
        // 建立病歷
        $stmt = $pdo->prepare(
            'INSERT INTO medical_record (pid, did, reg_fee, copay_fee, total_amount) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$pid, $did, $reg_fee, $copay_fee, $total_amount]);
        $rid = (int)$pdo->lastInsertId();
        
        // 建立處方細節
        $stmt = $pdo->prepare(
            'INSERT INTO prescription_detail (rid, mid, snapshot_price, quantity, dosage) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($prescription_details as $detail) {
            $stmt->execute([$rid, $detail['mid'], $detail['snapshot_price'], $detail['quantity'], $detail['dosage']]);
        }
        
        return [
            'rid' => $rid,
            'pid' => $pid,
            'did' => $did,
            'reg_fee' => $reg_fee,
            'copay_fee' => $copay_fee,
            'total_amount' => $total_amount,
            'prescriptions' => $prescription_details,
        ];
    });
    
    json_ok($result, 201);
}