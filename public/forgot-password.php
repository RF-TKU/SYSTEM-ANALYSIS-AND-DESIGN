<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/account.php';

$error = null;
$email = '';

if (is_post()) {
    $email = normalize_email(input('email'));
    if ($email === '' || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $error = '請輸入有效的信箱格式';
    } else {
        // 不論帳號是否存在、是否真的寄信，都導向同一頁、顯示同樣的訊息（防帳號列舉）
        password_reset_request($email);
        redirect('reset-password.php');
    }
}

render_header('忘記密碼', ['narrow' => true]);
?>
<section class="card">
  <h1>忘記密碼</h1>
  <p>請輸入註冊時使用的學校信箱。如果這個信箱是已完成驗證的帳號，我們會寄出 6 位數的重設密碼驗證碼。</p>
  <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('forgot-password.php')) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="email">學校信箱</label>
      <input type="email" id="email" name="email" value="<?= e($email) ?>" required autocomplete="username" placeholder="例如 s123456@mail.fy.edu.tw">
    </div>
    <button type="submit" class="btn btn-primary btn-block">寄送重設密碼驗證碼</button>
  </form>
  <p class="muted center">
    想起密碼了？<a href="<?= e(url('login.php')) ?>">回到登入</a> ・
    還沒有帳號？<a href="<?= e(url('register.php')) ?>">註冊</a>
  </p>
</section>
<?php render_footer(); ?>
