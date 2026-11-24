<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$userId = (int)($_SESSION['verify_user_id'] ?? 0);
$user = $userId ? db_one('SELECT * FROM users WHERE id = ?', [$userId]) : null;
if ($user === null) {
    flash('info', '請先註冊或登入');
    redirect('login.php');
}
if ($user['email_verified_at'] !== null) {
    unset($_SESSION['verify_user_id']);
    flash('info', '信箱已完成驗證，請登入');
    redirect('login.php');
}

$error = null;
if (is_post()) {
    if (input('action') === 'resend') {
        $wait = code_resend_wait($userId, 'verify_email');
        if ($wait > 0) {
            $error = "請等 {$wait} 秒後再重新寄送";
        } else {
            $code = create_email_code($userId, 'verify_email');
            $ok = send_code_mail($user, 'verify_email', $code);
            flash($ok ? 'success' : 'error', $ok ? '已重新寄送驗證碼' : '寄信失敗，請稍後再試');
            redirect('verify-email.php');
        }
    } else {
        $result = verify_email_code($userId, 'verify_email', input('code'));
        if ($result['ok']) {
            db_exec('UPDATE users SET email_verified_at = NOW() WHERE id = ?', [$userId]);
            unset($_SESSION['verify_user_id']);
            flash('success', '信箱驗證成功！請登入，登入時會再寄一次性驗證碼到您的信箱。');
            redirect('login.php');
        }
        $error = $result['error'];
    }
}

render_header('信箱驗證', ['narrow' => true]);
?>
<section class="card">
  <h1>信箱驗證</h1>
  <p>我們已寄出 6 位數驗證碼到 <strong><?= e($user['email']) ?></strong>，30 分鐘內有效。沒收到請檢查垃圾郵件匣。</p>
  <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('verify-email.php')) ?>">
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="code">驗證碼</label>
      <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required class="code-input">
    </div>
    <button type="submit" class="btn btn-primary btn-block">驗證</button>
  </form>
  <form method="post" action="<?= e(url('verify-email.php')) ?>" class="inline-form center">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <button type="submit" class="link-button">重新寄送驗證碼</button>
  </form>
</section>
<?php render_footer(); ?>
