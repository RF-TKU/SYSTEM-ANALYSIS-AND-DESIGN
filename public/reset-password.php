<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/account.php';

if (!password_reset_active()) {
    password_reset_clear();
    flash('info', '請先輸入註冊信箱，取得重設密碼驗證碼');
    redirect('forgot-password.php');
}

$errors = [];
$blocked = false;
$maskedEmail = mask_email((string)($_SESSION['reset_email'] ?? ''));

if (is_post()) {
    $result = password_reset_complete(
        input('code'),
        (string)($_POST['password'] ?? ''),
        (string)($_POST['password_confirm'] ?? '')
    );
    if ($result['ok']) {
        // 若在登入狀態下重設，一律登出，請使用者以新密碼重新走二步驟登入
        if (!empty($_SESSION['user_id'])) {
            logout_user();
        } else {
            session_regenerate_id(true);
        }
        flash('success', '密碼已重設，請使用新密碼登入（登入時仍需輸入寄到信箱的一次性驗證碼）。');
        redirect('login.php');
    }
    $errors = $result['errors'];
    $blocked = $result['blocked'];
}

render_header('重設密碼', ['narrow' => true]);
?>
<section class="card">
  <h1>重設密碼</h1>
  <?php if ($blocked): ?>
    <div class="alert alert-error" role="alert">
      <?= e($errors['code'] ?? '此帳號目前無法重設密碼') ?>
      <a href="<?= e(url('appeal.php')) ?>">對封鎖提出申訴</a>
    </div>
    <p class="center"><a class="btn" href="<?= e(url('login.php')) ?>">回到登入</a></p>
  <?php else: ?>
    <div class="alert alert-info" role="status"><?= e(RESET_GENERIC_MESSAGE) ?></div>
    <p>申請的信箱：<strong><?= e($maskedEmail) ?></strong>。驗證碼輸錯 5 次即失效。</p>
    <?= error_summary($errors) ?>
    <form method="post" action="<?= e(url('reset-password.php')) ?>" novalidate>
      <?= csrf_field() ?>
      <div class="form-group">
        <label for="code">重設密碼驗證碼</label>
        <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required class="code-input">
        <?= field_error($errors, 'code') ?>
      </div>
      <div class="form-group">
        <label for="password">新密碼</label>
        <input type="password" id="password" name="password" required autocomplete="new-password" minlength="8">
        <p class="hint">至少 8 碼，需同時包含英文字母與數字</p>
        <?= field_error($errors, 'password') ?>
      </div>
      <div class="form-group">
        <label for="password_confirm">再次輸入新密碼</label>
        <input type="password" id="password_confirm" name="password_confirm" required autocomplete="new-password">
        <?= field_error($errors, 'password_confirm') ?>
      </div>
      <button type="submit" class="btn btn-primary btn-block">設定新密碼</button>
    </form>
    <p class="muted center">
      沒收到驗證碼或已失效？<a href="<?= e(url('forgot-password.php')) ?>">重新申請</a> ・
      <a href="<?= e(url('login.php')) ?>">回到登入</a>
    </p>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
