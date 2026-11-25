<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/admin.php';

/*
 * 管理員註冊頁（部署決策 #7）
 * 1. 只能用一次：資料庫已有管理員時直接拒絕、不顯示表單
 * 2. 必須填 .env 的 ADMIN_SETUP_TOKEN（hash_equals 比對）；未設定時整頁停用
 * 3. 只接受 127.0.0.1 / ::1 的請求
 * 4. 建立完成後請刪除此檔案或移出 public/ 資料夾（寫在部署說明）
 * 管理員與會員共用 users 表（role=admin），同樣要通過信箱驗證，之後每次登入都要二步驟驗證。
 */

$blockedMessage = null;
$setupToken = (string)env('ADMIN_SETUP_TOKEN', '');
if (!is_local_request()) {
    $blockedMessage = '此頁面只接受本機（127.0.0.1 或 ::1）連線，請在架站的電腦上開啟。';
    app_log('warning', '非本機連線嘗試開啟管理員註冊頁', ['ip' => client_ip()]);
} elseif ($setupToken === '') {
    $blockedMessage = '尚未在 .env 設定 ADMIN_SETUP_TOKEN，管理員註冊頁已停用。';
} elseif (admin_exists()) {
    $blockedMessage = '系統已經有管理員帳號，管理員註冊頁只能使用一次，已停用。請刪除此檔案或移出 public/ 資料夾。';
}

$errors = [];
$form = ['email' => '', 'nickname' => '', 'school' => ''];

if ($blockedMessage === null && is_post()) {
    $form = [
        'email'    => normalize_email(input('email')),
        'nickname' => input('nickname'),
        'school'   => input('school'),
    ];
    $token = $_POST['setup_token'] ?? '';
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    if (!is_string($token) || $token === '' || !hash_equals($setupToken, $token)) {
        $errors['setup_token'] = '設定碼錯誤';
        app_log('warning', '管理員註冊頁設定碼錯誤', ['ip' => client_ip()]);
    }
    if (!is_edu_tw_email($form['email'])) {
        $errors['email'] = '請使用 .edu.tw 結尾的學校信箱';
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
    if (!$errors && db_value('SELECT 1 FROM users WHERE email = ?', [$form['email']])) {
        $errors['email'] = '此信箱已經註冊過，請使用其他學校信箱';
    }

    if (!$errors) {
        try {
            $userId = db_transaction(function () use ($form, $password): int {
                // 鎖住 role 索引範圍，避免兩個請求同時建立管理員
                if (db_one("SELECT id FROM users WHERE role = 'admin' LIMIT 1 FOR UPDATE")) {
                    throw new AdminActionError('系統已經有管理員帳號，管理員註冊頁已停用。');
                }
                $id = db_insert(
                    "INSERT INTO users (email, password_hash, nickname, school, role, email_verified_at) VALUES (?, ?, ?, ?, 'admin', NULL)",
                    [$form['email'], password_hash($password, PASSWORD_DEFAULT), $form['nickname'], $form['school']]
                );
                admin_log($id, 'setup_admin', 'user', $id, '以 admin-setup.php 建立管理員帳號（IP ' . client_ip() . '）');
                return $id;
            });
        } catch (AdminActionError $ex) {
            $blockedMessage = $ex->getMessage();
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors['email'] = '此信箱已經註冊過，請使用其他學校信箱';
        }
        if (isset($userId)) {
            $user = db_one('SELECT * FROM users WHERE id = ?', [$userId]);
            $code = create_email_code($userId, 'verify_email');
            $sent = send_code_mail($user, 'verify_email', $code);
            logout_user();
            session_regenerate_id(true);
            $_SESSION['verify_user_id'] = $userId;
            flash($sent ? 'success' : 'warning', $sent
                ? '管理員帳號已建立，驗證碼已寄到 ' . $form['email'] . '，請完成信箱驗證後再登入（登入同樣需要二步驟驗證）。建立完成後請刪除或改名 admin-setup.php。'
                : '管理員帳號已建立，但驗證信寄送失敗，請在驗證頁按「重新寄送」。');
            redirect('verify-email.php');
        }
    }
}

if ($blockedMessage !== null) {
    http_response_code(403);
}
render_header('建立管理員帳號', ['narrow' => true, 'css' => ['admin.css']]);
?>
<div class="alert alert-warning setup-reminder" role="note">
  <strong>建立完成後請刪除此檔案或移出 public/ 資料夾</strong>（public/admin-setup.php），避免他人自行註冊管理員。此步驟已寫在部署說明。
</div>
<section class="card">
  <h1>建立管理員帳號</h1>
  <?php if ($blockedMessage !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($blockedMessage) ?></div>
    <p><a class="btn" href="<?= e(url('login.php')) ?>">前往登入</a></p>
  <?php else: ?>
    <p class="muted">此頁只能使用一次，且只接受本機連線。請輸入 .env 中的 <code>ADMIN_SETUP_TOKEN</code> 設定碼。建立後需先完成信箱驗證，之後每次登入都要輸入寄到信箱的一次性驗證碼。</p>
    <?= error_summary($errors) ?>
    <form method="post" action="<?= e(url('admin-setup.php')) ?>" novalidate autocomplete="off">
      <?= csrf_field() ?>
      <div class="form-group">
        <label for="setup_token">設定碼（ADMIN_SETUP_TOKEN）</label>
        <input type="password" id="setup_token" name="setup_token" required autocomplete="off">
        <?= field_error($errors, 'setup_token') ?>
      </div>
      <div class="form-group">
        <label for="email">學校信箱（.edu.tw）</label>
        <input type="email" id="email" name="email" value="<?= e($form['email']) ?>" required autocomplete="email">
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
      <div class="form-row">
        <div class="form-group">
          <label for="nickname">暱稱</label>
          <input type="text" id="nickname" name="nickname" value="<?= e($form['nickname']) ?>" maxlength="30" required>
          <?= field_error($errors, 'nickname') ?>
        </div>
        <div class="form-group">
          <label for="school">學校</label>
          <input type="text" id="school" name="school" value="<?= e($form['school']) ?>" maxlength="100" required>
          <?= field_error($errors, 'school') ?>
        </div>
      </div>
      <button type="submit" class="btn btn-primary btn-block">建立管理員並寄送驗證碼</button>
    </form>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
