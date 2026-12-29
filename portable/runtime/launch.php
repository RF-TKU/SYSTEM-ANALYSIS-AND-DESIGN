<?php
declare(strict_types=1);
/**
 * 一鍵執行環境。由上一層的「啟動系統.cmd」「停止系統.cmd」「重設示範資料.cmd」呼叫。
 *   php launch.php start [--no-browser] | stop | reset [--yes]
 * 設定都以環境變數傳給網站，不會修改 textbook-exchange/.env；資料庫存在 runtime/data，與其他 MySQL 無關。
 */
const APP = __DIR__ . '/../textbook-exchange';
const DATA = __DIR__ . '/data';
const VARDIR = __DIR__ . '/var';
const STATE = VARDIR . '/state.json';
const DB = 'textbook_exchange';

$mode = $argv[1] ?? 'start';
if (!is_dir(VARDIR)) { mkdir(VARDIR); }
set_exception_handler(function (Throwable $e): void { say('[錯誤] ' . $e->getMessage()); exit(1); });
exit(match ($mode) { 'start' => start(), 'stop' => stop(), 'reset' => reset_data(), default => fail("不認得的指令：$mode") });

function say(string $s = ''): void { echo $s, PHP_EOL; }
function fail(string $s): int { say("[錯誤] $s"); return 1; }
function state(): ?array { return is_file(STATE) ? json_decode((string)file_get_contents(STATE), true) : null; }

function pdo(int $port): ?PDO
{
    try {
        return new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]);
    } catch (PDOException) {
        return null;
    }
}
/** 確認該埠的 MySQL 真的是這份環境的（比對 state.json 記錄的 server_uuid） */
function our_db(?array $s): ?PDO
{
    $p = $s ? pdo($s['db_port']) : null;
    return $p && $p->query('SELECT @@server_uuid')->fetchColumn() === $s['uuid'] ? $p : null;
}
function port_used(int $port): bool
{
    $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.3);
    if ($c) { fclose($c); return true; }
    return false;
}
function free_port(int $from): int
{
    for ($p = $from; $p < $from + 20; $p++) {
        if (port_used($p)) { continue; }
        $s = @stream_socket_server("tcp://127.0.0.1:$p");
        if ($s) { fclose($s); return $p; }
    }
    throw new RuntimeException("埠 $from 之後都被占用");
}
/** @return resource */
function run(array $cmd, string $cwd, string $log, ?array $env = null)
{
    $f = ['file', $log, 'a'];
    $p = proc_open($cmd, [['file', 'NUL', 'r'], $f, $f], $pipes, $cwd, $env, ['bypass_shell' => true]);
    if (!$p) { throw new RuntimeException('無法執行 ' . basename($cmd[0])); }
    return $p;
}
function wait_exit($p): int
{
    while (($s = proc_get_status($p))['running']) { usleep(200000); }
    return $s['exitcode'];
}
function php_cmd(array $args): array
{
    $ca = __DIR__ . '/php/cacert.pem';
    return [PHP_BINARY, '-d', "curl.cainfo=$ca", '-d', "openssl.cafile=$ca", ...$args];
}
function app_env_vars(int $db, int $web): array
{
    $key = VARDIR . '/app.key';
    if (!is_file($key)) { file_put_contents($key, bin2hex(random_bytes(32))); }
    if (!is_dir(VARDIR . '/sessions')) { mkdir(VARDIR . '/sessions'); }
    return array_merge(getenv(), [
        'APP_ENV' => 'local', 'APP_URL' => "http://127.0.0.1:$web", 'APP_KEY' => trim((string)file_get_contents($key)),
        'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$db, 'DB_NAME' => DB, 'DB_USER' => 'root', 'DB_PASS' => '',
        'MAIL_DRIVER' => 'log', 'MAIL_LOG_FILE' => '../runtime/var/mail.log', 'APP_LOG_FILE' => '../runtime/var/app.log',
        'SESSION_SAVE_PATH' => '../runtime/var/sessions', 'SESSION_SECURE' => 'auto', 'ALLOWED_EMAIL_SUFFIX' => '.edu.tw',
    ]);
}
function seed(int $db, int $web): bool
{
    $log = VARDIR . '/seed.log';
    @unlink($log);
    return wait_exit(run(php_cmd(['scripts/reset_db.php', '--seed']), APP, $log, app_env_vars($db, $web))) === 0;
}
function open_browser(string $url): void
{
    global $argv;
    if (!in_array('--no-browser', $argv, true)) { pclose(popen('start "" "' . $url . '"', 'r')); }
}
function remove_dir(string $d): void
{
    if (!is_dir($d)) { return; }
    foreach (array_diff(scandir($d), ['.', '..']) as $f) { is_dir("$d/$f") ? remove_dir("$d/$f") : unlink("$d/$f"); }
    rmdir($d);
}
/** MySQL 無法在含中文的路徑下啟動，因此在 ProgramData 建立指向本資料夾的英文連結（不需管理員權限，不會複製檔案） */
function ascii_root(): string
{
    if (preg_match('/^[\x21-\x7e]+$/', __DIR__)) { return __DIR__; }
    $link = (getenv('ProgramData') ?: 'C:\\ProgramData') . '\\textbook-runtime-' . substr(md5(strtolower(__DIR__)), 0, 8);
    if (!is_file("$link/launch.php")) {
        if (file_exists($link) || is_link($link)) { @rmdir($link); }
        pclose(popen('mklink /J "' . $link . '" "' . __DIR__ . '" >nul 2>&1', 'r'));
        clearstatcache();
        if (!is_file("$link/launch.php")) {
            throw new RuntimeException('無法建立英文路徑連結，請把整個資料夾移到純英文路徑（例如 C:\\textbook）再試一次');
        }
    }
    return $link;
}
function mysqld_args(): array
{
    $r = str_replace('\\', '/', ascii_root());
    return ["$r/mysql/bin/mysqld.exe", '--no-defaults', "--basedir=$r/mysql", "--datadir=$r/data",
        '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci'];
}

function start(): int
{
    if (!is_file(APP . '/public/index.php')) { return fail('找不到 textbook-exchange 資料夾，請把 runtime 和它放在同一層。'); }
    // 啟動視窗存在時會一直持有這個鎖；拿得到鎖卻還有程式在跑，代表上次視窗被直接關掉
    $lock = fopen(VARDIR . '/launcher.lock', 'c');
    $old = state();
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (!$old || !port_used($old['web_port'])) { say('系統正在啟動或停止中，請稍候。'); return 1; }
        say("系統已經在執行：http://127.0.0.1:{$old['web_port']}");
        open_browser("http://127.0.0.1:{$old['web_port']}");
        return 0;
    }
    if ($old) {
        say('上次沒有正常停止，先清理...');
        if (our_db($old)) {
            stop();
            // 只有確認是這份環境留下來的，才關掉它的網站程式
            if (isset($old['web_pid'])) { exec('taskkill /F /PID ' . (int)$old['web_pid'] . ' /FI "IMAGENAME eq php.exe" >nul 2>&1'); }
        }
        @unlink(STATE);
    }
    $sql = VARDIR . '/mysql.log';
    if (!is_file(DATA . '/.ready')) {
        say('第一次執行，正在建立資料庫（約需 1 分鐘內）...');
        remove_dir(DATA);
        if (wait_exit(run([...mysqld_args(), '--initialize-insecure'], ascii_root() . '/mysql', $sql)) !== 0) {
            return fail("資料庫建立失敗，請看 $sql");
        }
        touch(DATA . '/.ready');
    }
    $db = free_port(3317);
    $web = free_port(8000);
    say('正在啟動資料庫...');
    $my = run([...mysqld_args(), "--port=$db", '--bind-address=127.0.0.1', '--default-time-zone=+08:00', '--mysqlx=OFF',
        '--performance-schema=OFF', '--innodb-buffer-pool-size=64M', '--innodb-redo-log-capacity=32M', '--skip-log-bin'], ascii_root() . '/mysql', $sql);
    for ($i = 0, $pdo = null; $i < 120 && !($pdo = pdo($db)); $i++) {
        if (!proc_get_status($my)['running']) { return fail("資料庫無法啟動，請看 $sql"); }
        usleep(500000);
    }
    if (!$pdo) { proc_terminate($my); return fail("資料庫逾時未啟動，請看 $sql"); }
    file_put_contents(STATE, json_encode(['db_port' => $db, 'web_port' => $web, 'uuid' => $pdo->query('SELECT @@server_uuid')->fetchColumn()]));

    $seeded = VARDIR . '/../data/.seeded';
    if (!is_file($seeded)) {
        say('正在匯入示範資料...');
        if (!seed($db, $web)) { stop(); return fail('示範資料匯入失敗，請看 ' . VARDIR . '/seed.log'); }
        touch($seeded);
    }
    $mail = VARDIR . '/mail.log';
    file_put_contents($mail, '');
    $srv = run(php_cmd(['-S', "127.0.0.1:$web", '-t', 'public']), APP, VARDIR . '/web.log', app_env_vars($db, $web));
    file_put_contents(STATE, json_encode(['web_pid' => proc_get_status($srv)['pid']] + state()));
    for ($i = 0; $i < 50 && !port_used($web); $i++) { usleep(200000); }
    if (!port_used($web)) { stop(); return fail('網站無法啟動，請看 ' . VARDIR . '/web.log'); }

    say();
    say('==============================================================');
    say(" 系統已啟動：http://127.0.0.1:$web");
    say('--------------------------------------------------------------');
    say(' 示範帳號（密碼都是 Demo1234）');
    say('   買家    buyer1@demo.edu.tw');
    say('   賣家    seller1@demo.edu.tw');
    say('   管理員  admin@demo.edu.tw');
    say(' 登入時的 6 位數驗證碼會顯示在這個視窗下方，不會真的寄信。');
    say(' 使用期間請不要關閉這個視窗；結束請執行「停止系統.cmd」。');
    say('==============================================================');
    open_browser("http://127.0.0.1:$web");

    $pos = 0;
    while (proc_get_status($my)['running']) {
        if (!proc_get_status($srv)['running']) { stop(); return fail('網站程式意外結束，請看 ' . VARDIR . '/web.log'); }
        clearstatcache();
        if (filesize($mail) > $pos) {
            $new = (string)file_get_contents($mail, false, null, $pos);
            $end = strrpos($new, "\n");
            if ($end !== false) {
                $pos += $end + 1;
                foreach (explode("\n", trim(substr($new, 0, $end))) as $line) {
                    $m = json_decode($line, true);
                    if (!$m) { continue; }
                    $code = preg_match('/(?<!\d)\d{6}(?!\d)/', $m['body'], $x) ? "驗證碼 {$x[0]}" : $m['subject'];
                    say('[' . date('H:i:s') . "] {$m['to']}  >>  $code");
                }
            }
        }
        usleep(400000);
    }
    proc_terminate($srv);
    @unlink(STATE);
    say('系統已停止。');
    return 0;
}

function stop(): int
{
    $s = state();
    $pdo = our_db($s);
    if (!$pdo) { say('系統沒有在執行。'); return 0; }
    $pdo->exec('SHUTDOWN');
    $pdo = null;
    for ($i = 0; $i < 60 && port_used($s['db_port']); $i++) { usleep(500000); }
    if (port_used($s['db_port'])) { return fail('資料庫尚未關閉，請稍後再試。'); }
    say('系統已停止，資料已保存。');
    return 0;
}

function reset_data(): int
{
    global $argv;
    $s = state();
    if (!our_db($s)) { return fail('請先執行「啟動系統.cmd」，再重設資料。'); }
    if (!in_array('--yes', $argv, true)) {
        echo '這會刪除目前所有操作紀錄，恢復成最初的示範資料。確定請輸入 Y 後按 Enter：';
        if (strtoupper(trim((string)fgets(STDIN))) !== 'Y') { say('已取消，資料沒有變動。'); return 0; }
    }
    if (!seed($s['db_port'], $s['web_port'])) { return fail('重設失敗，請看 ' . VARDIR . '/seed.log'); }
    say('已恢復成示範資料，請重新登入。');
    return 0;
}
