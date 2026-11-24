# D1 資料庫 ER 圖

| 項目 | 內容 |
|---|---|
| 專案 | 二手教科書與共筆智慧媒合系統 V1.0 |
| 文件版本 | V0.1（草稿，待產品負責人確認） |
| 日期 | 2026/11/24 |
| 依據 | `database/schema.sql`（唯一的結構來源，由 lead 維護）、章程 A7、docs/ARCHITECTURE.md 第 4、6 節 |
| 撰寫 | 文件組（AI 輔助草擬，待資料庫管理者洪義凱審閱） |

> 本文件反映 2026/11/24 的 `database/schema.sql`。各模組若以 `database/patches/<模組>.sql` 提出新欄位或新表，由 lead 合併進 schema.sql 後，本文件須同步更新並記錄於第 7 節。

---

## 1. 設計原則

| 項目 | 約定 |
|---|---|
| 資料庫 | MySQL 8.0 以上，相容 MariaDB 10.4 以上；引擎 InnoDB |
| 字元集 | `utf8mb4`／`utf8mb4_unicode_ci`（可存中文與表情符號） |
| 命名 | 表名為小寫複數、底線分隔（`users`、`order_messages`）；主鍵一律 `id`（`isbn_cache` 以 `isbn13` 為主鍵）；外鍵為 `<對象>_id` |
| 時間 | 一律為台灣時間：PHP 設定 `Asia/Taipei`，資料庫連線時執行 `SET time_zone = '+08:00'`；多數表有 `created_at`，會被修改的表另有 `updated_at`（自動更新） |
| 金額 | 新臺幣整數（`INT UNSIGNED`，單位：元）；平台不經手金流，金額只供紀錄 |
| 狀態 | 以 `ENUM` 存英文代碼，中文顯示文字集中在 `src/labels.php`（新增選項時兩邊同步修改） |
| 刪除行為 | 參照 `users`、`products`、`orders` 的外鍵皆為 `ON DELETE CASCADE`；依 ARCHITECTURE.md 的模組分工，V1.0 未規劃刪除帳號功能，違規帳號以「封鎖」處理，資料保留供申訴與稽核 |
| 機密資料 | 密碼只存 `password_hash()` 結果；驗證碼只存 HMAC-SHA256 雜湊 |

---

## 2. ER 圖

圖例：**實線**＝資料庫有外鍵約束（FOREIGN KEY）；**虛線**＝程式邏輯上的參照，資料庫未設外鍵（可為 NULL，或指向的表依其他欄位而定）。為了讓圖容易閱讀，欄位只列出主要欄位，`updated_at` 省略。

```mermaid
erDiagram
    users ||--o{ email_codes : "驗證碼"
    users ||--o{ products : "上架 seller_id"
    users ||--o{ notes : "分享共筆"
    users ||--o{ wishlists : "登記想買"
    users ||--o{ orders : "買家 buyer_id"
    users ||--o{ orders : "賣家 seller_id"
    products ||--o{ orders : "被下單"
    orders ||--o{ order_messages : "包含留言"
    users ||--o{ order_messages : "發送 sender_id"
    orders ||--o{ reviews : "評價（每單最多 2 則）"
    users ||--o{ reviews : "給評 reviewer_id"
    users ||--o{ reviews : "被評 reviewee_id"
    users ||--o{ reports : "檢舉人 reporter_id"
    users ||--o{ appeals : "申訴人"
    users ||--o{ notifications : "收件人"
    users ||--o{ admin_logs : "操作者 admin_id"
    users |o..o{ reports : "被檢舉者 reported_user_id"
    users |o..o{ reports : "處理者 handled_by"
    users |o..o{ appeals : "處理者 handled_by"
    users |o..o{ orders : "取消者 cancelled_by"
    orders |o..o{ reports : "佐證訂單 order_id"
    orders |o..o| price_records : "成交價 order_id"
    isbn_cache |o..o{ products : "書目快取 isbn13"
    wishlists }o..o{ products : "媒合比對（查詢時）"

    users {
        int id PK
        varchar email UK "小寫，須以 .edu.tw 結尾"
        varchar password_hash
        varchar nickname
        varchar school "使用者自填"
        varchar department "使用者自填"
        enum role "user / admin"
        enum status "active / blocked"
        datetime email_verified_at "NULL 表示尚未驗證"
        varchar blocked_reason
        datetime blocked_at
        datetime created_at
    }
    email_codes {
        int id PK
        int user_id FK
        enum purpose "verify_email / login / reset_password"
        char code_hash "HMAC-SHA256"
        tinyint attempts "輸錯 5 次失效"
        datetime expires_at
        datetime consumed_at "已使用或已作廢"
        datetime created_at
    }
    login_attempts {
        int id PK
        varchar email "不設外鍵"
        varchar ip
        tinyint success
        datetime created_at
    }
    isbn_cache {
        char isbn13 PK
        tinyint found "0 表示查無"
        varchar title
        varchar authors
        varchar publisher
        varchar published_date
        varchar cover_url
        enum source "google / openlibrary / none"
        datetime fetched_at
    }
    products {
        int id PK
        int seller_id FK
        char isbn13
        varchar title
        varchar authors
        varchar edition "版次"
        varchar cover_url
        enum data_source "google / openlibrary / manual"
        varchar course_name
        varchar professor
        varchar school "上架時複製賣家學校"
        enum condition_grade "new / like_new / good / fair / poor"
        tinyint has_notes
        int price "售價，大於 0"
        int original_price "選填"
        set trade_methods "meetup, shipping"
        varchar meetup_location
        enum status "available / reserved / sold / removed / taken_down"
        int suggested_low "上架當下建議下限"
        int suggested_high "上架當下建議上限"
        enum suggested_method "history / rule"
        datetime created_at
    }
    notes {
        int id PK
        int user_id FK
        varchar title
        varchar course_name
        varchar professor
        varchar school
        text description
        varchar external_url "只允許 http 或 https"
        enum status "active / hidden / taken_down / removed"
        datetime created_at
    }
    wishlists {
        int id PK
        int user_id FK
        char isbn13 "可為 NULL"
        varchar title_hint
        varchar course_name
        varchar professor
        int max_price "可為 NULL"
        datetime created_at
    }
    orders {
        int id PK
        int product_id FK
        int buyer_id FK
        int seller_id FK
        int price "下單當下價格快照"
        enum trade_method "meetup / shipping"
        enum payment_method "cash / transfer / cod / other"
        varchar payment_note
        varchar trade_note
        enum status "pending / confirmed / completed / cancelled"
        int cancelled_by "邏輯參照 users.id"
        varchar cancel_reason
        datetime confirmed_at
        datetime completed_at
        datetime cancelled_at
        datetime created_at
    }
    order_messages {
        int id PK
        int order_id FK
        int sender_id FK
        text body
        datetime created_at
    }
    reviews {
        int id PK
        int order_id FK "與 reviewer_id 組成唯一鍵"
        int reviewer_id FK
        int reviewee_id FK
        enum reviewer_role "buyer / seller"
        tinyint rating "1 到 5"
        varchar comment
        tinyint is_hidden "管理員隱藏"
        datetime created_at
    }
    reports {
        int id PK
        int reporter_id FK
        enum target_type "user / product / note / review / order"
        int target_id "依 target_type 指向不同表"
        int reported_user_id "邏輯參照 users.id"
        int order_id "邏輯參照 orders.id"
        enum reason "no_show / dispute / infringement / fake_info / harassment / other"
        text detail
        enum status "open / resolved / dismissed"
        varchar resolution
        text admin_note
        int handled_by "邏輯參照 users.id"
        datetime handled_at
        datetime created_at
    }
    appeals {
        int id PK
        int user_id FK
        enum appeal_type "block / takedown / report"
        int related_id "相關的商品、共筆或檢舉編號"
        text content
        enum status "pending / approved / rejected"
        text admin_reply
        int handled_by "邏輯參照 users.id"
        datetime handled_at
        datetime created_at
    }
    notifications {
        int id PK
        int user_id FK
        varchar type
        varchar message
        varchar link "站內相對路徑"
        tinyint is_read
        datetime created_at
    }
    price_records {
        int id PK
        char isbn13
        int price
        enum condition_grade
        enum source "order / simulated / imported"
        int order_id UK "邏輯參照 orders.id"
        datetime sold_at
        varchar note
        datetime created_at
    }
    admin_logs {
        int id PK
        int admin_id FK
        varchar action
        varchar target_type
        int target_id
        varchar detail
        datetime created_at
    }
```

### 2.1 基數說明

| 關聯 | 基數 | 說明 |
|---|---|---|
| users → products | 1 對多 | 一位賣家可上架多本書；每本書只屬於一位賣家 |
| products → orders | 1 對多 | 同一商品可能有多筆訂單（例如前一筆取消後再有人下單），但同時只會有一筆被賣家確認 |
| users → orders | 1 對多（兩條） | 同一使用者可以是買家（`buyer_id`）也可以是賣家（`seller_id`）；`seller_id` 與商品的賣家相同，冗餘存放以便查詢「我賣出的訂單」 |
| orders → reviews | 1 對 0～2 | `UNIQUE (order_id, reviewer_id)`：買家與賣家對同一筆訂單各評一次 |
| orders → price_records | 1 對 0～1 | `UNIQUE (order_id)`：訂單完成時寫入一筆；模擬或匯入的紀錄 `order_id` 為 NULL |
| isbn_cache → products | 0～1 對多 | 以 `isbn13` 對應，未設外鍵：手動填寫的商品可能從未查詢過 API |
| wishlists ↔ products | 多對多（查詢時） | 不是資料庫關聯，而是新商品上架時以 `isbn13` 或「`course_name`＋`professor`」比對，比對成功即發送通知 |
| reports → 被檢舉對象 | 多對 1（多型） | `target_type` 決定 `target_id` 指向 `users`、`products`、`notes`、`reviews` 或 `orders`，因此無法設外鍵，由程式檢查 |
| appeals → 相關對象 | 多對 0～1（多型） | `appeal_type = takedown` 時 `related_id` 指向被下架的商品或共筆；`report` 時指向檢舉；`block` 時可為 NULL |
| login_attempts | 獨立 | 以信箱字串記錄，刻意不設外鍵，才能記錄「不存在的帳號」的嘗試 |

---

## 3. 各表說明

### 3.1 users（會員）

管理員與一般會員共用此表，以 `role` 區分（部署決策 #7）。

| 欄位 | 說明 |
|---|---|
| `email` | 一律轉小寫儲存，`UNIQUE`（一個信箱一個帳號，A7）；註冊時檢查網域以 `.edu.tw` 結尾（部署決策 #4） |
| `password_hash` | `password_hash()` 產生的雜湊，登入時若演算法更新會自動重新雜湊 |
| `nickname`、`school`、`department` | 公開顯示的資料，學校與科系由使用者自填；信箱不公開 |
| `role` | `user` 一般會員／`admin` 管理員 |
| `status` | `active` 正常／`blocked` 已封鎖（黑名單）；被封鎖者不能登入，商品與共筆不出現在列表 |
| `email_verified_at` | 完成信箱驗證的時間；NULL 代表尚未驗證，不能登入 |
| `blocked_reason`、`blocked_at` | 封鎖原因與時間，登入頁會顯示原因並提供申訴入口 |

### 3.2 email_codes（驗證碼）

信箱驗證、登入一次性驗證碼（二步驟驗證）與重設密碼共用。

| 欄位 | 說明 |
|---|---|
| `purpose` | `verify_email`（30 分鐘有效）、`login`、`reset_password`（預設 10 分鐘，`OTP_TTL_MINUTES`） |
| `code_hash` | 6 位數驗證碼的 HMAC-SHA256 雜湊（金鑰為 `.env` 的 `APP_KEY`），資料庫不存明碼 |
| `attempts` | 輸錯次數，達 5 次即失效 |
| `consumed_at` | 驗證成功、過期、輸錯過多或寄出新碼時填入；只有 `consumed_at IS NULL` 的最新一筆有效 |

### 3.3 login_attempts（登入嘗試）

記錄每次密碼登入的成功與失敗，用於「15 分鐘內同信箱失敗 10 次或同 IP 失敗 30 次即暫停」的防暴力破解機制。

### 3.4 isbn_cache（書目快取）

ISBN 查詢 Google Books → Open Library 的結果快取，減少 API 呼叫；`found = 0` 表示兩個來源都查無資料，`source = none`。

### 3.5 products（二手書商品，章程的 Products）

| 欄位 | 說明 |
|---|---|
| `isbn13` | 一律正規化為 13 碼（ISBN-10 會轉換） |
| `title`、`authors`、`publisher`、`cover_url` | 由 API 帶入或賣家手動填寫 |
| `edition` | 版次，賣家須確認（A8：避免買到錯誤版本） |
| `data_source` | 書目來源標示：`google`／`openlibrary`／`manual`（G2、A9：查不到者手動填寫並標示來源） |
| `course_name`、`professor` | 「教授＋課程」媒合依據（A1） |
| `school` | 上架時複製賣家學校，供依學校篩選 |
| `condition_grade` | 書況：全新、近全新、良好、普通、堪用 |
| `price`、`original_price` | 售價（必填，> 0）；原價（選填，供規則估算） |
| `trade_methods` | `SET` 型別，可同時接受面交與物流 |
| `status` | 見第 4.1 節狀態機；搜尋只顯示 `available` 且賣家 `active` |
| `suggested_low`、`suggested_high`、`suggested_method` | 上架當下的建議區間與方法（`history` 依歷史成交／`rule` 規則估算），供 G3 回測比對 |

### 3.6 notes（共筆，章程的 Notes）

共筆以免費分享為主，**V1.0 不開放檔案上傳**，只存外部連結與文字說明（部署決策 #6）。

| 欄位 | 說明 |
|---|---|
| `external_url` | 只允許 `http`／`https`（拒絕 `javascript:` 等），長度 500 字元內 |
| `status` | 見第 4.3 節；列表只顯示 `active` 且作者正常 |

### 3.7 wishlists（願望清單，章程的 Wishlists）

可用 `isbn13` 或「`course_name`＋`professor`」其中一種方式登記；`max_price` 有值時，售價超過者不通知。`title_hint` 為使用者自己的備註書名。

### 3.8 orders（訂單，章程的 Orders）

平台不經手金流，只記錄雙方約定的交易方式與付款方式（部署決策 #5）。

| 欄位 | 說明 |
|---|---|
| `price` | 下單當下的商品價格快照（賣家之後改價不影響訂單） |
| `trade_method` | `meetup` 面交／`shipping` 物流 |
| `payment_method`、`payment_note` | 面交付現、銀行轉帳、貨到付款、其他（只做紀錄） |
| `trade_note` | 面交時間地點或物流方式（提醒勿填完整地址） |
| `status` | 見第 4.2 節狀態機 |
| `cancelled_by`、`cancel_reason` | 取消者與原因 |
| `confirmed_at`、`completed_at`、`cancelled_at` | 各狀態的時間點 |

### 3.9 order_messages（訂單留言）

買賣雙方在訂單內的留言；依 A8，放鳥檢舉須附訂單留言紀錄，因此留言是重要佐證。

### 3.10 reviews（雙向評價，章程的 Reviews）

只有 `completed` 或 `cancelled` 的訂單可評價（A8）；`UNIQUE (order_id, reviewer_id)` 確保每人每單一次。`is_hidden = 1` 的評價（管理員查證為報復性評價）不列入平均分數。

### 3.11 reports（檢舉，章程的 Reports）

| 欄位 | 說明 |
|---|---|
| `target_type`、`target_id` | 被檢舉的對象（使用者、商品、共筆、評價、訂單） |
| `reported_user_id` | 被檢舉內容的擁有者，用於累計門檻（成立或未處理累計 3 件列為待審查使用者） |
| `order_id` | 放鳥（`no_show`）與交易糾紛（`dispute`）必須附訂單 |
| `reason` | 放鳥、交易糾紛、盜版／侵權、不實資訊、騷擾或不當言論、其他 |
| `status`、`resolution` | 見第 4.4 節；`resolution` 記錄處置：`takedown`、`block_user`、`hide_review`、`warn`、`restore`、`none` |
| `admin_note`、`handled_by`、`handled_at` | 管理員審查紀錄 |

### 3.12 appeals（申訴）

被封鎖（`block`）、內容被下架（`takedown`）或不服檢舉處理結果（`report`）時提出；狀態見第 4.5 節。

### 3.13 notifications（站內通知）

`type` 建議值：`wishlist_match`、`order_new`、`order_confirmed`、`order_completed`、`order_cancelled`、`order_message`、`review_received`、`report_result`、`appeal_result`、`account`、`content_takedown`。`link` 只存站內相對路徑（例如 `listing.php?id=3`）。

### 3.14 price_records（成交價紀錄）

價格建議的資料來源。`source = order` 為平台訂單完成時寫入；`simulated` 為模擬資料（G3 回測使用，報告須標明「以模擬資料驗證」）；`imported` 為外部公開成交價。

### 3.15 admin_logs（管理員操作紀錄）

封鎖、解除封鎖、下架、恢復、檢舉與申訴處理等後台變更都寫入此表，供稽核與結案紀錄使用。

---

## 4. 狀態流轉

### 4.1 products.status（商品）

```mermaid
stateDiagram-v2
    state "available 上架中" as available
    state "reserved 交易中" as reserved
    state "sold 已售出" as sold
    state "removed 已下架" as removed
    state "taken_down 違規下架" as taken_down
    [*] --> available : 賣家上架
    available --> reserved : 賣家確認某筆訂單
    reserved --> available : 已確認的訂單被取消
    reserved --> sold : 訂單完成
    available --> removed : 賣家自行下架
    removed --> available : 賣家重新上架
    available --> taken_down : 管理員違規下架
    reserved --> taken_down : 管理員違規下架
    removed --> taken_down : 管理員違規下架
    taken_down --> available : 下架申訴成立（管理員恢復）
    sold --> [*]
```

| 轉換 | 負責模組 |
|---|---|
| 上架、自行下架、重新上架 | listings（重新上架時也會觸發願望清單媒合通知）；交易中、已售出、違規下架的商品不可編輯 |
| `available` → `reserved` → `sold`／回到 `available` | orders |
| → `taken_down` | admin（`admin_product_takedown_tx()`）：除已是 `taken_down` 外，任何狀態（含 `sold`）都可違規下架；未結束的訂單會被取消並通知買家 |
| `taken_down` → `available` | admin（`admin_product_restore_tx()`）：下架申訴成立時恢復 |

### 4.2 orders.status（訂單）

```mermaid
stateDiagram-v2
    state "pending 待確認" as pending
    state "confirmed 已確認" as confirmed
    state "completed 已完成" as completed
    state "cancelled 已取消" as cancelled
    [*] --> pending : 買家下單
    pending --> confirmed : 賣家確認（商品改為 reserved）
    pending --> cancelled : 買家取消或賣家婉拒
    confirmed --> completed : 交易完成（商品改為 sold，寫入 price_records）
    confirmed --> cancelled : 取消（商品改回 available）
    completed --> [*] : 雙方可評價
    cancelled --> [*] : 雙方可評價
```

只有 `completed` 與 `cancelled` 的訂單可以評價（A8）。賣家確認其中一筆訂單時，同一商品其他待確認的訂單會自動取消並通知買家；取消訂單須填寫原因。只有賣家能執行「確認訂單」，不合法的狀態轉換會回錯誤訊息。

### 4.3 notes.status（共筆）

```mermaid
stateDiagram-v2
    state "active 公開" as active
    state "hidden 檢舉審查中" as hidden
    state "taken_down 違規下架" as taken_down
    state "removed 已刪除" as removed
    [*] --> active : 作者分享
    active --> hidden : 被檢舉（立即自動隱藏）
    hidden --> active : 管理員審查，檢舉不成立
    hidden --> taken_down : 管理員審查，檢舉成立
    active --> taken_down : 管理員直接下架
    taken_down --> active : 下架申訴成立
    active --> removed : 作者刪除
```

依部署決策 #6「有人檢舉就下架」，共筆一被檢舉即由 `report.php` 改為 `hidden`，管理員須在 2 個工作日內審查（A8，後台以 `REPORT_SLA_BUSINESS_DAYS = 2` 標示逾期）。檢舉不成立時，若該共筆沒有其他待處理檢舉才恢復 `active`。作者可對 `taken_down` 提出下架申訴（`appeal.php?type=takedown&related_id={id}`）。

### 4.4 reports.status（檢舉）

```mermaid
stateDiagram-v2
    state "open 待處理" as open
    state "resolved 檢舉成立" as resolved
    state "dismissed 檢舉不成立" as dismissed
    [*] --> open : 使用者送出檢舉
    open --> resolved : 管理員判定成立（takedown、block_user、hide_review、warn）
    open --> dismissed : 管理員判定不成立（restore、none）
```

`resolved` 且 `reported_user_id` 為同一人的檢舉，與 `open` 的檢舉合計達 3 件時，該使用者列入後台「待審查使用者」。

### 4.5 appeals.status（申訴）

```mermaid
stateDiagram-v2
    state "pending 待處理" as pending
    state "approved 申訴成立" as approved
    state "rejected 申訴駁回" as rejected
    [*] --> pending : 使用者提出申訴
    pending --> approved : 管理員核准（解除封鎖或恢復內容）
    pending --> rejected : 管理員駁回
```

申訴結果一律以站內通知（`appeal_result`）告知；**封鎖申訴**的結果另寄 Email（被封鎖者無法登入看站內通知）。核准封鎖申訴時解除封鎖；核准下架申訴時恢復內容（共筆改回 `active`、商品由 `taken_down` 改回 `available`）。

### 4.6 users 帳號狀態（補充）

```mermaid
stateDiagram-v2
    state "未驗證（email_verified_at 為 NULL）" as unverified
    state "active 正常" as active
    state "blocked 已封鎖" as blocked
    [*] --> unverified : 註冊
    unverified --> active : 完成信箱驗證
    active --> blocked : 管理員封鎖
    blocked --> active : 解除封鎖或封鎖申訴成立
```

「未驗證」不是 `status` 的值：資料庫中 `status` 預設為 `active`，是否已驗證以 `email_verified_at` 判斷。

---

## 5. 章程 A7 表名與實際表名對照

章程 A7 寫明拆分 Users、Products、Orders、Wishlists、Reviews、Reports、Notes 等資料表；實作沿用相同概念，表名改為小寫，並依功能需要增加 8 張輔助表。

| 章程 A7 表名 | 實際表名 | 備註 |
|---|---|---|
| Users | `users` | 管理員與一般會員共用，以 `role` 區分（部署決策 #7） |
| Products | `products` | 二手書商品 |
| Orders | `orders` | 另拆出 `order_messages` 存訂單留言 |
| Wishlists | `wishlists` | — |
| Reviews | `reviews` | — |
| Reports | `reports` | 申訴另拆為 `appeals` |
| Notes | `notes` | 只存外部連結＋文字說明，不存檔案 |

章程未列、實作新增的表：

| 實際表名 | 新增理由 | 對應需求 |
|---|---|---|
| `email_codes` | 信箱驗證碼與每次登入的一次性驗證碼（A7 二步驟驗證） | FR-02、FR-03、FR-07 |
| `login_attempts` | 登入失敗次數限制（帳號安全，A6） | FR-04 |
| `isbn_cache` | 書目 API 結果快取，降低免費 API 呼叫量 | FR-10 |
| `order_messages` | 放鳥檢舉須附訂單留言紀錄（A8） | FR-25 |
| `appeals` | 封鎖與下架申訴處理（D4） | FR-38、FR-39 |
| `notifications` | 寄信量受限，Email 以外的通知改站內通知（A7 替代方案） | FR-43 |
| `price_records` | 價格建議的歷史成交資料（G3），並區分平台成交與模擬資料 | FR-21、FR-22 |
| `admin_logs` | 後台操作稽核紀錄 | FR-37 |

---

## 6. 重要索引與唯一鍵

| 表 | 索引／唯一鍵 | 用途 |
|---|---|---|
| `users` | `UNIQUE (email)` | 一個信箱只能註冊一個帳號 |
| `email_codes` | `(user_id, purpose, created_at)` | 取最新一筆有效驗證碼、計算重寄間隔 |
| `login_attempts` | `(email, created_at)`、`(ip, created_at)` | 計算 15 分鐘內失敗次數 |
| `products` | `(isbn13)`、`(status, created_at)`、`(course_name)`、`(professor)`、`(seller_id)` | 搜尋、媒合與「我的上架」 |
| `wishlists` | `(isbn13)`、`(course_name, professor)` | 新商品上架時比對願望清單 |
| `orders` | `(product_id, status)`、`(buyer_id, status)`、`(seller_id, status)` | 重複下單檢查、我的訂單 |
| `reviews` | `UNIQUE (order_id, reviewer_id)`、`(reviewee_id, created_at)` | 每人每單一次、個人頁評價列表 |
| `reports` | `(status, created_at)`、`(target_type, target_id)`、`(reported_user_id, status)` | 後台待處理清單、累計門檻 |
| `price_records` | `(isbn13, sold_at)`、`UNIQUE (order_id)` | 價格建議查詢、避免同一訂單重複寫入 |

---

## 7. 修訂紀錄

| 版本 | 日期 | 修訂內容 | 修訂者 |
|---|---|---|---|
| V0.1 | 2026/11/24 | 初稿：依 2026/11/24 的 schema.sql（15 張表）繪製 | 文件組 |
