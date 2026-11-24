<?php
declare(strict_types=1);

/**
 * 登入狀態與權限控管。
 * Session 欄位：
 *   user_id            已完成二步驟驗證的使用者
 *   pending_login      ['user_id'=>, 'at'=>, 'next'=>]  已通過密碼、等待登入驗證碼
 *   verify_user_id     已註冊、等待信箱驗證
 *   blocked_user_id    密碼正確但帳號被封鎖（供 appeal.php 提交封鎖申訴）
 */

/** 目前登入的使用者；被封鎖或不存在時自動登出並回傳 null */
function current_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return null;
    }
    $user = db_one('SELECT * FROM users WHERE id = ?', [(int)$id]);
    if ($user === null || $user['email_verified_at'] === null) {
        logout_user();
        return null;
    }
    if ($user['status'] === 'blocked') {
        logout_user();
        $_SESSION['blocked_user_id'] = (int)$user['id'];
        flash('error', '您的帳號已被封鎖' . ($user['blocked_reason'] ? '（原因：' . $user['blocked_reason'] . '）' : '') . '，如有疑問請提出申訴。');
        return null;
    }
    $cache = $user;
    return $cache;
}

function current_user_id(): ?int
{
    $u = current_user();
    return $u ? (int)$u['id'] : null;
}

function is_admin(): bool
{
    $u = current_user();
    return $u !== null && $u['role'] === 'admin';
}

/** 需要登入；未登入時導向登入頁，登入後回到原頁 */
function require_login(): array
{
    $u = current_user();
    if ($u === null) {
        if (wants_json()) {
            json_response(['ok' => false, 'error' => '請先登入'], 401);
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $base = base_path();
        $next = ($base !== '' && str_starts_with($uri, $base)) ? substr($uri, strlen($base)) : $uri;
        flash('info', '請先登入');
        redirect('login.php?next=' . rawurlencode(ltrim($next, '/')));
    }
    return $u;
}

/** 需要管理員權限 */
function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        abort(403);
    }
    return $u;
}

/** 二步驟驗證通過後正式登入 */
function login_user(array $user): void
{
    session_regenerate_id(true);
    unset($_SESSION['pending_login'], $_SESSION['verify_user_id'], $_SESSION['blocked_user_id']);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['login_at'] = time();
    // 換新的 CSRF token
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
}

function logout_user(): void
{
    unset($_SESSION['user_id'], $_SESSION['login_at'], $_SESSION['pending_login']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/** 登入嘗試次數限制：15 分鐘內同一信箱失敗 10 次或同一 IP 失敗 30 次即暫停 */
function login_throttled(string $email): bool
{
    $byEmail = (int)db_value('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$email]);
    $byIp = (int)db_value('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [client_ip()]);
    return $byEmail >= 10 || $byIp >= 30;
}

function record_login_attempt(string $email, bool $success): void
{
    db_insert('INSERT INTO login_attempts (email, ip, success) VALUES (?, ?, ?)', [$email, client_ip(), $success ? 1 : 0]);
}
