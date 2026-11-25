# k6 壓力測試（A9：50 人同時登入、搜尋、上架、下單）

| 檔案 | 說明 |
|---|---|
| `loadtest.js` | k6 腳本。每個虛擬使用者（VU）重複：登入頁 → 密碼 → 信箱驗證碼 → 首頁 → 搜尋 → 商品頁 → 上架 → 下單 → 登出 |
| `data/accounts.csv`、`data/products.csv` | 由 `scripts/loadtest_prepare.php` 產生（每次重新準備都會覆蓋），不要手動編輯 |
| `results/` | 執行結果（`--summary-export` 的 JSON 與文字輸出），報告整理到 `docs/壓測報告.md` |

k6 版本：v2.4.0（Windows amd64，開發機的可攜版在 `C:\Users\user\textbook-dev-runtime\k6\k6-v2.4.0-windows-amd64\k6.exe`；其他電腦請到 https://github.com/grafana/k6/releases 下載 `k6-v*-windows-amd64.zip` 解壓即可，不用安裝）。以下用 `k6` 代表 k6.exe 的完整路徑。

## 1. 準備壓測資料（每次正式執行前都要做）

```bash
php scripts/loadtest_prepare.php --db=tx_load --reset --users=50
```

- 重建 `tx_load` 資料庫，建立 `loadtest01@load.edu.tw` … `loadtest50@load.edu.tw`（密碼 `Load1234`，已驗證）與 100 筆上架商品。
- 每個 VU 使用不同帳號：`VUS` 不可超過帳號數，否則同一帳號同時登入時驗證碼會互相作廢。
- 一定要加 `--reset` 重跑：下單頁不允許同一買家對同一商品重複下單，沿用上一輪的資料會出現 409。
- APP_ENV=production 時腳本會拒絕執行（壓測帳號的密碼是公開的）。

## 2. 啟動「測試模式」伺服器

壓測需要三個設定（都不能用在正式環境）：

| 設定 | 值 | 用途 |
|---|---|---|
| `APP_ENV` | `testing` | 只有 testing 模式才會啟用固定驗證碼（見 `src/otp.php`） |
| `TEST_FIXED_OTP` | `246810` | 登入驗證碼固定，k6 才能自動完成二步驟驗證 |
| `MAIL_DRIVER` | `log` | 不真的寄信，驗證碼只寫進紀錄檔（避免用掉 Gmail 額度） |
| `DB_NAME` | `tx_load` | 壓測專用資料庫 |

### 2-a 正式驗收：Laragon／XAMPP 的 Apache（建議）

`src/config.php` 的優先順序是「真正的環境變數 > .env」，最簡單的做法是**暫時**改 `.env`（改之前先備份）：

```
APP_ENV=testing
TEST_FIXED_OTP=246810
MAIL_DRIVER=log
MAIL_LOG_FILE=storage/logs/mail_tx_load.log
DB_NAME=tx_load
```

改完重新整理網頁即生效（不用重開 Apache）。**壓測結束後一定要把 `.env` 改回原本內容**，並確認 `TEST_FIXED_OTP` 已刪除。

BASE_URL 依網站根目錄設定，例如 `http://localhost/textbook-exchange/public`（Laragon 也可能是 `http://textbook-exchange.test`）。

### 2-b 快速試跑：PHP 內建伺服器（只適合冒煙測試）

PowerShell：

```powershell
cd textbook-exchange
$env:APP_ENV='testing'; $env:TEST_FIXED_OTP='246810'; $env:MAIL_DRIVER='log'; $env:DB_NAME='tx_load'
$env:MAIL_LOG_FILE='storage/logs/mail_tx_load.log'; $env:SESSION_SECURE='false'
php -S 127.0.0.1:8106 -t public
```

bash：

```bash
APP_ENV=testing TEST_FIXED_OTP=246810 MAIL_DRIVER=log DB_NAME=tx_load \
MAIL_LOG_FILE=storage/logs/mail_tx_load.log SESSION_SECURE=false \
php -S 127.0.0.1:8106 -t public
```

> `php -S` 在 Windows 上是**單執行緒**（一次只處理一個請求，`PHP_CLI_SERVER_WORKERS` 在 Windows 無效），50 人同時操作時請求會排隊，測出來的回應時間會比 Apache 差很多，**不能當正式驗收結果**。測完按 Ctrl+C 關掉伺服器。

## 3. 執行

```bash
# 冒煙測試：5 人、30 秒（先確認腳本與伺服器正常）
k6 run -e VUS=5 -e DURATION=30s tests/k6/loadtest.js

# 只測登入、首頁、通知、我的帳號（其他模組還沒好時）
k6 run -e MODE=smoke -e VUS=5 -e DURATION=30s tests/k6/loadtest.js

# 正式：50 人同時、持續 3 分鐘，結果存檔
k6 run -e BASE_URL=http://localhost/textbook-exchange/public -e VUS=50 -e DURATION=3m \
       --summary-export=tests/k6/results/full50_summary.json tests/k6/loadtest.js | tee tests/k6/results/full50_output.txt
```

PowerShell 沒有 `tee` 的話改用 `| Tee-Object -FilePath tests/k6/results/full50_output.txt`。

| 環境變數 | 預設 | 說明 |
|---|---|---|
| `BASE_URL` | `http://127.0.0.1:8106` | 網站網址（不含結尾 `/`） |
| `VUS` | `50` | 同時使用者數 |
| `DURATION` | `3m` | 持續時間（constant-vus） |
| `ITERATIONS` | — | 有設定時改成每個 VU 固定跑幾輪（per-vu-iterations） |
| `MODE` | `full` | `full`：首頁、搜尋、商品頁、上架、下單；`smoke`：首頁、通知、我的帳號 |
| `STEPS` | — | 自訂步驟（逗號分隔），例如 `home,search,listing`；登入與登出一定會做 |
| `THINK_TIME` | `1` | 每一步之間的思考時間（秒，實際為 0.5–1.5 倍隨機） |
| `OTP` | `246810` | 必須與伺服器的 `TEST_FIXED_OTP` 相同 |

## 4. 判讀

腳本內建的門檻（任何一項沒過，k6 會以非 0 結束並在 THRESHOLDS 顯示 ✗）：

| 門檻 | 對應 A9 |
|---|---|
| `http_req_duration{expected_response:true}` p(95) < 10000 ms | 主要頁面 10 秒內回應 |
| 每一頁 `http_req_duration{page:…}` p(95) < 10000 ms | 逐頁列出：login_form、login、otp、home、search、listing、sell_form、sell、order_form、order、logout |
| `http_req_failed` rate < 10% | 錯誤率低於 10%（HTTP 4xx/5xx、連線失敗） |
| `checks` rate > 90% | 功能錯誤也算：例如登入後沒進到驗證碼頁、上架或下單沒有導到結果頁 |

每一步的 check（✓／✗）會列在 TOTAL RESULTS；`flow_completed` 是完整走完一輪的次數，`flow_aborted` 是登入失敗而中斷的次數。

## 5. 注意事項

- 登入節流：同一 IP 15 分鐘內登入失敗 30 次會暫停登入。壓測全部來自同一台電腦，若前一輪有大量失敗，重新執行 `loadtest_prepare.php --reset` 即可清除。
- 壓測會真的寫入資料（上架、訂單、驗證碼），只能對 `tx_load` 這類測試資料庫執行。
- 結果只代表執行壓測那台電腦的效能；k6 與網站、MySQL 在同一台機器上會互搶 CPU，報告要寫明環境（見 `docs/壓測報告.md`）。
- 測完：關掉伺服器、把 `.env` 改回原狀；`tx_load` 可保留或刪除。

## 6. 2-c 多程序測試伺服器：nginx + php-cgi（Windows，建議用來取代 php -S）

`tests/k6/nginx/` 內有 `nginx.conf.template`、`start-pool.ps1`、`stop-pool.ps1`。需要 `<runtime>\php\php-cgi.exe` 與 `<runtime>\nginx\nginx.exe`（nginx.org 的 Windows 穩定版 zip 解壓即可）。

```powershell
powershell -File tests\k6\nginx\start-pool.ps1 [-Runtime C:\Users\user\textbook-dev-runtime] [-Workers 8] [-Port 8108] [-DbName tx_load]
# BASE_URL=http://127.0.0.1:8108 ，照第 3 節執行 k6
powershell -File tests\k6\nginx\stop-pool.ps1 [-Runtime ...] [-Workers 8]
```

- 啟動腳本會用程序環境變數（APP_ENV、TEST_FIXED_OTP、MAIL_DRIVER、DB_NAME…）啟動 N 個 php-cgi（127.0.0.1:9101…），**不需改 `.env`**，並產生 `<runtime>\nginx\conf\textbook.conf`。
- 必須設 `PHP_FCGI_MAX_REQUESTS=0`（腳本已設），nginx 不可開 `fastcgi_keep_conn`／upstream `keepalive`（Windows 的 php-cgi 一次只服務一條連線，閒置長連線會讓其他請求卡到逾時）。
- `stop-pool.ps1` 會停掉該 runtime 底下所有 nginx 與 php-cgi（不動 MySQL）。測完務必執行。
