<?php
/**
 * Database connection and common helpers
 * PDO connection to clinic_db with utf8mb4
 */

/**
 * Get PDO connection instance
 * @return PDO
 */
function get_pdo(): PDO
{
    static $pdo = null;
    
    if ($pdo === null) {
        $dsn = 'mysql:host=db;dbname=clinic_db;charset=utf8mb4';
        $username = 'root';
        $password = 'rootpassword';
        
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        
        try {
            $pdo = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            // Log error internally, don't expose details
            error_log('Database connection failed: ' . $e->getMessage());
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => '資料庫連線失敗'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    
    return $pdo;
}

/**
 * Return successful JSON response
 * @param mixed $data
 * @param int $code
 */
function json_ok(mixed $data, int $code = 200): never
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code($code);
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Return error JSON response
 * @param string $msg
 * @param int $code
 */
function json_error(string $msg, int $code = 400): never
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Read and parse JSON request body
 * @return array
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        json_error('無效的 JSON 格式', 400);
    }
    
    if (!is_array($data)) {
        json_error('JSON 內容必須為物件或陣列', 400);
    }
    
    return $data ?? [];
}

/**
 * Validate role from X-Role header
 * @param array $allowed_roles Allowed roles: 'admin', 'doctor', 'patient'
 * @return string The validated role
 */
function require_role(array $allowed_roles): string
{
    $role = $_SERVER['HTTP_X_ROLE'] ?? '';
    
    if ($role === '') {
        json_error('缺少 X-Role 標頭', 401);
    }
    
    if (!in_array($role, $allowed_roles, true)) {
        json_error('權限不足', 403);
    }
    
    return $role;
}

/**
 * Execute a database operation with error handling
 * @param callable $callback Function that receives PDO and returns data
 * @return mixed
 */
function db_transaction(callable $callback): mixed
{
    $pdo = get_pdo();
    
    try {
        $pdo->beginTransaction();
        $result = $callback($pdo);
        $pdo->commit();
        return $result;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Database error: ' . $e->getMessage());
        json_error('資料庫操作失敗', 500);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Application error: ' . $e->getMessage());
        json_error('伺服器內部錯誤', 500);
    }
}