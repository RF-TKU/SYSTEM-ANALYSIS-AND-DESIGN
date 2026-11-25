<?php
declare(strict_types=1);
// 帳號設定、修改密碼、忘記密碼（account-ops 模組；A7 二步驟驗證、A9 資安驗收）

require_once BASE_PATH . '/src/account.php';

/** mail log 中寄給 $email 的所有信件 */
function acc_mails_to(string $email): array
{
    $file = mail_log_file();
    if (!is_file($file)) {
        return [];
    }
    $out = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $m = json_decode($line, true);
        if (is_array($m) && strtolower($m['to'] ?? '') === strtolower($email)) {
            $out[] = $m;
        }
    }
    return $out;
}

/** 測試中故意輸錯密碼會寫入 login_attempts；測完清掉，避免整批測試累積到「同 IP 15 分鐘 30 次」的限制 */
function acc_clear_attempts(string $email): void
{
    db_exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
}

/** 只走登入第一步，回傳密碼是否被接受（是否進到 login-otp.php） */
function acc_password_accepted(string $email, string $password): bool
{
    $c = new TestClient();
    $c->post('login.php', ['email' => $email, 'password' => $password]);
    return str_contains($c->url, 'login-otp.php');
}

/** 讀取 TestClient cookie 檔中的 session id */
function acc_session_cookie(TestClient $c): string
{
    foreach (file($c->cookieFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $parts = explode("\t", $line);
        if (count($parts) >= 7 && $parts[5] === 'TXSESSID') {
            return $parts[6];
        }
    }
    return '';
}

/** 申請忘記密碼，回傳停在 reset-password.php 的 TestClient */
function acc_request_reset(string $email, ?TestClient $c = null): TestClient
{
    $c = $c ?? new TestClient();
    $c->get('forgot-password.php');
    $c->post('forgot-password.php', ['email' => $email]);
    if (!str_contains($c->url, 'reset-password.php')) {
        fail("忘記密碼申請後應導到 reset-password.php，實際 {$c->url}" . snippet($c->body));
    }
    return $c;
}

function acc_password_hash(int $userId): string
{
    return (string)db_value('SELECT password_hash FROM users WHERE id = ?', [$userId]);
}

test('AC-ACC-01 我的帳號頁顯示信箱、暱稱、學校、科系、角色、註冊時間與相關連結', function () {
    $u = make_user(['nickname' => '帳號頁同學', 'school' => '輔英科技大學', 'department' => '資訊管理系']);
    $c = login_as($u);
    $c->get('profile.php');
    assert_status(200, $c);
    foreach ([$u['email'], '帳號頁同學', '輔英科技大學', '資訊管理系', '一般會員', format_datetime($u['created_at'])] as $text) {
        assert_contains(e($text), $c->body);
    }
    assert_contains('user.php?id=' . $u['id'], $c->body, '應連到自己的公開頁');
    assert_contains('orders.php', $c->body);
    assert_contains('my-listings.php', $c->body);

    $admin = make_admin();
    $c2 = login_as($admin);
    $c2->get('profile.php');
    assert_contains('管理員', $c2->body);
});

test('AC-ACC-02 修改暱稱、學校、科系成功並立即顯示', function () {
    $u = make_user();
    $c = login_as($u);
    $c->get('profile.php');
    $c->post('profile.php', ['action' => 'update', 'nickname' => '改名後的小明', 'school' => '國立高雄大學', 'department' => '應用數學系']);
    assert_contains('profile.php', $c->url, 'PRG：應導回個人頁');
    assert_contains('個人資料已更新', $c->body);
    assert_contains('改名後的小明', $c->body);
    assert_contains('國立高雄大學', $c->body);
    assert_contains('應用數學系', $c->body);
    $row = db_one('SELECT nickname, school, department FROM users WHERE id = ?', [(int)$u['id']]);
    assert_eq(['nickname' => '改名後的小明', 'school' => '國立高雄大學', 'department' => '應用數學系'], $row);

    // 科系可清空（選填）；暱稱剛好 30 字可以
    $c->post('profile.php', ['action' => 'update', 'nickname' => str_repeat('長', 30), 'school' => '國立高雄大學', 'department' => '']);
    assert_contains('個人資料已更新', $c->body);
    assert_eq(str_repeat('長', 30), db_value('SELECT nickname FROM users WHERE id = ?', [(int)$u['id']]));
    assert_eq('', db_value('SELECT department FROM users WHERE id = ?', [(int)$u['id']]));
});

test('AC-ACC-03 個人資料驗證：暱稱空白或超過 30 字、學校空白會被拒絕', function () {
    $u = make_user(['nickname' => '原本暱稱', 'school' => '原本學校']);
    $c = login_as($u);
    $c->post('profile.php', ['action' => 'update', 'nickname' => '   ', 'school' => '新學校', 'department' => '']);
    assert_contains('請填寫暱稱', $c->body);
    $c->post('profile.php', ['action' => 'update', 'nickname' => str_repeat('長', 31), 'school' => '新學校', 'department' => '']);
    assert_contains('暱稱不可超過 30 個字', $c->body);
    $c->post('profile.php', ['action' => 'update', 'nickname' => '新暱稱', 'school' => '', 'department' => '']);
    assert_contains('請填寫學校', $c->body);
    $c->post('profile.php', ['action' => 'update', 'nickname' => '新暱稱', 'school' => '新學校', 'department' => str_repeat('系', 101)]);
    assert_contains('科系不可超過 100 個字', $c->body);
    $row = db_one('SELECT nickname, school FROM users WHERE id = ?', [(int)$u['id']]);
    assert_eq(['nickname' => '原本暱稱', 'school' => '原本學校'], $row, '驗證失敗不應寫入資料庫');
});

test('AC-ACC-04 修改密碼必須輸入正確的目前密碼', function () {
    $u = make_user();
    $before = acc_password_hash((int)$u['id']);
    $c = login_as($u);
    $c->post('profile.php', ['action' => 'password', 'current_password' => 'WrongPass9', 'new_password' => 'NewPass123', 'new_password_confirm' => 'NewPass123']);
    assert_contains('目前的密碼不正確', $c->body);
    $c->post('profile.php', ['action' => 'password', 'current_password' => '', 'new_password' => 'NewPass123', 'new_password_confirm' => 'NewPass123']);
    assert_contains('請輸入目前的密碼', $c->body);
    assert_eq($before, acc_password_hash((int)$u['id']), '密碼不應被修改');
    foreach (acc_mails_to($u['email']) as $m) {
        assert_not_contains('密碼已變更', $m['subject'], '失敗時不應寄通知信');
    }
    // 目前密碼輸錯會計入登入失敗次數（防止用個人頁暴力猜密碼）
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0', [$u['email']]));
    acc_clear_attempts($u['email']);
});

test('AC-ACC-05 新密碼必須符合規則（8 碼以上、英數混合）且兩次一致', function () {
    $u = make_user();
    $before = acc_password_hash((int)$u['id']);
    $c = login_as($u);
    $cases = [
        ['Ab1', 'Ab1', '密碼至少需要 8 個字元'],
        ['abcdefgh', 'abcdefgh', '密碼需同時包含英文字母與數字'],
        ['12345678', '12345678', '密碼需同時包含英文字母與數字'],
        ['NewPass123', 'NewPass124', '兩次輸入的新密碼不一致'],
        [$u['password'], $u['password'], '新密碼不可與目前的密碼相同'],
    ];
    foreach ($cases as [$new, $confirm, $expected]) {
        $c->post('profile.php', ['action' => 'password', 'current_password' => $u['password'], 'new_password' => $new, 'new_password_confirm' => $confirm]);
        assert_contains($expected, $c->body, "新密碼 {$new}");
    }
    assert_eq($before, acc_password_hash((int)$u['id']), '密碼不應被修改');
});

test('AC-ACC-06 修改密碼成功：換新 session、寄通知信；舊密碼不能登入、新密碼可以', function () {
    $u = make_user();
    $c = login_as($u);
    $c->get('profile.php');
    $sidBefore = acc_session_cookie($c);
    $c->post('profile.php', ['action' => 'password', 'current_password' => $u['password'], 'new_password' => 'NewPass123', 'new_password_confirm' => 'NewPass123']);
    assert_contains('profile.php', $c->url);
    assert_contains('密碼已變更', $c->body);
    assert_true($sidBefore !== '' && acc_session_cookie($c) !== $sidBefore, '修改密碼後應換新的 session id');
    $c->get('profile.php');
    assert_status(200, $c);
    assert_contains('修改密碼', $c->body, '修改後仍維持登入');

    $mail = last_mail_to($u['email']);
    assert_true($mail !== null && str_contains($mail['subject'], '密碼已變更'), '應寄出「密碼已變更」通知信');
    assert_contains('如果不是您本人的操作', $mail['body']);
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'account'", [(int)$u['id']]), '應有站內通知');

    assert_false(acc_password_accepted($u['email'], $u['password']), '舊密碼不能登入');
    login_as(['email' => $u['email'], 'password' => 'NewPass123']);
    acc_clear_attempts($u['email']);
});

test('AC-ACC-07 忘記密碼完整流程：信箱收驗證碼 → 設定新密碼 → 新密碼可登入、舊密碼不行', function () {
    $u = make_user();
    $c = new TestClient();
    $c->get('login.php');
    assert_contains('forgot-password.php', $c->body, '登入頁應有忘記密碼連結');
    $c = acc_request_reset(strtoupper($u['email']), $c);
    assert_contains(RESET_GENERIC_MESSAGE, $c->body);
    assert_contains(e(mask_email($u['email'])), $c->body);
    $mail = last_mail_to($u['email']);
    assert_true($mail !== null && str_contains($mail['subject'], '重設密碼驗證碼'), '應寄出重設密碼驗證碼');
    $code = mail_code_for($u['email']);
    assert_true($code !== null);

    // 新密碼不符規則時不消耗驗證碼
    $c->post('reset-password.php', ['code' => $code, 'password' => 'short', 'password_confirm' => 'short']);
    assert_contains('密碼至少需要 8 個字元', $c->body);
    $c->post('reset-password.php', ['code' => $code, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026y']);
    assert_contains('兩次輸入的新密碼不一致', $c->body);

    $c->post('reset-password.php', ['code' => $code, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('login.php', $c->url, '重設成功應導向登入頁');
    assert_contains('密碼已重設', $c->body);
    $mail = last_mail_to($u['email']);
    assert_true($mail !== null && str_contains($mail['subject'], '密碼已重設'), '應寄出「密碼已重設」通知信');

    // 流程結束後 session 已清除，不能再用同一組驗證碼
    $c->get('reset-password.php');
    assert_contains('forgot-password.php', $c->url);

    assert_false(acc_password_accepted($u['email'], $u['password']), '舊密碼不能登入');
    login_as(['email' => $u['email'], 'password' => 'Reset2026x']);
    acc_clear_attempts($u['email']);
});

test('AC-ACC-08 重設密碼驗證碼連續輸錯 5 次即失效，之後正確的碼也不能用', function () {
    $u = make_user();
    $before = acc_password_hash((int)$u['id']);
    $c = acc_request_reset($u['email']);
    $real = mail_code_for($u['email']);
    $wrong = $real === '000000' ? '111111' : '000000';
    for ($i = 1; $i <= 4; $i++) {
        $c->post('reset-password.php', ['code' => $wrong, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
        assert_contains('驗證碼錯誤（剩餘 ' . (5 - $i) . ' 次）', $c->body);
    }
    $c->post('reset-password.php', ['code' => $wrong, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('已失效', $c->body);
    $c->post('reset-password.php', ['code' => $real, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('驗證碼已失效', $c->body);
    assert_contains('reset-password.php', $c->url);
    assert_eq($before, acc_password_hash((int)$u['id']), '密碼不應被修改');
});

test('AC-ACC-09 重設密碼驗證碼過期不能使用', function () {
    $u = make_user();
    $before = acc_password_hash((int)$u['id']);
    $c = acc_request_reset($u['email']);
    $code = mail_code_for($u['email']);
    db_exec("UPDATE email_codes SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE user_id = ? AND purpose = 'reset_password'", [(int)$u['id']]);
    $c->post('reset-password.php', ['code' => $code, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('已過期', $c->body);
    assert_eq($before, acc_password_hash((int)$u['id']));
});

test('AC-ACC-10 不存在或未驗證的信箱：顯示與真帳號完全相同的頁面與錯誤訊息，且不寄信', function () {
    $u = make_user();
    $ghost = 'ghost_' . bin2hex(random_bytes(3)) . '@test.edu.tw';
    $unverified = make_user();
    db_exec('UPDATE users SET email_verified_at = NULL WHERE id = ?', [(int)$unverified['id']]);

    $normalize = fn(TestClient $c, string $email): string => str_replace(e(mask_email($email)), '[信箱]', $c->text());
    $real = acc_request_reset($u['email']);
    $fake = acc_request_reset($ghost);
    $fake2 = acc_request_reset($unverified['email']);
    assert_contains(RESET_GENERIC_MESSAGE, $fake->body);
    assert_eq($normalize($real, $u['email']), $normalize($fake, $ghost), '真帳號與不存在帳號的頁面應相同');
    assert_eq($normalize($real, $u['email']), $normalize($fake2, $unverified['email']), '真帳號與未驗證帳號的頁面應相同');
    assert_true(last_mail_to($ghost) === null, '不存在的信箱不應寄信');
    assert_true(last_mail_to($unverified['email']) === null, '未驗證的帳號不應寄重設碼');
    assert_eq(1, count(acc_mails_to($u['email'])), '真帳號寄出一封');

    // 輸入錯誤驗證碼時，訊息也一模一樣；不存在的帳號第 5 次之後同樣「失效」
    $realCode = mail_code_for($u['email']);
    $wrong = $realCode === '123456' ? '654321' : '123456';
    for ($i = 1; $i <= 6; $i++) {
        $real->post('reset-password.php', ['code' => $wrong, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
        $fake->post('reset-password.php', ['code' => $wrong, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
        assert_eq($normalize($real, $u['email']), $normalize($fake, $ghost), "第 {$i} 次錯誤的回應應相同");
    }
    assert_contains('驗證碼已失效', $fake->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM users WHERE email = ?', [$ghost]));
});

test('AC-ACC-11 被封鎖的帳號不能重設密碼（申請時已封鎖不寄信；寄出後才被封鎖也不能重設）', function () {
    // 申請前已被封鎖：頁面相同但不寄信，任何驗證碼都無效
    $blocked = make_user(['status' => 'blocked']);
    $before = acc_password_hash((int)$blocked['id']);
    $c = acc_request_reset($blocked['email']);
    assert_contains(RESET_GENERIC_MESSAGE, $c->body);
    assert_true(last_mail_to($blocked['email']) === null, '被封鎖的帳號不應寄重設碼');
    $c->post('reset-password.php', ['code' => '246810', 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('驗證碼錯誤', $c->body);
    assert_eq($before, acc_password_hash((int)$blocked['id']));

    // 寄出驗證碼後才被封鎖：驗證碼正確也不能重設
    $u = make_user();
    $before = acc_password_hash((int)$u['id']);
    $c = acc_request_reset($u['email']);
    $code = mail_code_for($u['email']);
    db_exec("UPDATE users SET status = 'blocked', blocked_reason = '測試封鎖', blocked_at = NOW() WHERE id = ?", [(int)$u['id']]);
    $c->post('reset-password.php', ['code' => $code, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('無法重設密碼', $c->body);
    assert_contains('appeal.php', $c->body, '應提供申訴連結');
    assert_eq($before, acc_password_hash((int)$u['id']), '被封鎖帳號的密碼不應被修改');
    $mail = last_mail_to($u['email']);
    assert_not_contains('密碼已重設', $mail['subject'] ?? '');
});

test('AC-ACC-12 重設密碼驗證碼 60 秒內不重複寄送，同一個 session 可沿用原驗證碼', function () {
    $u = make_user();
    $c = acc_request_reset($u['email']);
    $code = mail_code_for($u['email']);
    $c = acc_request_reset($u['email'], $c);
    assert_contains(RESET_GENERIC_MESSAGE, $c->body);
    // 另一個人（另一個 session）在 60 秒內替同一信箱申請：不寄信，也拿不到重設資格
    $other = acc_request_reset($u['email']);
    assert_eq(1, count(acc_mails_to($u['email'])), '60 秒內只寄一封');
    $other->post('reset-password.php', ['code' => $code, 'password' => 'Other2026x', 'password_confirm' => 'Other2026x']);
    assert_contains('驗證碼錯誤', $other->body, '其他 session 不能使用這組驗證碼');
    $c->post('reset-password.php', ['code' => $code, 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('密碼已重設', $c->body);
    assert_true(password_verify('Reset2026x', acc_password_hash((int)$u['id'])));
});

test('AC-ACC-13 重設密碼成功後清除該信箱的登入失敗次數', function () {
    $u = make_user();
    for ($i = 0; $i < 10; $i++) {
        db_insert('INSERT INTO login_attempts (email, ip, success) VALUES (?, ?, 0)', [$u['email'], '10.0.0.' . ($i + 1)]);
    }
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('登入失敗次數過多', $c->body);
    $c = acc_request_reset($u['email']);
    $c->post('reset-password.php', ['code' => mail_code_for($u['email']), 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x']);
    assert_contains('密碼已重設', $c->body);
    login_as(['email' => $u['email'], 'password' => 'Reset2026x']);
});

test('AC-ACC-14 暱稱、學校、科系的 XSS 字串會被跳脫', function () {
    $u = make_user();
    $c = login_as($u);
    $c->post('profile.php', [
        'action' => 'update',
        'nickname' => '<script>alert(1)</script>',
        'school' => '"><img src=x id=xss1>',
        'department' => "<b onmouseover='x'>系</b>",
    ]);
    assert_contains('個人資料已更新', $c->body);
    assert_not_contains('<script>alert(1)</script>', $c->body);
    assert_not_contains('<img src=x id=xss1>', $c->body);
    assert_not_contains("<b onmouseover='x'>", $c->body);
    assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $c->body);
    // 驗證失敗回填時也要跳脫
    $c->post('profile.php', ['action' => 'update', 'nickname' => '<script>alert(2)</script>', 'school' => '', 'department' => '']);
    assert_contains('請填寫學校', $c->body);
    assert_not_contains('<script>alert(2)</script>', $c->body);
    // 忘記密碼頁回填的信箱也要跳脫
    $g = new TestClient();
    $g->post('forgot-password.php', ['email' => '"><script>alert(3)</script>']);
    assert_contains('請輸入有效的信箱格式', $g->body);
    assert_not_contains('<script>alert(3)</script>', $g->body);
});

test('AC-ACC-15 缺少或偽造 CSRF token 的帳號表單被拒絕（419）', function () {
    $u = make_user(['nickname' => '原暱稱']);
    $before = acc_password_hash((int)$u['id']);
    $c = login_as($u);
    $c->post('profile.php', ['action' => 'update', 'nickname' => '被改了', 'school' => 'x', 'department' => ''], true, false);
    assert_status(419, $c);
    $c->post('profile.php', ['action' => 'update', 'nickname' => '被改了', 'school' => 'x', 'department' => '', '_csrf' => 'forged']);
    assert_status(419, $c);
    $c->post('profile.php', ['action' => 'password', 'current_password' => $u['password'], 'new_password' => 'NewPass123', 'new_password_confirm' => 'NewPass123'], true, false);
    assert_status(419, $c);
    assert_eq('原暱稱', db_value('SELECT nickname FROM users WHERE id = ?', [(int)$u['id']]));
    assert_eq($before, acc_password_hash((int)$u['id']));

    $g = new TestClient();
    $g->post('forgot-password.php', ['email' => $u['email']], true, false);
    assert_status(419, $g);
    $g->post('reset-password.php', ['code' => '123456', 'password' => 'Reset2026x', 'password_confirm' => 'Reset2026x'], true, false);
    assert_status(419, $g);
    foreach (acc_mails_to($u['email']) as $m) {
        assert_not_contains('重設密碼', $m['subject'], '缺 CSRF 不應寄出重設碼');
    }
});

test('AC-ACC-16 未登入進入我的帳號頁會導向登入頁；未申請直接開重設頁會導回忘記密碼頁', function () {
    $c = new TestClient();
    $c->get('profile.php');
    assert_contains('login.php', $c->url);
    assert_contains('next=profile.php', $c->url);
    assert_contains('請先登入', $c->body);
    $c->post('profile.php', ['action' => 'update', 'nickname' => 'x', 'school' => 'x']);
    assert_contains('login.php', $c->url);

    $c->get('reset-password.php');
    assert_contains('forgot-password.php', $c->url);
    assert_contains('請先輸入註冊信箱', $c->body);
});

test('AC-ACC-17 同一帳號 24 小時內最多寄 5 組重設驗證碼，超過不再寄信（訊息相同）', function () {
    $u = make_user();
    // 模擬今天已申請過 5 組（皆已失效）
    for ($i = 0; $i < 5; $i++) {
        db_insert("INSERT INTO email_codes (user_id, purpose, code_hash, attempts, expires_at, consumed_at, created_at)
                   VALUES (?, 'reset_password', ?, 5, NOW(), NOW(), DATE_SUB(NOW(), INTERVAL ? MINUTE))", [(int)$u['id'], str_repeat('0', 64), 10 + $i]);
    }
    $c = acc_request_reset($u['email']);
    assert_contains('如果這個信箱是已完成驗證的帳號', $c->body, '應顯示與一般情況相同的訊息');
    assert_true(last_mail_to($u['email']) === null, '超過每日上限不應寄信');
});
