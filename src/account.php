<?php
declare(strict_types=1);

/**
 * 帳號設定、修改密碼、忘記密碼（account-ops 模組）。
 * 由 public/profile.php、forgot-password.php、reset-password.php 以 require_once 載入。
 *
 * 忘記密碼的 Session 欄位：
 *   reset_user_id   真的寄出重設驗證碼的帳號 id；信箱不存在／未驗證／被封鎖時為 null（頁面顯示相同，但驗證必定失敗）
 *   reset_email     使用者輸入的信箱（只用來顯示遮罩後的信箱）
 *   reset_at        申請時間（RESET_SESSION_SECONDS 秒內有效）
 *   reset_fake_attempts  帳號不存在時模擬的錯誤次數（讓錯誤訊息與真的帳號一模一樣，防帳號列舉）
 */

const ACCOUNT_ROLE_LABELS = [
    'user'  => '一般會員',
    'admin' => '管理員',
];

/** 忘記密碼流程在 session 中的有效時間（驗證碼本身 10 分鐘有效，這裡多留一點緩衝） */
const RESET_SESSION_SECONDS = 1800;
/** 同一帳號 24 小時內最多寄出的重設密碼驗證碼組數（防長期暴力破解） */
const ACCOUNT_RESET_DAILY_LIMIT = 5;

/** 忘記密碼頁不論帳號是否存在都顯示這段訊息 */
const RESET_GENERIC_MESSAGE = '如果這個信箱是已完成驗證的帳號，我們已寄出重設密碼驗證碼（10 分鐘內有效）。請到信箱收信後在下方輸入；60 秒內不會重複寄送。';

/** 遮罩信箱：s1234567@mail.fy.edu.tw → s1******@mail.fy.edu.tw */
function mask_email(string $email): string
{
    if (!str_contains($email, '@')) {
        return str_repeat('*', 4);
    }
    [$local, $domain] = explode('@', $email, 2);
    return mb_substr($local, 0, 2) . str_repeat('*', max(2, mb_strlen($local) - 2)) . '@' . $domain;
}

/* ---------------------------------------------------------------- 個人資料 */

/**
 * 驗證並更新暱稱、學校、科系。
 * @return array{errors: array<string,string>, form: array<string,string>}
 */
function account_update_profile(int $userId, array $input): array
{
    $form = [
        'nickname'   => trim((string)($input['nickname'] ?? '')),
        'school'     => trim((string)($input['school'] ?? '')),
        'department' => trim((string)($input['department'] ?? '')),
    ];
    $errors = [];
    if ($p = length_problem($form['nickname'], '暱稱', 1, 30)) {
        $errors['nickname'] = $p;
    }
    if ($p = length_problem($form['school'], '學校', 1, 100)) {
        $errors['school'] = $p;
    }
    if ($p = length_problem($form['department'], '科系', 0, 100)) {
        $errors['department'] = $p;
    }
    if (!$errors) {
        db_exec(
            'UPDATE users SET nickname = ?, school = ?, department = ? WHERE id = ?',
            [$form['nickname'], $form['school'], $form['department'], $userId]
        );
    }
    return ['errors' => $errors, 'form' => $form];
}

/* ---------------------------------------------------------------- 修改密碼 */

/**
 * 檢查新密碼：符合 password_problem() 規則、兩次輸入一致。
 * @return array<string,string> 欄位 => 錯誤訊息
 */
function account_new_password_errors(string $new, string $confirm, string $field = 'new_password', string $confirmField = 'new_password_confirm'): array
{
    if ($p = password_problem($new)) {
        return [$field => $p];
    }
    if (!hash_equals($new, $confirm)) {
        return [$confirmField => '兩次輸入的新密碼不一致'];
    }
    return [];
}

/**
 * 已登入使用者修改密碼：需輸入正確的目前密碼。
 * 目前密碼輸錯會記入 login_attempts（與登入共用 15 分鐘 10 次的限制，避免用個人頁暴力猜密碼）。
 * @return array<string,string> 錯誤；空陣列表示成功
 */
function account_change_password(array $user, string $current, string $new, string $confirm): array
{
    if ($current === '') {
        return ['current_password' => '請輸入目前的密碼'];
    }
    if (login_throttled($user['email'])) {
        return ['current_password' => '密碼錯誤次數過多，請 15 分鐘後再試'];
    }
    if (!password_verify($current, $user['password_hash'])) {
        record_login_attempt($user['email'], false);
        return ['current_password' => '目前的密碼不正確'];
    }
    $errors = account_new_password_errors($new, $confirm);
    if ($errors) {
        return $errors;
    }
    if (hash_equals($current, $new)) {
        return ['new_password' => '新密碼不可與目前的密碼相同'];
    }
    account_set_password((int)$user['id'], $new);
    account_send_password_mail($user, 'changed');
    return [];
}

/** 寫入新的密碼雜湊 */
function account_set_password(int $userId, string $newPassword): void
{
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
}

/**
 * 密碼變更／重設的通知（A7：密碼變更屬重要通知，以 Email 寄送；另留一則站內通知）。
 * $kind = 'changed'（個人頁修改）或 'reset'（忘記密碼重設）
 */
function account_send_password_mail(array $user, string $kind): bool
{
    $when = date('Y/m/d H:i');
    $ip = client_ip();
    if ($kind === 'reset') {
        $subject = '【二手書媒合】您的密碼已重設';
        $what = '您的帳號已透過「忘記密碼」完成密碼重設';
    } else {
        $subject = '【二手書媒合】您的密碼已變更';
        $what = '您的帳號密碼已在「我的帳號」頁面變更';
    }
    $body = "{$user['nickname']} 您好：\n\n{$what}。\n\n時間：{$when}\n來源 IP：{$ip}\n\n"
        . "如果這是您本人的操作，請忽略這封信。\n如果不是您本人的操作，請立即使用「忘記密碼」重設密碼，並聯絡平台管理員。\n\n— 二手教科書與共筆智慧媒合系統";
    notify((int)$user['id'], 'account', $kind === 'reset' ? "您的密碼已於 {$when} 重設" : "您的密碼已於 {$when} 變更", 'profile.php');
    return send_mail($user['email'], $subject, $body);
}

/* ---------------------------------------------------------------- 忘記密碼 */

/**
 * 處理「忘記密碼」申請。不論帳號是否存在，呼叫端都顯示同樣的訊息並導向 reset-password.php。
 * 只有帳號存在、已驗證信箱、狀態正常，而且不在 60 秒重寄限制內時才真的寄信並記錄 reset_user_id。
 * @return bool 是否真的寄出驗證碼（只給測試／紀錄用，不可顯示給使用者）
 */
function password_reset_request(string $email): bool
{
    $email = normalize_email($email);
    $user = db_one('SELECT * FROM users WHERE email = ?', [$email]);
    $eligible = $user !== null && $user['status'] === 'active' && $user['email_verified_at'] !== null;

    $previousUserId = (int)($_SESSION['reset_user_id'] ?? 0);
    $_SESSION['reset_email'] = $email;
    $_SESSION['reset_fake_attempts'] = 0;

    if (!$eligible) {
        $_SESSION['reset_user_id'] = null;
        $_SESSION['reset_at'] = time();
        return false;
    }
    $uid = (int)$user['id'];
    if (code_resend_wait($uid, 'reset_password') > 0) {
        // 60 秒內不重寄；同一個 session 先前已替這個帳號申請過時，沿用原本的驗證碼
        if ($previousUserId !== $uid) {
            $_SESSION['reset_user_id'] = null;
            $_SESSION['reset_at'] = time();
        }
        return false;
    }
    // 防長期暴力破解：同一帳號 24 小時內最多寄 5 組重設驗證碼（超過時顯示相同訊息、不寄信）
    $today = (int)db_value("SELECT COUNT(*) FROM email_codes WHERE user_id = ? AND purpose = 'reset_password' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [$uid]);
    if ($today >= ACCOUNT_RESET_DAILY_LIMIT) {
        app_log('warning', '重設密碼申請超過每日上限', ['user_id' => $uid]);
        $_SESSION['reset_user_id'] = null;
        $_SESSION['reset_at'] = time();
        return false;
    }
    $code = create_email_code($uid, 'reset_password');
    $sent = send_code_mail($user, 'reset_password', $code);
    if (!$sent) {
        app_log('error', '重設密碼驗證碼寄送失敗', ['user_id' => $uid]);
    }
    // 注意：這裡不呼叫 session_regenerate_id()，否則「真的寄信」時才多出一個 Set-Cookie，可被用來列舉帳號
    $_SESSION['reset_user_id'] = $uid;
    $_SESSION['reset_at'] = time();
    return $sent;
}

/** 目前 session 是否有進行中的忘記密碼流程 */
function password_reset_active(): bool
{
    $at = (int)($_SESSION['reset_at'] ?? 0);
    return $at > 0 && time() - $at <= RESET_SESSION_SECONDS;
}

function password_reset_clear(): void
{
    unset($_SESSION['reset_user_id'], $_SESSION['reset_email'], $_SESSION['reset_at'], $_SESSION['reset_fake_attempts']);
}

/**
 * 帳號不存在時的「假驗證」：回傳與 verify_email_code() 完全相同格式與文字的錯誤，
 * 讓攻擊者無法從錯誤訊息分辨信箱是否註冊過。
 * @return array{ok: false, error: string}
 */
function password_reset_fake_verify(): array
{
    $attempts = (int)($_SESSION['reset_fake_attempts'] ?? 0);
    if ($attempts >= OTP_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => '驗證碼已失效，請重新取得驗證碼'];
    }
    $attempts++;
    $_SESSION['reset_fake_attempts'] = $attempts;
    if ($attempts >= OTP_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => '驗證碼錯誤已達 5 次，驗證碼已失效，請重新取得驗證碼'];
    }
    return ['ok' => false, 'error' => '驗證碼錯誤（剩餘 ' . (OTP_MAX_ATTEMPTS - $attempts) . ' 次）'];
}

/**
 * 以重設驗證碼設定新密碼。
 * @return array{ok: bool, errors: array<string,string>, blocked: bool}
 */
function password_reset_complete(string $code, string $new, string $confirm): array
{
    $errors = account_new_password_errors($new, $confirm, 'password', 'password_confirm');
    if ($errors) {
        // 密碼格式不對時不檢查驗證碼，避免白白消耗 5 次機會
        return ['ok' => false, 'errors' => $errors, 'blocked' => false];
    }
    $uid = (int)($_SESSION['reset_user_id'] ?? 0);
    $user = $uid > 0 ? db_one('SELECT * FROM users WHERE id = ?', [$uid]) : null;
    if ($user === null) {
        return ['ok' => false, 'errors' => ['code' => (string)password_reset_fake_verify()['error']], 'blocked' => false];
    }
    $result = verify_email_code($uid, 'reset_password', $code);
    if (!$result['ok']) {
        return ['ok' => false, 'errors' => ['code' => (string)$result['error']], 'blocked' => false];
    }
    // 驗證碼正確（已證明是信箱本人），但帳號在申請後被封鎖或尚未驗證 → 不允許重設
    if ($user['status'] !== 'active' || $user['email_verified_at'] === null) {
        password_reset_clear();
        if ($user['status'] === 'blocked') {
            $_SESSION['blocked_user_id'] = $uid; // 讓本人可以到 appeal.php 提出封鎖申訴
        }
        return ['ok' => false, 'errors' => ['code' => '此帳號目前無法重設密碼（帳號已被封鎖或尚未完成信箱驗證）。如有疑問請提出申訴。'], 'blocked' => true];
    }
    account_set_password($uid, $new);
    // 證明信箱所有權後，清除這個信箱累計的登入失敗次數，讓本人可以馬上用新密碼登入
    db_exec('DELETE FROM login_attempts WHERE email = ? AND success = 0', [$user['email']]);
    // 作廢其他尚未使用的重設碼
    db_exec("UPDATE email_codes SET consumed_at = NOW() WHERE user_id = ? AND purpose = 'reset_password' AND consumed_at IS NULL", [$uid]);
    account_send_password_mail($user, 'reset');
    password_reset_clear();
    return ['ok' => true, 'errors' => [], 'blocked' => false];
}
