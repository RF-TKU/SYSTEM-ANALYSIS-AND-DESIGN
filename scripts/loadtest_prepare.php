<?php
declare(strict_types=1);
/**
 * 壓力測試資料準備（A9：50 人同時登入、搜尋、上架、下單）。
 *
 *   php scripts/loadtest_prepare.php --db=tx_load [--users=50] [--products=2] [--reset] [--out=tests/k6/data]
 *
 *   --db        目標資料庫（必填，避免誤寫入正式資料庫）
 *   --users     壓測帳號數量（預設 50）：loadtest01@load.edu.tw … loadtest50@load.edu.tw，密碼一律 Load1234
 *   --products  每個壓測帳號預先上架幾本書（預設 2），讓搜尋、商品頁、下單有資料
 *   --reset     先重建整個資料庫（DROP + schema.sql）；不加時只更新壓測帳號，並重建這些帳號的上架商品
 *   --out       輸出 CSV 的資料夾（預設 tests/k6/data）：accounts.csv、products.csv，供 tests/k6/loadtest.js 讀取
 *
 * 帳號直接寫入資料庫並設為「已驗證、正常」；登入時仍要走二步驟驗證，
 * 壓測伺服器以 APP_ENV=testing + TEST_FIXED_OTP=246810 啟動時，驗證碼固定為 246810（見 src/otp.php）。
 * APP_ENV=production 時拒絕執行。
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$opts = getopt('', ['db:', 'users:', 'products:', 'reset', 'out:', 'force']);
if (empty($opts['db']) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)$opts['db'])) {
    fwrite(STDERR, "請用 --db=資料庫名稱 指定壓測資料庫（只能包含英數字與底線），例如 --db=tx_load\n");
    exit(1);
}
putenv('DB_NAME=' . $opts['db']);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/db_admin.php';

if (is_production() && !isset($opts['force'])) {
    fwrite(STDERR, "APP_ENV=production，拒絕建立壓測帳號（壓測帳號的密碼是公開的）\n");
    exit(1);
}

$dbName = (string)$opts['db'];
$userCount = max(1, min(999, (int)($opts['users'] ?? 50)));
$perUser = max(0, min(20, (int)($opts['products'] ?? 2)));
$outDir = project_path((string)($opts['out'] ?? 'tests/k6/data'));
$password = 'Load1234';
$t0 = microtime(true);

if (isset($opts['reset'])) {
    reset_database($dbName);
    echo "資料庫 {$dbName} 已重建\n";
} else {
    // 資料庫不存在時自動建立
    try {
        db();
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'Unknown database')) {
            reset_database($dbName);
            echo "資料庫 {$dbName} 不存在，已建立\n";
        } else {
            throw $e;
        }
    }
}

// 教科書樣本（課程＋教授，供搜尋與願望清單媒合）
$books = [
    ['資料庫系統概論', '資料庫系統', '王教授', 'Abraham Silberschatz', '東華書局'],
    ['統計學：觀念與應用', '統計學（一）', '林教授', '林惠玲', '雙葉書廊'],
    ['初級會計學', '會計學', '陳教授', '鄭丁旺', '自版'],
    ['經濟學原理', '經濟學', '張教授', 'N. Gregory Mankiw', '華泰文化'],
    ['計算機概論', '計算機概論', '李教授', '施威銘研究室', '旗標'],
    ['管理學', '管理學', '黃教授', 'Stephen P. Robbins', '華泰文化'],
    ['微積分', '微積分', '吳教授', 'James Stewart', '滄海書局'],
    ['行銷管理', '行銷管理', '劉教授', 'Philip Kotler', '華泰文化'],
    ['作業系統', '作業系統', '蔡教授', 'Abraham Silberschatz', '全華圖書'],
    ['Python 程式設計', '程式設計', '楊教授', '洪錦魁', '深智數位'],
];
$conditions = array_keys(CONDITION_LABELS);

$width = max(2, strlen((string)$userCount));
$hash = password_hash($password, PASSWORD_DEFAULT); // 同一個密碼，只算一次雜湊即可
$accounts = [];
$productsOut = [];

db_transaction(function () use ($userCount, $width, $hash, $password, $perUser, $books, $conditions, &$accounts, &$productsOut): void {
    for ($i = 1; $i <= $userCount; $i++) {
        $num = str_pad((string)$i, $width, '0', STR_PAD_LEFT);
        $email = "loadtest{$num}@load.edu.tw";
        db_exec(
            "INSERT INTO users (email, password_hash, nickname, school, department, role, status, email_verified_at)
             VALUES (?, ?, ?, '壓測大學', '資訊管理系', 'user', 'active', NOW())
             ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), status = 'active', role = 'user',
                                     blocked_reason = NULL, blocked_at = NULL,
                                     email_verified_at = COALESCE(email_verified_at, NOW())",
            [$email, $hash, "壓測帳號{$num}"]
        );
        $uid = (int)db_value('SELECT id FROM users WHERE email = ?', [$email]);
        // 清掉上一輪留下的驗證碼與登入失敗紀錄，避免重寄限制或登入節流影響壓測
        db_exec('DELETE FROM email_codes WHERE user_id = ?', [$uid]);
        db_exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
        // 重建這個帳號的上架商品（ON DELETE CASCADE 會一併刪除這些商品的訂單）
        db_exec('DELETE FROM products WHERE seller_id = ?', [$uid]);
        $accounts[] = ['email' => $email, 'password' => $password, 'user_id' => $uid, 'nickname' => "壓測帳號{$num}"];

        for ($k = 0; $k < $perUser; $k++) {
            $seq = ($i - 1) * $perUser + $k;
            $book = $books[$seq % count($books)];
            $core = '978957' . str_pad((string)(100000 + $seq % count($books)), 6, '0', STR_PAD_LEFT);
            $isbn = $core . isbn13_check_digit($core);
            $orig = 450 + 50 * ($seq % 8);
            $price = (int)round($orig * (0.35 + 0.05 * ($seq % 7)));
            $condition = $conditions[$seq % count($conditions)];
            $pid = db_insert(
                "INSERT INTO products (seller_id, isbn13, title, authors, publisher, edition, data_source, course_name, professor, school,
                                       condition_grade, has_notes, price, original_price, description, trade_methods, meetup_location, status)
                 VALUES (?, ?, ?, ?, ?, ?, 'manual', ?, ?, '壓測大學', ?, ?, ?, ?, ?, 'meetup,shipping', '圖書館一樓大門', 'available')",
                [$uid, $isbn, $book[0], $book[3], $book[4], '第 ' . (2 + $seq % 4) . ' 版', $book[1], $book[2],
                 $condition, $seq % 2, $price, $orig, '壓測用測試資料（由 scripts/loadtest_prepare.php 產生）。']
            );
            $productsOut[] = ['product_id' => $pid, 'seller_id' => $uid, 'isbn13' => $isbn, 'title' => $book[0], 'course_name' => $book[1]];
        }
    }
});

if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "無法建立輸出資料夾 {$outDir}\n");
    exit(1);
}

/** 寫出 CSV（UTF-8，無 BOM，LF 換行） */
function loadtest_write_csv(string $file, array $rows): void
{
    $fp = fopen($file, 'wb');
    if ($fp === false) {
        throw new RuntimeException("無法寫入 {$file}");
    }
    if ($rows) {
        fputcsv($fp, array_keys($rows[0]), ',', '"', '', "\n");
        foreach ($rows as $row) {
            fputcsv($fp, array_values($row), ',', '"', '', "\n");
        }
    }
    fclose($fp);
}

loadtest_write_csv($outDir . '/accounts.csv', $accounts);
loadtest_write_csv($outDir . '/products.csv', $productsOut);

$elapsed = microtime(true) - $t0;
printf(
    "已準備壓測資料：資料庫 %s、帳號 %d 個（%s … %s，密碼 %s）、上架商品 %d 筆（%.1f 秒）\n輸出：%s/accounts.csv、%s/products.csv\n",
    $dbName,
    count($accounts),
    $accounts[0]['email'],
    $accounts[count($accounts) - 1]['email'],
    $password,
    count($productsOut),
    $elapsed,
    $outDir,
    $outDir
);
