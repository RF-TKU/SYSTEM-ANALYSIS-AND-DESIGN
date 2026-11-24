<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$next = safe_next(input('next'), 'index.php');
if (current_user()) {
    redirect($next);
}

$error = null;
$email = '';
$blockedUser = null;

if (is_post()) {
    $email = normalize_email(input('email'));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $error = '請輸入信箱與密碼';
    } elseif (login_throttled($email)) {
        $error = '登入失敗次數過多，請 15 分鐘後再試';
    } else {
        $user = db_one('SELECT * FROM users WHERE email = ?', [$email]);
        // 帳號不存在時也跑一次 password_verify，避免用回應時間猜測帳號是否存在
        $ok = password_verify($password, $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        if (!$user || !$ok) {
            record_login_attempt($email, false);
            $error = '信箱或密碼錯誤';
        } elseif ($user['status'] === 'blocked') {
            record_login_attempt($email, false);
            $_SESSION['blocked_user_id'] = (int)$user['id'];
            $blockedUser = $user;
        } elseif ($user['email_verified_at'] === null) {
            // 尚未驗證信箱：重新寄驗證碼後導到驗證頁
            $_SESSION['verify_user_id'] = (int)$user['id'];
            if (code_resend_wait((int)$user['id'], 'verify_email') === 0) {
                $code = create_email_code((int)$user['id'], 'verify_email');
                send_code_mail($user, 'verify_email', $code);
            }
            flash('info', '您的信箱尚未完成驗證，驗證碼已寄出，請先完成驗證。');
            redirect('verify-email.php');
        } else {
            record_login_attempt($email, true);
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), (int)$user['id']]);
            }
            // 第二步：每次登入都寄一次性驗證碼到信箱（A7）
            session_regenerate_id(true);
            $_SESSION['pending_login'] = ['user_id' => (int)$user['id'], 'at' => time(), 'next' => $next];
            if (code_resend_wait((int)$user['id'], 'login') === 0) {
                $code = create_email_code((int)$user['id'], 'login');
                if (!send_code_mail($user, 'login', $code)) {
                    flash('error', '登入驗證碼寄送失敗，請稍後按「重新寄送」');
                }
            }
            redirect('login-otp.php');
        }
    }
}

render_header('登入', ['narrow' => true]);
?>
<section class="card">
  <h1>登入</h1>
  <?php if ($blockedUser): ?>
    <div class="alert alert-error" role="alert">
      您的帳號已被管理員封鎖<?= $blockedUser['blocked_reason'] ? '（原因：' . e($blockedUser['blocked_reason']) . '）' : '' ?>，無法登入。
      <a href="<?= e(url('appeal.php')) ?>">對封鎖提出申訴</a>
    </div>
  <?php endif; ?>
  <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('login.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <div class="form-group">
      <label for="email">學校信箱</label>
      <input type="email" id="email" name="email" value="<?= e($email) ?>" required autocomplete="username">
    </div>
    <div class="form-group">
      <label for="password">密碼</label>
      <input type="password" id="password" name="password" required autocomplete="current-password">
    </div>
    <button type="submit" class="btn btn-primary btn-block">下一步：寄送登入驗證碼</button>
  </form>
  <p class="muted center">
    還沒有帳號？<a href="<?= e(url('register.php')) ?>">註冊</a> ・
    <a href="<?= e(url('forgot-password.php')) ?>">忘記密碼</a>
  </p>
</section>
<?php render_footer(); ?>
