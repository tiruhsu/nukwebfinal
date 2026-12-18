# 診所掛號系統

管理員排班、病人掛號、醫師看診開藥，系統自動計算費用並存成病歷。

使用技術：HTML / CSS / JavaScript、PHP 8.2、MySQL 8.0、Docker

## 如何執行

先安裝並打開 [Docker Desktop](https://www.docker.com/products/docker-desktop/)，再到專案資料夾執行：

```bash
docker compose up -d --build
```

第一次啟動時，資料庫需要一點時間建立資料。

| 網址 | 用途 |
|---|---|
| http://localhost:8000 | 系統首頁 |
| http://localhost:8000/business_logic.html | 業務邏輯與 API 說明 |
| http://localhost:8000/db_test.php | 測試資料庫連線 |
| http://localhost:8081 | phpMyAdmin（帳號 `root`，密碼 `rootpassword`） |

停止：`docker compose down`

清空資料，重新匯入 `init.sql`：`docker compose down -v`，再重新啟動。

## 功能

在首頁右上角切換身分。

| 身分 | 可以做的事 |
|---|---|
| 病人 | 建立資料、看門診時刻表掛號、取消預約、查自己的病歷 |
| 醫師 | 看自己的門診和掛號名單、寫病歷開藥、查看診紀錄 |
| 管理員 | 管理班表、預約、醫師、病人、藥品 |

### 操作示範

1. **管理員**：到「班表」新增一個今天之後的班。
2. **病人**：輸入編號 `1`（張三），在門診時刻表點選醫師掛號。
3. **醫師**：在「我的門診」找到張三，按「看診」，開藥後存成病歷。
4. **病人**：到「我的病歷」查看處方和費用。

> `init.sql` 的測試班表只到 2026-12-20。之後要示範掛號，請先由管理員新增班表。

## 主要規則

- 同一位醫師在同一天的同一時段只能排一次班。
- 額滿、日期已過，或病人在同一時段已有預約時，不能掛號。
- 掛號時會用 `SELECT ... FOR UPDATE` 鎖住該班表，避免多人同時掛號時超過名額。
- 健保藥品免費，自費藥品收「單價 × 數量」。總金額 = 掛號費 + 自費藥費。
- 開藥時會把當下的單價存進 `snapshot_price`，之後藥品改價不會影響舊病歷。

## 資料庫設計

### ER Model

![ER Model](docs/er-model.png)

### 關聯綱要

底線是主鍵，箭頭從主鍵指向引用它的外來鍵。「預約」和「處方明細」是多對多關係，所以各自成為一張表。

![關聯綱要](docs/relational-schema.png)

## API

每個請求都要帶 `X-Role` 標頭，值為 `patient`、`doctor` 或 `admin`。

| 路徑 | GET | POST | PUT | DELETE |
|---|---|---|---|---|
| `/api/appointments.php` 預約 | 全部身分 | 病人、管理員 | | 病人、管理員 |
| `/api/schedules.php` 班表 | 全部身分 | 管理員 | 管理員 | 管理員 |
| `/api/records.php` 病歷 | 全部身分 | 醫師、管理員 | | |
| `/api/medicines.php` 藥品 | 全部身分 | 管理員 | 管理員 | |
| `/api/doctors.php` 醫師 | 全部身分 | 管理員 | 管理員 | |
| `/api/patients.php` 病人 | 醫師、管理員 | 病人、管理員 | 病人、管理員 | |

範例：

```bash
curl -H "X-Role: patient" http://localhost:8000/api/doctors.php
```

## 檔案結構

```text
├── docker-compose.yml    網站、MySQL、phpMyAdmin 的設定
├── Dockerfile            PHP 環境
├── init.sql              資料表、VIEW、測試資料
├── docs/                 ER Model 和關聯綱要圖
└── www/
    ├── index.html        前端頁面
    ├── style.css         前端樣式
    ├── app.js            前端程式：呼叫 API、更新畫面
    ├── business_logic.html
    ├── db_test.php       資料庫連線測試
    └── api/              後端 API
```

## 已知限制

本專案沒有登入功能，身分由前端切換並透過 `X-Role` 告訴後端，後端不會驗證是不是本人。實際上線前需要加上登入，並限制病人只能查詢自己的資料。
