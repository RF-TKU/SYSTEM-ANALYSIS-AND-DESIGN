<?php
declare(strict_types=1);

/**
 * 讀取設定值。優先順序：真正的環境變數 > 專案根目錄的 .env > 預設值。
 * （測試時用環境變數覆寫 DB_NAME、MAIL_LOG_FILE 等，不必改 .env）
 */
function env(string $key, ?string $default = null): ?string
{
    static $file = null;
    if ($file === null) {
        $file = [];
        $path = dirname(__DIR__) . '/.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $pos = strpos($line, '=');
                if ($pos === false) {
                    continue;
                }
                $k = trim(substr($line, 0, $pos));
                $v = trim(substr($line, $pos + 1));
                // 未加引號的值，去掉行尾註解（空白後接 #）
                if ($v !== "" && $v[0] !== '"' && $v[0] !== "'") {
                    $v = trim((string)preg_replace("/\s+#.*$/", "", $v));
                }
                if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
                    $v = substr($v, 1, -1);
                }
                $file[$k] = $v;
            }
        }
    }
    $real = getenv($key);
    if ($real !== false) {
        return $real;
    }
    return $file[$key] ?? $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $v = env($key);
    if ($v === null || $v === '') {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

function app_env(): string
{
    return env('APP_ENV', 'local') ?? 'local';
}

function is_production(): bool
{
    return app_env() === 'production';
}

/** 專案內路徑：相對路徑一律以專案根目錄為基準 */
function project_path(string $relative): string
{
    if (preg_match('~^([A-Za-z]:[\\\\/]|/)~', $relative)) {
        return $relative; // 已是絕對路徑
    }
    return BASE_PATH . '/' . ltrim($relative, '/\\');
}
