<?php
declare(strict_types=1);
/**
 * 重建資料庫：刪除並重新建立 DB_NAME，匯入 database/schema.sql；加 --seed 會再執行 database/seed.php 產生測試資料。
 *   php scripts/reset_db.php [--seed] [--db=名稱]
 * 注意：會清空整個資料庫，只能用在開發／測試環境。
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$opts = getopt('', ['seed', 'db:', 'force']);
if (isset($opts['db'])) {
    putenv('DB_NAME=' . $opts['db']);
}

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/db_admin.php';

if (is_production() && !isset($opts['force'])) {
    fwrite(STDERR, "APP_ENV=production，拒絕重建資料庫（確定要執行請加 --force）\n");
    exit(1);
}

$name = env('DB_NAME', 'textbook_exchange');
reset_database($name);
echo "資料庫 {$name} 已重建\n";

if (isset($opts['seed'])) {
    $seed = BASE_PATH . '/database/seed.php';
    if (!is_file($seed)) {
        fwrite(STDERR, "找不到 database/seed.php\n");
        exit(1);
    }
    require $seed;
    echo "測試資料已匯入\n";
}
