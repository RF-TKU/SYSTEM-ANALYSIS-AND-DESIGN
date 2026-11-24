<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/reports.php';

/*
 * 申訴：
 * - 登入中的使用者：內容下架申訴（takedown）、檢舉處理結果申訴（report）
 * - 被封鎖者（登入頁密碼正確時設定 $_SESSION['blocked_user_id']）：只能提出帳號封鎖申訴（block）
 */
$user = current_user();
$isBlocked = false;
if ($user === null) {
    $blockedId = (int)($_SESSION['blocked_user_id'] ?? 0);
    $blockedUser = $blockedId > 0 ? db_one('SELECT * FROM users WHERE id = ?', [$blockedId]) : null;
    if ($blockedUser !== null && $blockedUser['status'] === 'blocked') {
        $user = $blockedUser;
        $isBlocked = true;
    } else {
        unset($_SESSION['blocked_user_id']);
        if ($blockedUser !== null) {
            flash('success', '您的帳號已解除封鎖，請重新登入。');
            redirect('login.php');
        }
        require_login(); // 未登入 → 導向登入頁
    }
}
$uid = (int)$user['id'];
$allowedTypes = $isBlocked ? ['block'] : ['takedown', 'report'];

$errors = [];
$getType = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
$getRelated = is_string($_GET['related_id'] ?? null) && preg_match('/^\d{1,10}$/', $_GET['related_id']) ? $_GET['related_id'] : '';
$form = [
    'appeal_type' => in_array($getType, $allowedTypes, true) ? $getType : $allowedTypes[0],
    'related_id'  => $getRelated,
    'content'     => '',
];

if (is_post()) {
    $form = [
        'appeal_type' => input('appeal_type'),
        'related_id'  => input('related_id'),
        'content'     => input('content'),
    ];
    $relatedId = input_int('related_id');
    if ($form['related_id'] !== '' && ($relatedId === null || $relatedId <= 0)) {
        $errors['related_id'] = '相關編號必須是數字';
    }
    $errors += appeal_validate($uid, $isBlocked, $form['appeal_type'], $relatedId, $form['content']);
    if (!$errors) {
        try {
            $appealId = appeal_create($uid, $form['appeal_type'], $relatedId, $form['content']);
            flash('success', '已收到您的申訴（編號 #' . $appealId . '），管理員處理後會通知您' . ($isBlocked ? '（結果會寄到您的信箱）' : '') . '。');
            redirect('appeal.php');
        } catch (ReportError $ex) {
            $errors['appeal_type'] = $ex->getMessage();
        }
    }
}

$appeals = db_all('SELECT * FROM appeals WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$uid]);
$takedowns = $isBlocked ? [] : user_takedown_contents($uid);
$reportOptions = $isBlocked ? [] : appeal_report_options($uid);

render_header('申訴', ['narrow' => true, 'css' => ['admin.css'], 'js' => ['admin.js']]);
?>
<section class="card">
  <h1>提出申訴</h1>
  <?php if ($isBlocked): ?>
    <div class="alert alert-warning">
      您的帳號目前被封鎖<?= $user['blocked_reason'] ? '（原因：' . e($user['blocked_reason']) . '）' : '' ?><?= $user['blocked_at'] ? '，封鎖時間 ' . e(format_datetime($user['blocked_at'])) : '' ?>。
      您可以在下方說明情況提出封鎖申訴，管理員處理後會寄 Email 通知您結果。
    </div>
  <?php else: ?>
    <p class="muted">對被下架的商品／共筆，或對檢舉的處理結果有異議時，可以在這裡提出申訴。管理員處理後會以站內通知告訴您。</p>
  <?php endif; ?>

  <?= error_summary($errors) ?>

  <form method="post" action="<?= e(url('appeal.php')) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="appeal_type">申訴類型</label>
      <select id="appeal_type" name="appeal_type">
        <?php foreach ($allowedTypes as $t): ?>
          <option value="<?= e($t) ?>"<?= $form['appeal_type'] === $t ? ' selected' : '' ?>><?= e(label(APPEAL_TYPE_LABELS, $t)) ?></option>
        <?php endforeach; ?>
      </select>
      <?= field_error($errors, 'appeal_type') ?>
    </div>

    <?php if (!$isBlocked): ?>
    <div class="form-group">
      <label for="related_id">相關編號</label>
      <input type="text" id="related_id" name="related_id" inputmode="numeric" pattern="\d*" maxlength="10" value="<?= e($form['related_id']) ?>">
      <p class="hint" data-show-if="appeal_type:takedown">內容下架申訴：請填被下架的商品或共筆編號（可點選下方清單帶入）。</p>
      <p class="hint" data-show-if="appeal_type:report">檢舉結果申訴：請填檢舉編號（可點選下方清單帶入）。</p>
      <?= field_error($errors, 'related_id') ?>
    </div>

    <div class="appeal-pick" data-show-if="appeal_type:takedown">
      <p class="small muted">您目前被下架的內容：</p>
      <?php if ($takedowns): ?>
        <ul class="pick-list">
          <?php foreach ($takedowns as $c): ?>
            <li><button type="button" class="link-button" data-fill-target="related_id" data-fill-value="<?= (int)$c['id'] ?>">
              <?= e($c['kind'] === 'product' ? '商品' : '共筆') ?> #<?= (int)$c['id'] ?>《<?= e(str_limit($c['title'], 30)) ?>》
            </button>
            <?= $c['kind'] === 'product' ? e(label(PRODUCT_STATUS_LABELS, $c['status'])) : e(label(NOTE_STATUS_LABELS, $c['status'])) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="small muted">（沒有被下架的內容）</p>
      <?php endif; ?>
    </div>
    <div class="appeal-pick" data-show-if="appeal_type:report">
      <p class="small muted">與您有關、已處理的檢舉：</p>
      <?php if ($reportOptions): ?>
        <ul class="pick-list">
          <?php foreach ($reportOptions as $r): ?>
            <li><button type="button" class="link-button" data-fill-target="related_id" data-fill-value="<?= (int)$r['id'] ?>">
              檢舉 #<?= (int)$r['id'] ?>：<?= e(label(REPORT_TARGET_LABELS, $r['target_type'])) ?> #<?= (int)$r['target_id'] ?>（<?= e(report_reason_label($r['target_type'], $r['reason'])) ?>）
            </button>
            <?= e((int)$r['reporter_id'] === $uid ? '您是檢舉人' : '您是被檢舉人') ?> ・ <?= e(label(REPORT_STATUS_LABELS, $r['status'])) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="small muted">（沒有已處理的相關檢舉）</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="form-group">
      <label for="content">申訴內容（<?= APPEAL_CONTENT_MIN ?>–<?= APPEAL_CONTENT_MAX ?> 字）</label>
      <textarea id="content" name="content" rows="6" maxlength="<?= APPEAL_CONTENT_MAX ?>" data-counter="content-count" required><?= e($form['content']) ?></textarea>
      <p class="hint">請說明您認為處理不當的理由，可附上訂單編號、留言時間等佐證。<span id="content-count" class="char-count"></span></p>
      <?= field_error($errors, 'content') ?>
    </div>
    <button type="submit" class="btn btn-primary btn-block">送出申訴</button>
  </form>
</section>

<section class="card">
  <h2>我的申訴紀錄</h2>
  <?php if (!$appeals): ?>
    <p class="muted">目前沒有申訴紀錄。</p>
  <?php else: ?>
    <ul class="list appeal-list">
      <?php foreach ($appeals as $a): ?>
        <li>
          <div class="row">
            <strong>#<?= (int)$a['id'] ?> <?= e(label(APPEAL_TYPE_LABELS, $a['appeal_type'])) ?></strong>
            <?= appeal_status_tag($a['status']) ?>
            <span class="spacer"></span>
            <time class="muted small"><?= e(format_datetime($a['created_at'])) ?></time>
          </div>
          <p class="small muted">相關編號：<?= e(appeal_related_text($a['appeal_type'], $a['related_id'] !== null ? (int)$a['related_id'] : null)) ?></p>
          <p class="pre-wrap"><?= e($a['content']) ?></p>
          <?php if ($a['status'] !== 'pending'): ?>
            <div class="admin-reply">
              <strong>管理員回覆</strong>（<?= e(format_datetime($a['handled_at'])) ?>）：
              <span class="pre-wrap"><?= e($a['admin_reply']) ?></span>
            </div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php if ($isBlocked): ?>
  <p class="center"><a href="<?= e(url('login.php')) ?>">回登入頁</a></p>
<?php endif; ?>
<?php render_footer(); ?>
