<?php
declare(strict_types=1);

/** HTML 輸出跳脫。所有使用者可控的內容輸出前一律經過 e()（防 XSS）。 */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** 網站根目錄（public/）對應的 URL 前綴，例如 '' 或 '/textbook-exchange/public' */
function base_path(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $base = '';
    if (PHP_SAPI === 'cli' && !isset($_SERVER['SCRIPT_FILENAME'])) {
        return $base;
    }
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
    $publicDir = realpath(BASE_PATH . '/public') ?: '';
    $scriptFile = str_replace('\\', '/', $scriptFile);
    $publicDir = str_replace('\\', '/', $publicDir);
    if ($publicDir !== '' && str_starts_with(strtolower($scriptFile), strtolower($publicDir))) {
        $relative = substr($scriptFile, strlen($publicDir)); // 例如 /admin/users.php
        if ($relative !== '' && str_ends_with($scriptName, $relative)) {
            $base = substr($scriptName, 0, strlen($scriptName) - strlen($relative));
        }
    }
    return rtrim($base, '/');
}

/** 產生站內網址：url('listing.php?id=3')、url('admin/users.php') */
function url(string $path = ''): string
{
    return base_path() . '/' . ltrim($path, '/');
}

/** 站內資源網址（CSS/JS） */
function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string)filemtime($file) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

/** 完整網址（寄信用），以 APP_URL 為準 */
function absolute_url(string $path = ''): string
{
    $app = rtrim(env('APP_URL', '') ?? '', '/');
    if ($app === '') {
        $scheme = is_https() ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $app = $scheme . '://' . $host . base_path();
    }
    return $app . '/' . ltrim($path, '/');
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** 只允許站內相對路徑，避免開放式重新導向（open redirect） */
function safe_next(?string $next, string $fallback = 'index.php'): string
{
    $next = trim((string)$next);
    // 反斜線與控制字元（含 Tab）一律拒絕：瀏覽器會把 "/\evil.com"、"/<Tab>/evil.com" 正規化成 "//evil.com"（外部網站）
    if ($next === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $next) || preg_match('~[\\\\\x00-\x1F\x7F]~', $next)) {
        return $fallback;
    }
    return ltrim($next, '/');
}

/** 重新導向到站內路徑後結束 */
function redirect(string $path): never
{
    header('Location: ' . url(safe_next($path)));
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** 取得輸入（POST 優先），去頭尾空白；陣列輸入回傳預設值 */
function input(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/** 取得整數輸入；格式不對回傳 null */
function input_int(string $key): ?int
{
    $v = input($key);
    if ($v === '' || !preg_match('/^-?\d{1,10}$/', $v)) {
        return null;
    }
    return (int)$v;
}

/** 一次性提示訊息：type = success / error / info / warning */
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

/** 顯示錯誤頁並結束（403、404、419…） */
function abort(int $code, string $message = ''): never
{
    http_response_code($code);
    $defaults = [400 => '請求格式錯誤', 403 => '您沒有權限執行此操作', 404 => '找不到這個頁面或資料', 405 => '不允許的請求方式', 419 => '表單已過期或缺少安全驗證碼（CSRF token），請重新整理頁面後再送出', 429 => '操作太頻繁，請稍後再試', 500 => '系統發生錯誤，請稍後再試'];
    $message = $message !== '' ? $message : ($defaults[$code] ?? '發生錯誤');
    if (wants_json()) {
        json_response(['ok' => false, 'error' => $message], $code);
    }
    $level = ob_get_level();
    try {
        if (!function_exists('render_header') || headers_sent()) {
            throw new RuntimeException('no layout');
        }
        ob_start();
        render_header('錯誤 ' . $code);
        echo '<section class="card"><h1>錯誤 ' . $code . '</h1><p>' . e($message) . '</p><p><a class="btn" href="' . e(url('index.php')) . '">回首頁</a></p></section>';
        render_footer();
        ob_end_flush();
    } catch (Throwable) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        echo '<!DOCTYPE html><meta charset="utf-8"><title>錯誤 ' . $code . '</title><p>' . e($message) . '</p>';
    }
    exit;
}

function wants_json(): bool
{
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    return str_contains($accept, 'application/json') || str_contains($script, '/api/');
}

function json_response(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** 要求的連線是否來自本機（127.0.0.1 / ::1） */
function is_local_request(): bool
{
    $ip = client_ip();
    return in_array($ip, ['127.0.0.1', '::1'], true);
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function format_price(int|string|null $price): string
{
    if ($price === null || $price === '') {
        return '—';
    }
    return 'NT$ ' . number_format((int)$price);
}

function format_datetime(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    $t = strtotime($dt);
    return $t ? date('Y/m/d H:i', $t) : '';
}

/** 將字串截斷為指定字數（多位元組安全） */
function str_limit(?string $s, int $max): string
{
    $s = (string)$s;
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
}

/** 寫入應用程式紀錄檔 storage/logs/app.log */
function app_log(string $level, string $message, array $context = []): void
{
    $line = json_encode([
        'time' => now(),
        'level' => $level,
        'message' => $message,
        'context' => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    $file = project_path(env('APP_LOG_FILE', 'storage/logs/app.log') ?? 'storage/logs/app.log');
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/** 簡易分頁：回傳 [page, perPage, offset] */
function pagination(int $perPage = 20): array
{
    // 上限 100000：避免超大頁碼讓 OFFSET 溢位成浮點數（造成 500，非正式環境還會顯示錯誤細節）
    $page = min(100000, max(1, (int)($_GET['page'] ?? 1)));
    return [$page, $perPage, ($page - 1) * $perPage];
}

/** 分頁連結 HTML；$query 為目前的查詢參數 */
function pagination_links(int $page, int $perPage, int $total, array $query = []): string
{
    $pages = (int)ceil($total / max(1, $perPage));
    if ($pages <= 1) {
        return '';
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
    $html = '<nav class="pagination" aria-label="分頁">';
    for ($i = 1; $i <= $pages; $i++) {
        $q = http_build_query(array_merge($query, ['page' => $i]));
        $html .= $i === $page
            ? '<span class="current" aria-current="page">' . $i . '</span>'
            : '<a href="' . e($script . '?' . $q) . '">' . $i . '</a>';
    }
    return $html . '</nav>';
}
