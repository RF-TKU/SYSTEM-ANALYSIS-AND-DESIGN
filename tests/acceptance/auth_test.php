<?php
declare(strict_types=1);
// 會員註冊、信箱驗證、二步驟登入（G1 第一段；B6 異常與攻擊情境）

test('AC-AUTH-01 以 .edu.tw 信箱註冊 → 收驗證碼 → 驗證成功 → 二步驟登入', function () {
    $email = 'reg_' . bin2hex(random_bytes(3)) . '@mail.fy.edu.tw';
    $c = new TestClient();
    $c->get('register.php');
    $c->post('register.php', [
        'email' => $email, 'password' => 'Abcd1234', 'password_confirm' => 'Abcd1234',
        'nickname' => '新同學', 'school' => '輔英科技大學', 'department' => '資管系', 'agree' => '1',
    ]);
    assert_contains('verify-email.php', $c->url, '註冊後應導到信箱驗證頁');
    $code = mail_code_for($email);
    assert_true($code !== null, '應寄出信箱驗證碼');
    $c->post('verify-email.php', ['code' => $code]);
    assert_contains('login.php', $c->url);
    assert_contains('信箱驗證成功', $c->body);
    $u = db_one('SELECT * FROM users WHERE email = ?', [$email]);
    assert_true($u['email_verified_at'] !== null, '資料庫應記錄驗證時間');

    login_as(['email' => $email, 'password' => 'Abcd1234'], $c);
    $c->get('notifications.php');
    assert_status(200, $c);
    assert_contains('站內通知', $c->body);
});

test('AC-AUTH-02 非 .edu.tw 或偽造網域的信箱不能註冊', function () {
    foreach (['x@gmail.com', 'x@edu.tw.evil.com', 'x@fakeedu.tw', 'x@edu.tw', 'x@.edu.tw'] as $bad) {
        $c = new TestClient();
        $c->post('register.php', [
            'email' => $bad, 'password' => 'Abcd1234', 'password_confirm' => 'Abcd1234',
            'nickname' => 'x', 'school' => 'x', 'agree' => '1',
        ]);
        assert_contains('.edu.tw', $c->body, "{$bad} 應被拒絕");
        assert_eq(0, (int)db_value('SELECT COUNT(*) FROM users WHERE email = ?', [$bad]), "{$bad} 不應建立帳號");
    }
    assert_true(is_edu_tw_email('xxx@fy.edu.tw'));
    assert_true(is_edu_tw_email('xxx@mail.fy.edu.tw'));
});

test('AC-AUTH-03 同一信箱重複註冊被拒絕', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('register.php', [
        'email' => strtoupper($u['email']), 'password' => 'Abcd1234', 'password_confirm' => 'Abcd1234',
        'nickname' => 'dup', 'school' => 'x', 'agree' => '1',
    ]);
    assert_contains('已經註冊過', $c->body);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM users WHERE email = ?', [$u['email']]));
});

test('AC-AUTH-04 登入驗證碼連續輸錯 5 次即失效', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('login-otp.php', $c->url);
    $real = mail_code_for($u['email']);
    $wrong = $real === '000000' ? '111111' : '000000';
    for ($i = 1; $i <= 5; $i++) {
        $c->post('login-otp.php', ['code' => $wrong]);
    }
    assert_contains('驗證碼已失效', $c->body);
    // 失效後即使輸入正確的舊驗證碼也不能登入
    $c->post('login-otp.php', ['code' => $real]);
    assert_contains('login-otp.php', $c->url);
    $c->get('notifications.php');
    assert_contains('login.php', $c->url, '未登入應被導回登入頁');
});

test('AC-AUTH-05 驗證碼過期不能使用', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    $code = mail_code_for($u['email']);
    db_exec("UPDATE email_codes SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE user_id = ? AND purpose = 'login'", [(int)$u['id']]);
    $c->post('login-otp.php', ['code' => $code]);
    assert_contains('已過期', $c->body);
});

test('AC-AUTH-06 密碼錯誤不能登入、也不寄驗證碼', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => 'WrongPass1']);
    assert_contains('信箱或密碼錯誤', $c->body);
    assert_true(last_mail_to($u['email']) === null);
});

test('AC-AUTH-07 被封鎖的帳號不能登入，並看到申訴連結', function () {
    $u = make_user(['status' => 'blocked']);
    db_exec("UPDATE users SET blocked_reason = '多次放鳥' WHERE id = ?", [(int)$u['id']]);
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('已被管理員封鎖', $c->body);
    assert_contains('appeal.php', $c->body);
    assert_true(last_mail_to($u['email']) === null, '被封鎖不應寄登入驗證碼');
});

test('AC-AUTH-08 登入中被封鎖會立即失去登入狀態', function () {
    $u = make_user();
    $c = login_as($u);
    db_exec("UPDATE users SET status = 'blocked' WHERE id = ?", [(int)$u['id']]);
    $c->get('notifications.php');
    assert_contains('login.php', $c->url);
});

test('AC-SEC-01 缺少 CSRF token 的表單送出被拒絕（419）', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']], true, false);
    assert_status(419, $c);
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password'], '_csrf' => 'forged-token']);
    assert_status(419, $c);
});

test('AC-SEC-02 登出只接受 POST；登出後不能進會員頁', function () {
    $u = make_user();
    $c = login_as($u);
    $c->get('logout.php');
    assert_status(405, $c);
    $c->get('notifications.php');
    assert_status(200, $c);
    $c->post('logout.php');
    assert_contains('login.php', $c->url);
    $c->get('notifications.php');
    assert_contains('login.php', $c->url);
});

test('AC-SEC-03 登入後導回頁面只接受站內路徑（防 open redirect）', function () {
    assert_eq('index.php', safe_next('https://evil.example/'));
    assert_eq('index.php', safe_next('//evil.example/'));
    assert_eq('index.php', safe_next('javascript:alert(1)'));
    assert_eq('orders.php?x=1', safe_next('/orders.php?x=1'));
});

test('AC-SEC-04 註冊欄位的 XSS 字串會被跳脫', function () {
    $u = make_user(['nickname' => '<script>alert(1)</script>']);
    $c = login_as($u);
    assert_not_contains('<script>alert(1)</script>', $c->body);
});
