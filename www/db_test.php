<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <title>NuKWebFinal - Database Connection Test</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; }
        .success { color: green; }
        .error { color: red; }
        table { border-collapse: collapse; width: 100%; margin-top: 20px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
    </style>
</head>
<body>
    <h1>NuKWebFinal - Database Connection Test</h1>
    <p><a href="/">回首頁</a>　<a href="/business_logic.html">業務邏輯與 API 說明</a></p>
    
    <?php
    $host = 'db';
    $user = 'root';
    $password = 'rootpassword';
    $database = 'clinic_db';
    
    $conn = new mysqli($host, $user, $password, $database);
    
    if ($conn->connect_error) {
        echo "<p class='error'>連線失敗: " . $conn->connect_error . "</p>";
    } else {
        echo "<p class='success'>✅ 成功連線到 MySQL 資料庫: $database</p>";
        
        // 執行 SHOW TABLES
        $result = $conn->query("SHOW TABLES");
        
        if ($result) {
            echo "<h2>資料表清單</h2>";
            echo "<table>";
            echo "<tr><th>Tables_in_clinic_db</th></tr>";
            while ($row = $result->fetch_array()) {
                echo "<tr><td>" . htmlspecialchars($row[0]) . "</td></tr>";
            }
            echo "</table>";
            
            // 顯示各表筆數
            echo "<h2>各資料表筆數</h2>";
            echo "<table>";
            echo "<tr><th>資料表</th><th>筆數</th></tr>";
            $tables = ['doctor', 'patient', 'medicine', 'work_schedule', 'medical_record', 'prescription_detail', 'appointment'];
            foreach ($tables as $table) {
                $countResult = $conn->query("SELECT COUNT(*) as cnt FROM `$table`");
                if ($countResult) {
                    $countRow = $countResult->fetch_assoc();
                    echo "<tr><td>$table</td><td>" . $countRow['cnt'] . "</td></tr>";
                }
            }
            echo "</table>";
        } else {
            echo "<p class='error'>查詢失敗: " . $conn->error . "</p>";
        }
        
        $conn->close();
    }
    ?>
</body>
</html>