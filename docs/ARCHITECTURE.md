# 開發約定（所有模組必讀）

依據：`../第六組專案章程與團隊章程.pdf`、`../部署決策統整.md`。技術限制：PHP 8 + PDO、MySQL 8（相容 MariaDB 10.4+）、響應式網頁（不做原生 App）、繁體中文介面、直接支出 0 元。

## 1. 目錄

```
textbook-exchange/
  public/            網站根目錄（每個 .php 檔就是一頁）
    admin/           管理員後台
    api/             JSON 端點（給前端 fetch 用）
    assets/css|js/   app.css / app.js 為全站共用；模組專屬檔案另開
  src/               共用程式（不可從網址直接存取）
    bootstrap.php    每頁第一行 require；載入下列全部檔案
    config.php       env()：環境變數 > .env > 預設
    db.php           db(), db_one(), db_all(), db_value(), db_exec(), db_insert(), db_transaction()
    helpers.php      e(), url(), asset(), redirect(), input(), input_int(), flash(), abort(), json_response(), format_price(), pagination()...
    labels.php       各種狀態的中文對照常數（CONDITION_LABELS、ORDER_STATUS_LABELS…）＋ label()
    validation.php   is_edu_tw_email(), password_problem(), normalize_isbn(), is_valid_http_url(), length_problem(), parse_price()
    csrf.php         csrf_field(), csrf_token()；bootstrap 會對「所有 POST」自動檢查 token
    auth.php         current_user(), require_login(), require_admin(), is_admin(), login_user(), logout_user()
    otp.php          create_email_code(), verify_email_code(), code_resend_wait(), send_code_mail()
    mailer.php       send_mail($to, $subject, $body)（MAIL_DRIVER=log 時寫入 mail log）
    notify.php       notify($userId, $type, $message, $link), unread_notification_count()
    layout.php       render_header($title, ['css'=>[], 'js'=>[], 'narrow'=>bool]), render_footer(), field_error(), error_summary(), stars(), cover_img()
    price.php        price_suggest()（價格建議，跨模組介面）
    <模組>.php       各模組自己的領域函式，由該模組頁面 require_once
  database/schema.sql 完整資料表（唯一的結構來源）
  scripts/           CLI 工具（reset_db.php、備份還原、回測…）
  tests/             run.php（測試執行器）、lib/testlib.php、acceptance/*_test.php
  docs/              文件
  storage/logs/      紀錄檔（mail.log、app.log、測試結果）
```

## 2. 頁面骨架

```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';      // admin/、api/ 底下改成 '/../../src/bootstrap.php'
require_once __DIR__ . '/../src/orders.php';    // 需要模組函式時

$user = require_login();                         // 或 require_admin()；公開頁面用 current_user()
$errors = [];
if (is_post()) {                                 // CSRF 已由 bootstrap 檢查過
    ...驗證輸入 → 寫資料庫 → flash('success', '...') → redirect('xxx.php?id=..');   // PRG 模式
}
render_header('頁面標題', ['css' => ['orders.css']]);
?>
<section class="card">…<form method="post" action="<?= e(url('order.php?id=' . $id)) ?>"><?= csrf_field() ?>…</form></section>
<?php render_footer(); ?>
```

## 3. 必須遵守（B1 程式檢查重點，A9 驗收項目）

1. **SQL 一律用預處理語句**：`db_one('SELECT ... WHERE id = ?', [$id])`。不可把任何變數串進 SQL；動態排序／欄位用白名單。int 參數會自動以 PARAM_INT 綁定（LIMIT/OFFSET 可直接傳 int）。
2. **輸出一律 `e()`**：包含屬性值、URL、使用者輸入回填。網址用 `e(url('...'))`。不要輸出未跳脫的 HTML。
3. **每個 POST 表單放 `<?= csrf_field() ?>`**；fetch 用 `window.appFetch()`（自動帶 `X-CSRF-Token`）。會改資料的動作一律用 POST，不可用 GET 連結。
4. **權限**：每頁開頭檢查登入／擁有者／角色；別人的訂單、商品、共筆編輯頁要回 403 或 404。
5. **CSP 禁止 inline script**：JS 一律寫在 `public/assets/js/<模組>.js` 並以 `render_header(..., ['js'=>['x.js']])` 載入。不要用 `onclick=`。inline style 可以，但盡量用 class。
6. **介面為繁體中文**，手機寬度（360px）可正常操作；用 app.css 現有的 class（card、btn、btn-primary、form-group、form-row、alert、tag、table-wrap、list、book-card、grid grid-2/3…）。
7. **Email 只寄驗證碼與重要通知**（封鎖／解除封鎖、申訴結果）；其他一律用 `notify()` 站內通知。
8. 金額：新臺幣整數；平台**沒有金流**，只記錄雙方約定的付款方式。
9. 不提交 `.env`；不得在程式或文件中寫入真實密碼。
10. 錯誤處理：找不到資料 `abort(404)`、無權限 `abort(403)`；表單錯誤以 `$errors` 陣列回填顯示（`error_summary()`、`field_error()`）。

## 4. 資料表（詳見 database/schema.sql）

users、email_codes、login_attempts、isbn_cache、products、notes、wishlists、orders、order_messages、reviews、reports、appeals、notifications、price_records、admin_logs。
**schema.sql 由 lead 維護**。若模組需要新欄位／新表，不要直接改 schema.sql，請寫在 `database/patches/<模組>.sql`（ALTER/CREATE 語句）並在回報中說明，由 lead 合併。

## 5. 網址與模組分工（每個檔案只有一個負責模組，不要改別人的檔案）

| 模組 | 檔案 |
|---|---|
| lead（底層） | src/bootstrap, config, db, helpers, labels, validation, csrf, auth, otp, mailer, notify, layout, db_admin；public/register, verify-email, login, login-otp, logout, notifications, terms；assets/css/app.css、js/app.js；database/schema.sql；scripts/reset_db.php；tests/run.php、tests/lib/*、tests/acceptance/auth_test.php |
| listings（書目、上架、搜尋、願望清單） | src/isbn.php、src/listings.php；public/index.php、search.php、sell.php、listing.php、listing-edit.php、my-listings.php、wishlist.php、api/isbn.php；assets/css/listings.css、js/listings.js；scripts/isbn_batch_test.php；tests/acceptance/listings_test.php |
| orders（訂單、留言、評價、公開檔案） | src/orders.php、src/reviews.php；public/order-new.php、orders.php、order.php、review.php、user.php；assets/css/orders.css、js/orders.js；tests/acceptance/orders_test.php |
| admin（檢舉、申訴、黑名單、後台） | src/reports.php、src/admin.php；public/report.php、appeal.php、admin-setup.php、admin/*；assets/css/admin.css、js/admin.js；tests/acceptance/admin_test.php |
| notes-price（共筆、價格建議、測試資料、回測） | src/notes.php、src/price.php（改寫，保留函式簽名）；public/notes.php、note.php、note-new.php、note-edit.php、api/price.php；assets/css/notes.css、js/notes.js；database/seed.php；scripts/price_backtest.php；tests/acceptance/notes_price_test.php |
| account-ops（帳號設定、備份還原、壓測） | src/account.php；public/profile.php、forgot-password.php、reset-password.php；scripts/backup.ps1、restore.ps1、backup.sh、restore.sh、loadtest_prepare.php；tests/k6/*；tests/acceptance/account_test.php |
| docs | docs/*.md（ARCHITECTURE.md 除外）、README.md |

## 6. 跨模組介面（照這個約定實作，就不用等別人）

- **商品狀態**：`available` 上架中 → 賣家確認某筆訂單時改 `reserved` → 訂單完成改 `sold`；已確認的訂單被取消時改回 `available`。賣家自行下架 `removed`；管理員違規下架 `taken_down`。這些轉換由 orders 模組（訂單）與 admin 模組（違規下架）負責；listings 模組只負責上架、編輯、賣家自行下架／重新上架。
- **搜尋與列表只顯示**：`products.status = 'available'` 且賣家 `users.status = 'active'`。共筆只顯示 `notes.status = 'active'` 且作者正常。
- **下單入口**：商品頁（listing.php）放連結 `order-new.php?product_id={id}`（只有登入、非賣家本人、商品 available 時顯示）。
- **檢舉入口**：任何頁面放連結 `report.php?type={user|product|note|review|order}&id={id}`。放鳥（no_show）與交易糾紛（dispute）必須從訂單發起（type=order）。
- **申訴入口**：`appeal.php`（被封鎖者在登入頁會看到；內容被下架者 `appeal.php?type=takedown&related_id={id}`）。登入頁在密碼正確但帳號被封鎖時會設定 `$_SESSION['blocked_user_id']`。
- **公開個人頁**：`user.php?id={id}`（暱稱、學校、科系、平均評價、評價列表、上架中商品）。商品頁的賣家名稱連到這裡。
- **願望清單通知**：新商品上架（或重新上架）時，listings 模組呼叫自己的 `wishlist_notify_matches(array $product)`，以 ISBN 或「課程名稱＋教授」比對，用 `notify($uid, 'wishlist_match', '…', 'listing.php?id=…')` 通知（不通知賣家本人、超過 max_price 不通知）。
- **價格建議**：`price_suggest(string $isbn13, string $condition, ?int $originalPrice): array{low:?int, high:?int, median:?int, method:'history'|'rule'|'none', sample_size:int, label:string}`；前端用 `GET api/price.php?isbn=…&condition=…&original_price=…` 取得 JSON `{ok:true, suggestion:{…}}`。上架時把當下建議存進 products.suggested_low / suggested_high / suggested_method（G3 回測用）。
- **ISBN 帶入**：`GET api/isbn.php?isbn=…` 回傳 `{ok:true, book:{isbn13,title,authors,publisher,published_date,cover_url,source}}` 或 `{ok:false, error:'…'}`；查不到時賣家手動填寫，products.data_source 記錄來源（google / openlibrary / manual）。
- **成交價紀錄**：訂單變成 completed 時，orders 模組寫入 `price_records(isbn13, price, condition_grade, source='order', order_id, sold_at)`。
- **評價規則**：只有 completed 或 cancelled 的訂單可評價；買賣雙方各評一次（UNIQUE order_id+reviewer_id）；被隱藏（is_hidden=1）的評價不列入平均。
- **檢舉門檻**：同一使用者「成立的檢舉」（reports.status='resolved' 且 reported_user_id=該人）或「未處理檢舉」累計達 3 件時，後台儀表板列為「待審查使用者」。
- **共筆檢舉即下架**：對共筆的檢舉送出後，report.php 立即把 notes.status 改為 `hidden`（暫時下架待審）；管理員審查後改回 `active`（檢舉不成立）或 `taken_down`（成立）。
- **管理員操作紀錄**：所有後台變更寫入 admin_logs。
- **通知 type**：wishlist_match、order_new、order_confirmed、order_completed、order_cancelled、order_message、review_received、report_result、appeal_result、account、content_takedown。

## 7. 本機執行與測試

可攜式執行環境（僅開發測試用，位於 C:/Users/user/textbook-dev-runtime，不在版本庫內；說明見該資料夾的 README.txt）：
```
PHP  = C:/Users/user/textbook-dev-runtime/php/php.exe
MySQL 8.4 在 127.0.0.1:3307（root、無密碼）；開機後先執行 start-mysql.cmd，關機前執行 stop-mysql.cmd；mysql.exe / mysqldump.exe 在 mysql/bin/
```
- 跑測試（每個模組用自己的資料庫名稱與埠，避免互相干擾）：
  `"$PHP" tests/run.php --db=tx_<模組> --port=<埠> [--filter=<檔名關鍵字>] [--seed]`
  執行器會重建資料庫、啟動 `php -S`、執行 tests/acceptance/*_test.php、把結果存到 storage/logs/test_results_<db>.txt。
- 手動開站：`DB_NAME=tx_demo "$PHP" -S 127.0.0.1:8000 -t public`（先 `"$PHP" scripts/reset_db.php --db=tx_demo --seed`）
- 寫測試：看 tests/lib/testlib.php 開頭說明；有 make_user()、make_admin()、login_as()、make_product()、make_order()、TestClient（get/post/json，自動帶 CSRF）、mail_code_for()。測試名稱以驗收案例編號開頭，例如 `AC-ORD-03 …`。
- 驗收案例編號前綴：AUTH、ACC（帳號）、LST（上架／搜尋）、WSH（願望清單）、ISBN、ORD（訂單）、REV（評價）、RPT（檢舉）、ADM（後台）、APL（申訴）、NOTE（共筆）、PRC（價格建議）、SEC（資安）。
