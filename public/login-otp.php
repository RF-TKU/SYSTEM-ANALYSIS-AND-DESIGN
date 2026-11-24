<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$pending = $_SESSION['pending_login'] ?? null;
// 密碼驗證通過後 15 分鐘內必須完成第二步
if (!is_array($pending) || empty($pending['user_id']) || time() - (int)$pending['at'] > 900) {
    unset($_SESSION['pending_login']);
    flash('info', '請重新輸入信箱與密碼');
    redirect('login.php');
}
$user = db_one('SELECT * FROM users WHERE id = ?', [(int)$pending['user_id']]);
if ($user === null || $user['status'] !== 'active') {
    unset($_SESSION['pending_login']);
    redirect('login.php');
}

$error = null;
if (is_post()) {
    if (input('action') === 'resend') {
        $wait = code_resend_wait((int)$user['id'], 'login');
        if ($wait > 0) {
            $error = "請等 {$wait} 秒後再重新寄送";
        } else {
            $code = create_email_code((int)$user['id'], 'login');
            $ok = send_code_mail($user, 'login', $code);
            flash($ok ? 'success' : 'error', $ok ? '已重新寄送登入驗證碼' : '寄信失敗，請稍後再試');
            redirect('login-otp.php');
        }
    } else {
        $result = verify_email_code((int)$user['id'], 'login', input('code'));
        if ($result['ok']) {
            $next = safe_next($pending['next'] ?? 'index.php');
            login_user($user);
            flash('success', '登入成功，歡迎回來，' . $user['nickname'] . '！');
            redirect($next);
        }
        $error = $result['error'];
    }
}

// 顯示遮罩後的信箱，例如 s1****@mail.fy.edu.tw
[$local, $domain] = explode('@', $user['email'], 2);
$masked = mb_substr($local, 0, 2) . str_repeat('*', max(2, mb_strlen($local) - 2)) . '@' . $domain;

render_header('登入驗證', ['narrow' => true]);
?>
<section class="card">
  <h1>輸入登入驗證碼</h1>
  <p>一次性驗證碼已寄到 <strong><?= e($masked) ?></strong>，10 分鐘內有效；輸錯 5 次會失效。</p>
  <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('login-otp.php')) ?>">
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="code">驗證碼</label>
      <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required class="code-input">
    </div>
    <button type="submit" class="btn btn-primary btn-block">登入</button>
  </form>
  <form method="post" action="<?= e(url('login-otp.php')) ?>" class="inline-form center">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <button type="submit" class="link-button">重新寄送驗證碼</button>
  </form>
  <p class="muted center"><a href="<?= e(url('login.php')) ?>">改用其他帳號登入</a></p>
</section>
<?php render_footer(); ?>
