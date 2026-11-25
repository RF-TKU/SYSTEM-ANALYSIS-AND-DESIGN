<?php
declare(strict_types=1);

/**
 * 每個頁面第一行：require __DIR__ . '/../src/bootstrap.php';（admin/、api/ 底下用 '/../../src/bootstrap.php'）
 * 負責：載入設定與共用函式、錯誤處理、安全標頭、Session、全站 POST 的 CSRF 檢查、PHPMailer 自動載入。
 */

define('BASE_PATH', dirname(__DIR__));

require __DIR__ . '/config.php';

date_default_timezone_set('Asia/Taipei');
mb_internal_encoding('UTF-8');

require __DIR__ . '/helpers.php';
require __DIR__ . '/labels.php';
require __DIR__ . '/db.php';
require __DIR__ . '/validation.php';
require __DIR__ . '/csrf.php';
require __DIR__ . '/mailer.php';
require __DIR__ . '/otp.php';
require __DIR__ . '/notify.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/price.php';   // 價格建議（跨模組介面）

// PHPMailer：優先使用 Composer（vendor/），否則使用 PHPMAILER_PATH 或專案旁的 PHPMailer-master/src
(function (): void {
    $autoload = BASE_PATH . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        return;
    }
    $dir = env('PHPMAILER_PATH', '') ?: dirname(BASE_PATH) . '/PHPMailer-master/src';
    $dir = project_path($dir);
    if (is_file($dir . '/PHPMailer.php')) {
        require_once $dir . '/Exception.php';
        require_once $dir . '/PHPMailer.php';
        require_once $dir . '/SMTP.php';
    }
})();

// 錯誤處理：正式環境不顯示錯誤細節，改寫入 storage/logs/app.log
error_reporting(E_ALL);
ini_set('display_errors', is_production() ? '0' : '1');
set_exception_handler(function (Throwable $e): void {
    app_log('error', $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, (string)$e . PHP_EOL);
        exit(1);
    }
    $msg = is_production() ? '' : $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    abort(500, $msg);
});

if (PHP_SAPI !== 'cli') {
    // 安全標頭（CSP 禁止 inline script；樣式允許 inline）
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header_remove('X-Powered-By');   // 不對外透露 PHP 版本（php.ini 的 expose_php 預設為 On）

    // Session Cookie：Secure 依環境切換（SESSION_SECURE=auto 時只在 HTTPS 下加 Secure，手機用區網 http 連線才登得進去）
    $secureSetting = strtolower(env('SESSION_SECURE', 'auto') ?? 'auto');
    $secure = $secureSetting === 'auto' ? is_https() : in_array($secureSetting, ['1', 'true', 'yes', 'on'], true);
    session_name('TXSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $sessionPath = env('SESSION_SAVE_PATH', '');
    if ($sessionPath) {
        session_save_path(project_path($sessionPath));
    }
    session_start();

    // 全站 POST 一律檢查 CSRF token（A9：缺少 CSRF token 的表單送出必須被拒絕）
    if (is_post() && !defined('SKIP_CSRF')) {
        csrf_verify();
    }
}
