<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if (current_user()) {
    redirect('index.php');
}

$errors = [];
$form = ['email' => '', 'nickname' => '', 'school' => '', 'department' => ''];

if (is_post()) {
    $form = [
        'email'      => normalize_email(input('email')),
        'nickname'   => input('nickname'),
        'school'     => input('school'),
        'department' => input('department'),
    ];
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    if (!is_edu_tw_email($form['email'])) {
        $errors['email'] = '請使用 .edu.tw 結尾的學校信箱註冊';
    }
    if ($p = password_problem($password)) {
        $errors['password'] = $p;
    } elseif (!hash_equals($password, $confirm)) {
        $errors['password_confirm'] = '兩次輸入的密碼不一致';
    }
    if ($p = length_problem($form['nickname'], '暱稱', 1, 30)) {
        $errors['nickname'] = $p;
    }
    if ($p = length_problem($form['school'], '學校', 1, 100)) {
        $errors['school'] = $p;
    }
    if ($p = length_problem($form['department'], '科系', 0, 100)) {
        $errors['department'] = $p;
    }
    if (empty($_POST['agree'])) {
        $errors['agree'] = '請閱讀並同意使用規範';
    }
    if (!$errors && db_value('SELECT 1 FROM users WHERE email = ?', [$form['email']])) {
        $errors['email'] = '此信箱已經註冊過，一個信箱只能註冊一個帳號。若尚未完成驗證，請直接登入以重新取得驗證碼。';
    }

    if (!$errors) {
        try {
            $userId = db_insert(
                'INSERT INTO users (email, password_hash, nickname, school, department) VALUES (?, ?, ?, ?, ?)',
                [$form['email'], password_hash($password, PASSWORD_DEFAULT), $form['nickname'], $form['school'], $form['department']]
            );
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') { // 同時送出造成的重複信箱
                $errors['email'] = '此信箱已經註冊過，一個信箱只能註冊一個帳號。';
            } else {
                throw $ex;
            }
        }
        if (!$errors) {
            $user = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
            $code = create_email_code($userId, 'verify_email');
            $sent = send_code_mail($user, 'verify_email', $code);
            session_regenerate_id(true);
            $_SESSION['verify_user_id'] = $userId;
            flash($sent ? 'success' : 'warning', $sent ? '註冊成功！驗證碼已寄到 ' . $form['email'] . '，請在 30 分鐘內完成信箱驗證。' : '帳號已建立，但驗證信寄送失敗，請在驗證頁按「重新寄送」。');
            redirect('verify-email.php');
        }
    }
}

render_header('註冊', ['narrow' => true]);
?>
<section class="card">
  <h1>註冊帳號</h1>
  <p class="muted">限 <strong>.edu.tw</strong> 學校信箱註冊，一個信箱只能註冊一個帳號。註冊後需完成信箱驗證，之後每次登入都要輸入寄到信箱的一次性驗證碼。</p>
  <?= error_summary($errors) ?>
  <form method="post" action="<?= e(url('register.php')) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="email">學校信箱</label>
      <input type="email" id="email" name="email" value="<?= e($form['email']) ?>" placeholder="例如 s123456@mail.fy.edu.tw" required autocomplete="email">
      <?= field_error($errors, 'email') ?>
    </div>
    <div class="form-group">
      <label for="password">密碼</label>
      <input type="password" id="password" name="password" required autocomplete="new-password" minlength="8">
      <p class="hint">至少 8 碼，需同時包含英文字母與數字</p>
      <?= field_error($errors, 'password') ?>
    </div>
    <div class="form-group">
      <label for="password_confirm">再次輸入密碼</label>
      <input type="password" id="password_confirm" name="password_confirm" required autocomplete="new-password">
      <?= field_error($errors, 'password_confirm') ?>
    </div>
    <div class="form-group">
      <label for="nickname">暱稱（其他使用者看到的名稱）</label>
      <input type="text" id="nickname" name="nickname" value="<?= e($form['nickname']) ?>" maxlength="30" required>
      <?= field_error($errors, 'nickname') ?>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label for="school">學校</label>
        <input type="text" id="school" name="school" value="<?= e($form['school']) ?>" maxlength="100" required>
        <?= field_error($errors, 'school') ?>
      </div>
      <div class="form-group">
        <label for="department">科系（選填）</label>
        <input type="text" id="department" name="department" value="<?= e($form['department']) ?>" maxlength="100">
        <?= field_error($errors, 'department') ?>
      </div>
    </div>
    <div class="form-group">
      <label class="checkbox"><input type="checkbox" name="agree" value="1"<?= !empty($_POST['agree']) ? ' checked' : '' ?>> 我已閱讀並同意<a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">使用規範</a>（不上架盜版影印書與侵權共筆）</label>
      <?= field_error($errors, 'agree') ?>
    </div>
    <button type="submit" class="btn btn-primary btn-block">註冊並寄送驗證碼</button>
  </form>
  <p class="muted center">已經有帳號？<a href="<?= e(url('login.php')) ?>">登入</a></p>
</section>
<?php render_footer(); ?>
