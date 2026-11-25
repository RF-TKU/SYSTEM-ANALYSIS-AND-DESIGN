<?php
declare(strict_types=1);

/**
 * 信箱驗證碼與登入一次性驗證碼（二步驟驗證）。
 * - 6 位數字、只存 HMAC-SHA256 雜湊
 * - 預設 10 分鐘有效（OTP_TTL_MINUTES），信箱驗證 30 分鐘
 * - 連續輸錯 5 次即失效，需重新取得
 * - 同一用途 60 秒內不可重複寄送
 */

const OTP_MAX_ATTEMPTS = 5;
const OTP_RESEND_SECONDS = 60;

function otp_hash(string $code): string
{
    $key = env('APP_KEY', '') ?: 'dev-only-insecure-key';
    return hash_hmac('sha256', $code, $key);
}

function otp_ttl_minutes(string $purpose): int
{
    return $purpose === 'verify_email' ? 30 : max(1, (int)(env('OTP_TTL_MINUTES', '10') ?? 10));
}

/** 產生新驗證碼（作廢同用途的舊碼），回傳明碼供寄信 */
function create_email_code(int $userId, string $purpose): string
{
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    // 壓力測試專用：只有 APP_ENV=testing 且設定 TEST_FIXED_OTP 時才使用固定驗證碼；正式環境絕不生效
    $fixed = (string)env('TEST_FIXED_OTP', '');
    if ($fixed !== '' && app_env() === 'testing' && preg_match('/^\d{6}$/', $fixed)) {
        $code = $fixed;
    }
    db_exec('UPDATE email_codes SET consumed_at = NOW() WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL', [$userId, $purpose]);
    db_insert(
        'INSERT INTO email_codes (user_id, purpose, code_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))',
        [$userId, $purpose, otp_hash($code), otp_ttl_minutes($purpose)]
    );
    return $code;
}

/** 距離可再次寄送還要幾秒（0 = 可以寄） */
function code_resend_wait(int $userId, string $purpose): int
{
    $row = db_one(
        'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age, consumed_at, attempts FROM email_codes
          WHERE user_id = ? AND purpose = ? ORDER BY id DESC LIMIT 1',
        [$userId, $purpose]
    );
    if ($row === null) {
        return 0;
    }
    // 上一組驗證碼已成功使用（例如剛登入又登出）→ 可立即寄新的
    if ($row['consumed_at'] !== null && (int)$row['attempts'] < OTP_MAX_ATTEMPTS) {
        return 0;
    }
    return max(0, OTP_RESEND_SECONDS - (int)$row['age']);
}

/**
 * 驗證使用者輸入的驗證碼。
 * @return array{ok: bool, error: ?string}
 */
function verify_email_code(int $userId, string $purpose, string $code): array
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    $row = db_one(
        'SELECT id, code_hash, attempts, expires_at < NOW() AS expired FROM email_codes
          WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL
          ORDER BY id DESC LIMIT 1',
        [$userId, $purpose]
    );
    if ($row === null) {
        return ['ok' => false, 'error' => '驗證碼已失效，請重新取得驗證碼'];
    }
    if ((int)$row['expired'] === 1) {
        db_exec('UPDATE email_codes SET consumed_at = NOW() WHERE id = ?', [(int)$row['id']]);
        return ['ok' => false, 'error' => '驗證碼已過期，請重新取得驗證碼'];
    }
    if ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) {
        db_exec('UPDATE email_codes SET consumed_at = NOW() WHERE id = ?', [(int)$row['id']]);
        return ['ok' => false, 'error' => '錯誤次數過多，驗證碼已失效，請重新取得驗證碼'];
    }
    // 先以條件式 UPDATE（原子操作）佔用一次嘗試機會，再比對驗證碼：
    // 避免多個同時送出的請求都讀到相同的 attempts，而繞過「輸錯 5 次即失效」的限制
    $id = (int)$row['id'];
    if (db_exec('UPDATE email_codes SET attempts = attempts + 1 WHERE id = ? AND consumed_at IS NULL AND attempts < ?', [$id, OTP_MAX_ATTEMPTS]) !== 1) {
        return ['ok' => false, 'error' => '驗證碼已失效，請重新取得驗證碼'];
    }
    if (strlen($code) !== 6 || !hash_equals($row['code_hash'], otp_hash($code))) {
        $attempts = (int)db_value('SELECT attempts FROM email_codes WHERE id = ?', [$id]);
        if ($attempts >= OTP_MAX_ATTEMPTS) {
            db_exec('UPDATE email_codes SET consumed_at = NOW() WHERE id = ? AND consumed_at IS NULL', [$id]);
            return ['ok' => false, 'error' => '驗證碼錯誤已達 5 次，驗證碼已失效，請重新取得驗證碼'];
        }
        return ['ok' => false, 'error' => '驗證碼錯誤（剩餘 ' . (OTP_MAX_ATTEMPTS - $attempts) . ' 次）'];
    }
    // 正確：作廢驗證碼，並退回剛才佔用的次數（attempts 只記錄輸錯的次數，與原本語意相同）
    if (db_exec('UPDATE email_codes SET consumed_at = NOW(), attempts = attempts - 1 WHERE id = ? AND consumed_at IS NULL', [$id]) !== 1) {
        return ['ok' => false, 'error' => '驗證碼已失效，請重新取得驗證碼'];
    }
    return ['ok' => true, 'error' => null];
}

/** 寄出驗證碼信件 */
function send_code_mail(array $user, string $purpose, string $code): bool
{
    $minutes = otp_ttl_minutes($purpose);
    [$subject, $intro] = match ($purpose) {
        'verify_email'   => ['【二手書媒合】信箱驗證碼', '感謝您註冊二手教科書與共筆智慧媒合系統，請輸入以下驗證碼完成信箱驗證：'],
        'login'          => ['【二手書媒合】登入驗證碼', '您正在登入二手教科書與共筆智慧媒合系統，請輸入以下一次性驗證碼：'],
        'reset_password' => ['【二手書媒合】重設密碼驗證碼', '您申請重設密碼，請輸入以下驗證碼：'],
        default          => ['【二手書媒合】驗證碼', '您的驗證碼：'],
    };
    $body = "{$user['nickname']} 您好：\n\n{$intro}\n\n    {$code}\n\n驗證碼 {$minutes} 分鐘內有效，輸錯 5 次即失效。\n如果這不是您本人的操作，請忽略這封信，並考慮變更密碼。\n\n— 二手教科書與共筆智慧媒合系統";
    return send_mail($user['email'], $subject, $body);
}
