<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/account.php';

$user = require_login();
$uid = (int)$user['id'];

$profileErrors = [];
$passwordErrors = [];
$form = ['nickname' => $user['nickname'], 'school' => $user['school'], 'department' => $user['department']];

if (is_post()) {
    $action = input('action');
    if ($action === 'update') {
        $result = account_update_profile($uid, [
            'nickname'   => input('nickname'),
            'school'     => input('school'),
            'department' => input('department'),
        ]);
        $form = $result['form'];
        $profileErrors = $result['errors'];
        if (!$profileErrors) {
            flash('success', '個人資料已更新');
            redirect('profile.php');
        }
    } elseif ($action === 'password') {
        $passwordErrors = account_change_password(
            $user,
            (string)($_POST['current_password'] ?? ''),
            (string)($_POST['new_password'] ?? ''),
            (string)($_POST['new_password_confirm'] ?? '')
        );
        if (!$passwordErrors) {
            // 密碼變更後換新的 session id 與 CSRF token
            session_regenerate_id(true);
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
            flash('success', '密碼已變更，通知信已寄到您的信箱。下次登入請使用新密碼。');
            redirect('profile.php');
        }
    } else {
        redirect('profile.php');
    }
}

render_header('我的帳號');
?>
<section class="page-head">
  <h1>我的帳號</h1>
  <div class="row">
    <a class="btn btn-secondary btn-sm" href="<?= e(url('user.php?id=' . $uid)) ?>">查看我的公開頁面</a>
    <a class="btn btn-secondary btn-sm" href="<?= e(url('orders.php')) ?>">我的訂單</a>
    <a class="btn btn-secondary btn-sm" href="<?= e(url('my-listings.php')) ?>">我的上架</a>
  </div>
</section>

<div class="grid grid-2">
  <section class="card">
    <h2>帳號資訊</h2>
    <dl class="details">
      <dt>信箱</dt>
      <dd><?= e($user['email']) ?> <span class="muted small">（只有您自己看得到）</span></dd>
      <dt>暱稱</dt>
      <dd><?= e($user['nickname']) ?></dd>
      <dt>學校</dt>
      <dd><?= e($user['school']) ?></dd>
      <dt>科系</dt>
      <dd><?= $user['department'] !== '' ? e($user['department']) : '<span class="muted">未填寫</span>' ?></dd>
      <dt>角色</dt>
      <dd><span class="tag<?= $user['role'] === 'admin' ? ' tag-orange' : ' tag-green' ?>"><?= e(label(ACCOUNT_ROLE_LABELS, $user['role'])) ?></span></dd>
      <dt>註冊時間</dt>
      <dd><?= e(format_datetime($user['created_at'])) ?></dd>
    </dl>
    <p class="hint">信箱是登入帳號，不能修改（一個 .edu.tw 信箱只能註冊一個帳號）。</p>
  </section>

  <section class="card">
    <h2>修改個人資料</h2>
    <?= error_summary($profileErrors) ?>
    <form method="post" action="<?= e(url('profile.php')) ?>" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <div class="form-group">
        <label for="nickname">暱稱（其他使用者看到的名稱）</label>
        <input type="text" id="nickname" name="nickname" value="<?= e($form['nickname']) ?>" maxlength="30" required>
        <?= field_error($profileErrors, 'nickname') ?>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label for="school">學校</label>
          <input type="text" id="school" name="school" value="<?= e($form['school']) ?>" maxlength="100" required>
          <?= field_error($profileErrors, 'school') ?>
        </div>
        <div class="form-group">
          <label for="department">科系（選填）</label>
          <input type="text" id="department" name="department" value="<?= e($form['department']) ?>" maxlength="100">
          <?= field_error($profileErrors, 'department') ?>
        </div>
      </div>
      <button type="submit" class="btn btn-primary">儲存個人資料</button>
    </form>
  </section>

  <section class="card">
    <h2>修改密碼</h2>
    <?= error_summary($passwordErrors) ?>
    <form method="post" action="<?= e(url('profile.php')) ?>" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <div class="form-group">
        <label for="current_password">目前的密碼</label>
        <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
        <?= field_error($passwordErrors, 'current_password') ?>
      </div>
      <div class="form-group">
        <label for="new_password">新密碼</label>
        <input type="password" id="new_password" name="new_password" required autocomplete="new-password" minlength="8">
        <p class="hint">至少 8 碼，需同時包含英文字母與數字</p>
        <?= field_error($passwordErrors, 'new_password') ?>
      </div>
      <div class="form-group">
        <label for="new_password_confirm">再次輸入新密碼</label>
        <input type="password" id="new_password_confirm" name="new_password_confirm" required autocomplete="new-password">
        <?= field_error($passwordErrors, 'new_password_confirm') ?>
      </div>
      <button type="submit" class="btn btn-primary">變更密碼</button>
      <p class="hint">變更成功後會寄 Email 通知您。忘記目前的密碼？請改用<a href="<?= e(url('forgot-password.php')) ?>">忘記密碼</a>以信箱驗證碼重設。</p>
    </form>
  </section>
</div>
<?php render_footer(); ?>
