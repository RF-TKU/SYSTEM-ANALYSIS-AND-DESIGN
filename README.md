# 二手教科書與共筆智慧媒合系統 V1.0

> 資管三 B 第六組期末專案｜PHP 8 + PDO + MySQL 8 響應式網站｜直接支出 0 元

一個只限 `.edu.tw` 學校信箱註冊、每次登入都要通過信箱驗證碼的校園二手教科書媒合平台：以 **ISBN** 與 **「教授＋課程」** 媒合買賣雙方，用歷史成交紀錄提供 **定價建議**，並以 **雙向評價、檢舉與黑名單** 維持交易信用；另提供免費的 **共筆連結分享**。

---

## 目錄

1. [主要功能](#主要功能)
2. [技術架構](#技術架構)
3. [目錄結構](#目錄結構)
4. [快速開始（本機開發）](#快速開始本機開發)
5. [執行自動化測試](#執行自動化測試)
6. [文件索引](#文件索引)
7. [團隊分工](#團隊分工)
8. [開發規範摘要](#開發規範摘要)

---

## 主要功能

| 類別 | 功能 | 對應目標／成果 |
|---|---|---|
| 會員與驗證 | `.edu.tw` 信箱註冊（一個信箱一個帳號）、信箱驗證碼、**每次登入**都要輸入信箱一次性驗證碼（二步驟驗證）、忘記密碼、帳號設定 | G1／D2 |
| 書目與上架 | 輸入 ISBN 自動帶入書名、作者、封面（Google Books → Open Library，查不到時手動填寫並標示來源）、書況／版次／交易方式 | G1、G2／D2 |
| 搜尋與媒合 | 依 ISBN、書名、課程、教授搜尋；願望清單以 ISBN 或「課程＋教授」比對，新書上架時發送站內通知 | G1／D2 |
| 價格建議 | 上架時顯示建議售價區間；歷史成交不足 5 筆時以「規則估算」標示 | G3／D2 |
| 訂單 | 面交或物流；**平台不經手金流**，只記錄雙方約定的付款方式；訂單留言 | G1／D2 |
| 評價 | 只有「已完成」或「已取消」的訂單可以互評，每人每筆訂單一次 | G1／D2、D4 |
| 檢舉與申訴 | 放鳥、交易糾紛、盜版侵權等檢舉；被封鎖或內容被下架可申訴 | G1／D4 |
| 管理員後台 | 檢舉處理、黑名單封鎖與解除、違規下架、申訴處理、操作紀錄 | G1／D4 |
| 共筆分享 | 以**外部連結＋文字說明**免費分享（V1.0 不開放檔案上傳），被檢舉即暫時下架待審 | D2 |

完整需求編號見 [docs/D1-需求清單.md](docs/D1-需求清單.md)。

## 技術架構

| 層次 | 採用技術 | 說明 |
|---|---|---|
| 執行環境 | PHP 8.1 以上（需 `pdo_mysql`、`mbstring`、`curl`、`openssl`） | 本機部署（部署決策 #1），組內統一環境見 [D3-部署說明](docs/D3-部署說明.md) |
| 資料庫 | MySQL 8（相容 MariaDB 10.4 以上） | 字元集 `utf8mb4`；結構唯一來源為 `database/schema.sql` |
| 後端 | 原生 PHP＋PDO 預處理語句 | 不使用框架；共用函式放在 `src/`，每個頁面一個 `.php` 檔 |
| 前端 | HTML＋CSS＋原生 JavaScript | 響應式網頁（手機寬度 360px 可操作），CSP 禁止 inline script |
| 寄信 | PHPMailer＋Gmail SMTP（587／STARTTLS／應用程式密碼） | 開發與壓測用 `MAIL_DRIVER=log` 只寫紀錄檔 |
| 書目 API | Google Books → Open Library | 查詢結果快取在 `isbn_cache` 資料表；可選用免費的 `GOOGLE_BOOKS_API_KEY` |
| 測試 | 自製驗收測試執行器 `tests/run.php`；壓測用 k6 | 不需 PHPUnit；結果存於 `storage/logs/` |
| 版本控管 | GitHub 私有版本庫＋GitHub Projects＋GitHub Issues | 功能分支開發，合併前至少一位非作者審查（B1） |

安全機制摘要：全站 SQL 使用 PDO 預處理語句、輸出一律以 `e()` 跳脫、所有 POST 自動檢查 CSRF token（缺少或錯誤回應 419）、Content-Security-Policy 等安全標頭、Session Cookie 為 HttpOnly＋SameSite=Lax（Secure 依連線自動切換）、密碼以 `password_hash()` 儲存、驗證碼只存 HMAC-SHA256 雜湊、登入失敗次數限制。

## 目錄結構

各檔案的負責模組見 [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) 第 5 節。

```
textbook-exchange/
├─ public/                 網站根目錄（文件根目錄請指向這裡）
│  ├─ index.php            首頁（最新上架、熱門課程、最新共筆）
│  ├─ register.php、verify-email.php      註冊、信箱驗證
│  ├─ login.php、login-otp.php、logout.php   登入（信箱＋密碼 → 信箱一次性驗證碼）、登出
│  ├─ profile.php、forgot-password.php、reset-password.php   帳號設定、忘記密碼
│  ├─ search.php、sell.php、listing.php、listing-edit.php、my-listings.php、wishlist.php   找書、上架、願望清單
│  ├─ order-new.php、orders.php、order.php、review.php、user.php   訂單、留言、評價、公開個人頁
│  ├─ notes.php、note.php、note-new.php、note-edit.php   共筆
│  ├─ report.php、appeal.php   檢舉、申訴
│  ├─ notifications.php、terms.php   站內通知、使用規範
│  ├─ admin-setup.php      一次性管理員建立頁（建立後必須刪除）
│  ├─ admin/               管理後台：index、users、user、reports、report、listings、notes、reviews、appeals、logs
│  ├─ api/                 JSON 端點：isbn.php（書目帶入）、price.php（價格建議）
│  └─ assets/css、assets/js   app.css、app.js 為全站共用，另有各模組的 css／js
├─ src/                    共用程式（禁止從網址直接存取）
│  ├─ bootstrap.php        每頁第一行載入：設定、Session、CSRF、安全標頭、PHPMailer
│  ├─ config.php           env()：環境變數 > .env > 預設值
│  ├─ db.php               PDO 包裝：db_one()、db_all()、db_exec()、db_insert()、db_transaction()
│  ├─ isbn.php、listings.php、orders.php、reviews.php、reports.php、admin.php、notes.php、account.php   各模組領域函式
│  ├─ auth.php、otp.php、csrf.php、mailer.php、notify.php、validation.php、helpers.php、labels.php、layout.php
│  ├─ price.php            價格建議（跨模組介面）
│  └─ db_admin.php         重建資料庫用（只給 CLI 工具使用）
├─ database/
│  ├─ schema.sql           完整資料表結構（15 張表）
│  └─ seed.php             示範資料（全部為假資料，含模擬成交紀錄）
├─ scripts/
│  ├─ reset_db.php         重建資料庫（可加 --seed）
│  ├─ backup.ps1、restore.ps1（另有 backup.sh、restore.sh）   備份與還原
│  ├─ isbn_batch_test.php、isbn_sample_30.txt   G2 ISBN 批次帶入測試
│  ├─ price_backtest.php   G3 價格建議回測
│  └─ loadtest_prepare.php 壓測帳號與資料準備
├─ tests/
│  ├─ run.php              驗收測試執行器
│  ├─ lib/testlib.php      測試工具函式
│  ├─ acceptance/*_test.php   各模組驗收測試（auth、account、listings、orders、admin、notes_price）
│  └─ k6/                  壓測腳本 loadtest.js 與資料、結果
├─ docs/                   專案文件（見下方文件索引）
├─ portable/               Windows 一鍵執行環境（啟動程式與說明）
├─ storage/
│  ├─ logs/                紀錄檔（app.log、mail.log、測試結果）— 不提交
│  └─ backups/             資料庫備份檔 — 不提交
├─ .env.example            設定範本（複製成 .env 後修改；.env 不得提交）
├─ .htaccess               若文件根目錄指到專案根，擋住敏感檔案並導向 public/
└─ composer.json           PHP 版本與擴充需求、PHPMailer 相依套件
```

## 快速開始（本機開發）

以下為最短步驟，完整說明（環境選擇、Gmail 設定、手機測試、常見問題）請看 **[docs/D3-部署說明.md](docs/D3-部署說明.md)**。指令皆在**專案根目錄**的 PowerShell 執行；若 `php`、`mysql` 不在 PATH，請改用完整路徑（XAMPP 為 `C:\xampp\php\php.exe`、`C:\xampp\mysql\bin\mysql.exe`）。

### 1. 安裝環境

- 組內建議統一使用 **XAMPP（PHP 8.4 版）**，內附 Apache、MariaDB、phpMyAdmin（理由見 D3-部署說明第 2 節）。
- 確認 PHP 版本與擴充：

  ```powershell
  php -v        # 需 8.1 以上
  php -m        # 清單中需有 pdo_mysql、mbstring、curl、openssl
  ```

- PHPMailer：有 Composer 時執行 `composer install`（`composer.json` 已列出 `phpmailer/phpmailer`，會建立 `vendor/`，不提交）；沒有 Composer 時，把 PHPMailer 解壓縮到**專案旁邊**的 `../PHPMailer-master/`，程式會自動載入 `../PHPMailer-master/src`。

### 2. 複製設定檔

```powershell
copy .env.example .env
```

至少修改下列項目（各設定說明見 D3-部署說明第 5 節）：

| 設定 | 開發時建議值 |
|---|---|
| `DB_HOST`／`DB_PORT`／`DB_USER`／`DB_PASS` | 依本機資料庫（XAMPP 預設 `127.0.0.1`／`3306`／`root`／空白） |
| `DB_NAME` | `textbook_exchange` |
| `APP_KEY` | 32 字以上亂數，可用 `php -r "echo bin2hex(random_bytes(32));"` 產生 |
| `MAIL_DRIVER` | `log`（驗證碼寫入 `storage/logs/mail.log`，不真的寄信） |
| `GOOGLE_BOOKS_API_KEY` | 選填；不填時使用免金鑰端點（全球共用額度，常回 429，此時改由 Open Library 帶入） |

### 3. 建立資料庫並匯入結構

```powershell
php scripts/reset_db.php
```

會**刪除並重新建立** `.env` 中 `DB_NAME` 指定的資料庫，再匯入 `database/schema.sql`。也可以用 phpMyAdmin 建立 `utf8mb4_unicode_ci` 資料庫後匯入 `database/schema.sql`。

### 4.（可選）匯入示範資料

```powershell
php scripts/reset_db.php --seed
```

會重建資料庫並執行 `database/seed.php`：建立 12 個示範帳號（含一個**示範管理員**與一個已封鎖帳號，信箱皆為 `@demo.edu.tw` 假信箱）、30 本書目、40 筆商品，以及訂單、評價、共筆、檢舉與申訴；執行完畢會在畫面列出示範帳號與密碼。示範成交紀錄（`price_records.source = simulated`）屬**模擬資料**，報告引用時須標明。

> 匯入示範資料後已經有管理員，`admin-setup.php` 會拒絕再建立；第 6 步只在不使用示範資料的部署才需要。

### 5. 啟動網站

```powershell
php -S 127.0.0.1:8000 -t public
```

瀏覽器開啟 <http://127.0.0.1:8000/>。使用 XAMPP Apache 時，請把文件根目錄指向 `public/`（做法見 D3-部署說明第 4 節）。

`MAIL_DRIVER=log` 時，驗證碼在 `storage/logs/mail.log` 最後一行：

```powershell
Get-Content storage\logs\mail.log -Tail 1
```

### 6. 建立管理員

1. 在 `.env` 設定一組長亂數 `ADMIN_SETUP_TOKEN`。
2. **在執行網站的那台電腦上**用 `http://127.0.0.1:8000/admin-setup.php`（或 `localhost`）開啟，此頁只接受本機（`127.0.0.1`／`::1`）連線。
3. 輸入設定碼與管理員資料 → 完成信箱驗證 → 用二步驟登入確認可進入管理後台。
4. **刪除 `public/admin-setup.php`**（或移出 `public/`），並清空 `.env` 的 `ADMIN_SETUP_TOKEN`。

詳細步驟與注意事項見 D3-部署說明第 9 節。

## 執行自動化測試

```powershell
php tests/run.php --db=tx_test --port=8100
```

執行器會：

1. **刪除並重建** `--db` 指定的資料庫（不要填正式使用的 `textbook_exchange`）。
2. 以 `APP_ENV=testing`、`MAIL_DRIVER=log` 啟動 PHP 內建伺服器（`127.0.0.1:<port>`）。
3. 執行 `tests/acceptance/*_test.php` 的所有驗收案例，逐項顯示 `PASS`／`FAIL`。
4. 把結果存到 `storage/logs/test_results_<db>.txt`；有任何失敗時結束代碼為 1。

| 參數 | 說明 |
|---|---|
| `--db=名稱` | 測試資料庫名稱（預設 `tx_test`）；多人同時測試請各用不同名稱 |
| `--port=埠號` | 內建伺服器埠號（預設 `8100`）；多人同時測試請各用不同埠號 |
| `--filter=auth,orders` | 只執行檔名包含關鍵字的測試檔 |
| `--seed` | 重建後匯入 `database/seed.php` 示範資料 |
| `--no-reset` | 不重建資料庫，沿用現有資料 |
| `--keep-server` | 測試結束後不關閉內建伺服器（除錯用） |

測試名稱以驗收案例編號開頭（例如 `AC-AUTH-01`），測試紀錄的保存方式與編號規則見 [docs/測試計畫.md](docs/測試計畫.md)。

## 文件索引

| 文件 | 內容 | 對應成果 | 狀態 |
|---|---|---|---|
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | 開發約定、模組分工、跨模組介面 | D2 | 已完成 |
| [docs/D1-需求清單.md](docs/D1-需求清單.md) | 功能需求（FR）與非功能需求（NFR）編號表、範圍外項目 | D1 | V0.1 已完成（待產品負責人確認） |
| [docs/D1-ER圖.md](docs/D1-ER圖.md) | 資料庫 ER 圖、各表說明、狀態流轉 | D1 | V0.1 已完成（待產品負責人確認） |
| [docs/D1-驗收案例.md](docs/D1-驗收案例.md) | 驗收案例（AC-xxx-nn）與執行結果 | D1 | V0.2：自動測試 138 項全數通過（2026/11/26）；人工展示 MAN-01～14 待組員填寫 |
| [docs/D3-部署說明.md](docs/D3-部署說明.md) | 本機部署、Gmail 寄信、管理員建立、手機測試、上線前檢查 | D3 | V0.2：上線前檢查清單已依資安檢測報告補齊（待架構師與 D3 負責人審閱） |
| [docs/D3-使用者手冊.md](docs/D3-使用者手冊.md) | 一般會員操作說明 | D3 | V0.2：已同步重設驗證碼上限、封鎖時自動取消訂單（待審閱） |
| [docs/D3-管理員手冊.md](docs/D3-管理員手冊.md) | 管理後台操作、檢舉與申訴處理流程 | D3 | V0.2：已同步封鎖時自動取消訂單、admin-setup 處理方式（待審閱） |
| [docs/測試計畫.md](docs/測試計畫.md) | 測試分工、情境清單、缺陷追蹤、資安與可用性測試、G2／G3 驗證方法 | D2、D3 | V0.2：已補資安與壓測結果摘要；G2 本校書單正式驗證待組員執行（待測試協調者確認） |
| [docs/資安檢測報告.md](docs/資安檢測報告.md) | SQL Injection、XSS、CSRF 檢測結果 | D2 | 已完成：發現 5 項已全部修正，無未修正問題 |
| [docs/壓測報告.md](docs/壓測報告.md) | k6 模擬 50 人同時操作的結果 | D2 | 已完成：50 人 3 分鐘，錯誤率 0%、p95 0.22 秒，通過 A9 |
| [docs/備份還原演練紀錄.md](docs/備份還原演練紀錄.md) | mysqldump 備份與還原演練紀錄 | D3 | 已完成：15 張表筆數與 CHECKSUM 一致 |
| [docs/章程修訂建議.md](docs/章程修訂建議.md) | 依部署決策需修改的章程段落與待決事項 | — | 已完成（待組內確認） |
| [docs/開發進度與接續說明.md](docs/開發進度與接續說明.md) | 各模組進度與整合待辦（開發內部用） | — | lead 持續更新 |
| [docs/結案紀錄.md](docs/結案紀錄.md) | A9 結案條件檢核、交接清單 | D3 | V0.1：A9 已逐項檢核；人工展示、4 項待決事項與簽核待組員 |
| [docs/影片講稿.md](docs/影片講稿.md) | 期末操作展示影片的講稿與時間分配 | — | 草稿（待組內確認） |
| [portable/README.md](portable/README.md) | Windows 一鍵執行環境（不含 PHP、MySQL 執行檔） | — | 已完成 |

D1 的介面原型（Figma）不放在版本庫，請見共用雲端硬碟「二手書媒合專案」資料夾。

## 團隊分工

依章程 A6／B4（開發人員 6 人）與 A3（可交付成果主要負責人）整理。

| 成員 | 主要角色／兼任角色 | 承擔工作 | 備援人員 | 主責成果（A3） |
|---|---|---|---|---|
| 林承皓 | PM／專案經理（兼文件與交接） | 時程、預算、風險表、變更紀錄、跨角色協調、每月報告與結案文件 | 黃浩軒 | D1、D3 |
| 徐崧瀚 | 後端工程師一 | 會員註冊、Email 驗證與二步驟驗證登入、權限控管與帳號安全、雙向評價功能 | 王品翔 | D2 |
| 王品翔 | 後端工程師二 | ISBN 書目 API 串接、商品上架與搜尋、訂單流程（面交／物流）、願望清單媒合通知、共筆上架 | 徐崧瀚 | D2 |
| 洪義凱 | 資料庫管理者（兼測試協調者） | MySQL 資料表設計、價格建議計算、備份還原、測試計畫與缺陷追蹤 | 黃浩軒 | D1、D4 |
| 鄭光洲 | UI／前端設計師 | 響應式介面、上架與搜尋流程設計、使用者訪談與可用性測試安排 | 王品翔 | D1、D3 |
| 黃浩軒 | 系統架構師／資安（兼 PM 代理人） | 系統架構、主機（本機）部署、資安檢測（SQL Injection、XSS、CSRF）、管理員後台與黑名單 | 洪義凱 | D2、D3、D4 |

團隊外角色：**指導老師**同時擔任產品負責人（B5）、贊助者（B8）與敏捷教練（B9），不計入開發人員；以不同身分所做的決定在決策紀錄中分開標明。

> 註：A6 中鄭光洲的「20 人試用安排」因部署決策 #3（不試辦）改為組內可用性測試，詳見 [章程修訂建議](docs/章程修訂建議.md)。

## 開發規範摘要

完整約定見 [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)，合併前審查重點（B1）：

1. SQL 一律使用 PDO 預處理語句，不把任何變數串進 SQL。
2. 輸出一律經過 `e()` 跳脫。
3. 每個 POST 表單放 `<?= csrf_field() ?>`；會改資料的動作不可用 GET。
4. 每頁檢查登入、擁有者與角色。
5. JS 一律放外部檔案（CSP 禁止 inline script）。
6. `.env` 不提交；程式與文件不得出現真實密碼、真實使用者信箱，開發與測試一律使用假資料。
7. 資料表結構只改 `database/schema.sql`（由 lead 維護），模組需要的變更寫在 `database/patches/<模組>.sql`。
8. 使用 AI 工具輔助的程式與文件，須經人員閱讀與測試後才能合併，並在 PR 說明使用範圍。

---

本專案為課程作業，原始碼不對外授權（`composer.json` 標示 `proprietary`）。
