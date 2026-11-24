<?php
declare(strict_types=1);
/**
 * 驗收測試執行器：重建測試資料庫 → 啟動 PHP 內建伺服器 → 執行 tests/acceptance/*_test.php → 輸出並保存結果。
 *
 *   php tests/run.php [--db=tx_test] [--port=8100] [--filter=auth,orders] [--no-reset] [--seed]
 *
 * 會設定：APP_ENV=testing、MAIL_DRIVER=log、MAIL_LOG_FILE=storage/logs/mail_<db>.log
 * 結果另存到 storage/logs/test_results_<db>.txt（作為測試紀錄）。
 * 多個人同時跑測試時，請各自用不同的 --db 與 --port。
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$opts = getopt('', ['db:', 'port:', 'filter:', 'no-reset', 'seed', 'keep-server']);
$db = $opts['db'] ?? 'tx_test';
$port = (int)($opts['port'] ?? 8100);
$filters = isset($opts['filter']) ? array_filter(array_map('trim', explode(',', (string)$opts['filter']))) : [];
$root = dirname(__DIR__);

$env = [
    'APP_ENV'       => 'testing',
    'DB_NAME'       => $db,
    'MAIL_DRIVER'   => 'log',
    'MAIL_LOG_FILE' => "storage/logs/mail_{$db}.log",
    'APP_LOG_FILE'  => "storage/logs/app_{$db}.log",
    'APP_URL'       => "http://127.0.0.1:{$port}",
    'TEST_BASE_URL' => "http://127.0.0.1:{$port}",
    'SESSION_SECURE' => 'false',
];
foreach ($env as $k => $v) {
    putenv("{$k}={$v}");
}

require __DIR__ . '/lib/testlib.php';
require BASE_PATH . '/src/db_admin.php';

if (!isset($opts['no-reset'])) {
    reset_database($db);
    if (isset($opts['seed']) && is_file(BASE_PATH . '/database/seed.php')) {
        require BASE_PATH . '/database/seed.php';
    }
}
@unlink(mail_log_file());

// 啟動 PHP 內建伺服器
$serverLog = "{$root}/storage/logs/server_{$db}.log";
$proc = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', "{$root}/public"],
    [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
    $pipes,
    $root,
    array_merge(getenv(), $env)
);
if (!is_resource($proc)) {
    fwrite(STDERR, "無法啟動 PHP 內建伺服器\n");
    exit(1);
}
$ready = false;
for ($i = 0; $i < 100; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($proc);
    fwrite(STDERR, "伺服器在埠 {$port} 啟動失敗，請看 {$serverLog}\n");
    exit(1);
}

// 載入測試檔
$files = glob(__DIR__ . '/acceptance/*_test.php') ?: [];
sort($files);
foreach ($files as $file) {
    $base = basename($file, '_test.php');
    if ($filters && !array_filter($filters, fn($f) => str_contains($base, $f))) {
        continue;
    }
    $GLOBALS['__current_test_file'] = basename($file);
    require $file;
}

$results = [];
$pass = 0;
$failCount = 0;
$started = microtime(true);
foreach ($GLOBALS['__tests'] as $t) {
    $t0 = microtime(true);
    try {
        ($t['fn'])();
        $ok = true;
        $msg = '';
        $pass++;
    } catch (Throwable $e) {
        $ok = false;
        $where = $e instanceof AssertionFailed ? '' : ' [' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
        $msg = $e->getMessage() . $where;
        $failCount++;
    }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    $line = sprintf('%s  %s  (%s, %d ms)', $ok ? 'PASS' : 'FAIL', $t['name'], $t['file'], $ms) . ($ok ? '' : "\n      → " . $msg);
    echo $line . PHP_EOL;
    $results[] = $line;
}

$summary = sprintf("\n共 %d 項：通過 %d、失敗 %d（%.1f 秒）｜資料庫 %s｜%s", $pass + $failCount, $pass, $failCount, microtime(true) - $started, $db, date('Y-m-d H:i:s'));
echo $summary . PHP_EOL;
file_put_contents("{$root}/storage/logs/test_results_{$db}.txt", implode(PHP_EOL, $results) . PHP_EOL . $summary . PHP_EOL);

if (!isset($opts['keep-server'])) {
    proc_terminate($proc);
    proc_close($proc);
}
exit($failCount > 0 ? 1 : 0);
