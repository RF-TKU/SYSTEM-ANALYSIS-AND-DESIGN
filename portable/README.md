# 一鍵執行環境

在 Windows 上點兩下就能啟動系統，不必安裝 XAMPP。操作方式與示範帳號見 [執行說明.txt](執行說明.txt)。

**PHP 與 MySQL 的執行檔約 170 MB，沒有放進版本庫。** 只下載版本庫還不能啟動，請向組員索取完整的 `runtime` 資料夾，或依下方步驟自行準備。

## 資料夾配置

把本資料夾的內容放到 `textbook-exchange` 的**上一層**：

```
任意資料夾/
├─ 啟動系統.cmd、停止系統.cmd、重設示範資料.cmd、執行說明.txt
├─ runtime/
│  ├─ launch.php        啟動程式（已在版本庫）
│  ├─ php/              需自行準備
│  ├─ mysql/            需自行準備
│  ├─ data/             第一次啟動時自動建立的資料庫
│  └─ var/              紀錄檔、驗證碼、Session（自動建立）
└─ textbook-exchange/   本專案（資料夾名稱必須相同）
```

## 自行準備執行檔

1. **PHP**（使用 8.4.28 NTS x64 測試）：從 <https://windows.php.net/download/> 下載 zip，解壓縮到 `runtime/php/`。把 `php.ini-development` 複製成 `php.ini`，設定 `extension_dir = "ext"`，並啟用 `curl`、`fileinfo`、`intl`、`mbstring`、`openssl`、`pdo_mysql`。
2. **CA 憑證**：從 <https://curl.se/docs/caextract.html> 下載 `cacert.pem`，放到 `runtime/php/`，ISBN 查詢會用到。
3. **MySQL**（使用 8.4.11 x64 測試）：從 <https://dev.mysql.com/downloads/mysql/> 下載 ZIP Archive，解壓縮到 `runtime/mysql/`，讓 `runtime/mysql/bin/mysqld.exe` 存在。
4. 電腦若沒有 Visual C++ 執行階段，需安裝 Microsoft Visual C++ Redistributable（x64）。

## 運作方式

- 設定以環境變數傳給網站，不讀取也不修改 `.env` 的對應設定；信件只寫入 `runtime/var/mail.log`，驗證碼顯示在啟動視窗。
- 網站從 8000 埠、MySQL 從 3317 埠開始找可用的埠，都只接受本機連線。MySQL 的 root 沒有密碼，**只供展示與開發，不可用於正式部署**。
- MySQL 無法在中文路徑下啟動。路徑含中文或空白時，會在 `C:\ProgramData` 建立 `textbook-runtime-xxxxxxxx` 連結指向 `runtime`，不需要時可直接刪除該連結。
