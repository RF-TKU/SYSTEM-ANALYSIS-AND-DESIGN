<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/reports.php';

// 檢舉：report.php?type={user|product|note|review|order}&id={id}
$user = require_login();
$uid = (int)$user['id'];

$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
$id = is_string($_GET['id'] ?? null) && preg_match('/^\d{1,10}$/', $_GET['id']) ? (int)$_GET['id'] : 0;
if (!isset(REPORT_REASONS_BY_TYPE[$type]) || $id <= 0) {
    abort(404);
}
$target = report_load_target($type, $id);
if ($target === null || !report_target_visible($target, $user)) {
    abort(404);   // 一般頁面看不到的內容（已下架商品、隱藏共筆／評價、未驗證帳號）在檢舉頁也不顯示
}
if ($type === 'order' && !report_is_order_party($target, $uid)) {
    abort(403, '只有這筆訂單的買方或賣方可以檢舉此訂單');
}
if (report_is_own($target, $uid)) {
    abort(403, '不能檢舉自己或自己的內容');
}

$reasons = REPORT_REASONS_BY_TYPE[$type];
$messages = $type === 'order' ? report_order_messages($id) : [];
$selfUrl = 'report.php?type=' . rawurlencode($type) . '&id=' . $id;
$errors = [];
$form = ['reason' => '', 'detail' => ''];

if (is_post()) {
    $form = ['reason' => input('reason'), 'detail' => input('detail')];
    $errors = report_validate($user, $target, $form['reason'], $form['detail']);
    if (!$errors) {
        try {
            $result = report_create($user, $target, $form['reason'], $form['detail']);
            flash('success', '已收到您的檢舉（編號 #' . $result['id'] . '），管理員將於 2 個工作日內審查，處理結果會以站內通知告訴您。'
                . ($result['note_hidden'] ? '這份共筆已先暫時下架，待管理員審查。' : ''));
            redirect(report_after_redirect($target));
        } catch (ReportError $ex) {
            $errors['target'] = $ex->getMessage();
        }
    }
}

$problem = report_target_problem($target);
$already = report_has_open($uid, $type, $id);
$canSubmit = $problem === null && !$already;
$row = $target['row'];

render_header('檢舉' . label(REPORT_TARGET_LABELS, $type), ['narrow' => true, 'css' => ['admin.css'], 'js' => ['admin.js']]);
?>
<section class="card">
  <h1>檢舉<?= e(label(REPORT_TARGET_LABELS, $type)) ?></h1>

  <div class="report-target">
    <h2 class="small muted">被檢舉的<?= e(label(REPORT_TARGET_LABELS, $type)) ?></h2>
    <?php if ($type === 'user'): ?>
      <dl class="details">
        <dt>暱稱</dt><dd><a href="<?= e(url($target['link'])) ?>"><?= e($row['nickname']) ?></a></dd>
        <dt>學校</dt><dd><?= e($row['school']) ?> <?= e($row['department']) ?></dd>
      </dl>
    <?php elseif ($type === 'product'): ?>
      <dl class="details">
        <dt>書名</dt><dd><a href="<?= e(url($target['link'])) ?>"><?= e($row['title']) ?></a></dd>
        <dt>ISBN</dt><dd><?= e($row['isbn13']) ?></dd>
        <dt>賣家</dt><dd><?= e($row['seller_name']) ?></dd>
        <dt>售價</dt><dd><?= e(format_price($row['price'])) ?></dd>
        <dt>狀態</dt><dd><?= e(label(PRODUCT_STATUS_LABELS, $row['status'])) ?></dd>
      </dl>
    <?php elseif ($type === 'note'): ?>
      <dl class="details">
        <dt>標題</dt><dd><?= e($row['title']) ?></dd>
        <dt>課程</dt><dd><?= e($row['course_name']) ?> <?= e($row['professor']) ?></dd>
        <dt>作者</dt><dd><?= e($row['author_name']) ?></dd>
        <dt>狀態</dt><dd><?= e(label(NOTE_STATUS_LABELS, $row['status'])) ?></dd>
      </dl>
      <p class="alert alert-info">共筆被檢舉後會<strong>立即暫時下架</strong>，由管理員在 2 個工作日內審查；檢舉不成立會恢復公開。</p>
    <?php elseif ($type === 'review'): ?>
      <dl class="details">
        <dt>評價者</dt><dd><?= e($row['reviewer_name']) ?></dd>
        <dt>被評價者</dt><dd><?= e($row['reviewee_name']) ?></dd>
        <dt>星等</dt><dd><?= stars((int)$row['rating']) ?></dd>
        <dt>內容</dt><dd><?= e($row['comment']) ?: '<span class="muted">（未填寫）</span>' ?></dd>
      </dl>
    <?php elseif ($type === 'order'): ?>
      <dl class="details">
        <dt>訂單</dt><dd><a href="<?= e(url($target['link'])) ?>">#<?= (int)$row['id'] ?></a>《<?= e($row['product_title']) ?>》</dd>
        <dt>買方</dt><dd><?= e($row['buyer_name']) ?></dd>
        <dt>賣方</dt><dd><?= e($row['seller_name']) ?></dd>
        <dt>狀態</dt><dd><?= e(label(ORDER_STATUS_LABELS, $row['status'])) ?></dd>
        <dt>交易方式</dt><dd><?= e(label(TRADE_METHOD_LABELS, $row['trade_method'])) ?> <?= e($row['trade_note']) ?></dd>
      </dl>
    <?php endif; ?>
  </div>

  <?php if ($type === 'order'): ?>
    <div class="report-thread">
      <h2>訂單留言紀錄</h2>
      <?php if ($messages): ?>
        <p class="hint">檢舉「放鳥」或「交易糾紛」時，管理員會依以下留言紀錄審查（檢舉送出後會一併附上）。</p>
        <div class="chat thread-box">
          <?php foreach ($messages as $m): ?>
            <div class="msg<?= (int)$m['sender_id'] === $uid ? ' mine' : '' ?>">
              <div class="meta"><?= e($m['sender_name']) ?> ・ <?= e(format_datetime($m['created_at'])) ?></div>
              <div class="msg-body"><?= nl2br(e($m['body'])) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <p class="alert alert-warning">這筆訂單目前沒有任何留言紀錄，<strong>無法以「放鳥」檢舉</strong>（放鳥檢舉必須附上訂單留言紀錄）。</p>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?= error_summary($errors) ?>

  <?php if ($problem !== null): ?>
    <div class="alert alert-info"><?= e($problem) ?></div>
  <?php elseif ($already && !is_post()): ?>
    <div class="alert alert-info">您已經檢舉過這個項目，管理員處理中，處理結果會以站內通知告訴您。</div>
  <?php endif; ?>

  <?php if ($canSubmit): ?>
  <form method="post" action="<?= e(url($selfUrl)) ?>" novalidate>
    <?= csrf_field() ?>
    <fieldset>
      <legend>檢舉理由</legend>
      <?php foreach ($reasons as $r): ?>
        <label class="radio">
          <input type="radio" name="reason" value="<?= e($r) ?>"<?= $form['reason'] === $r ? ' checked' : '' ?><?= $r === 'no_show' && !$messages ? ' disabled' : '' ?>>
          <span><?= e(report_reason_label($type, $r)) ?><?php if ($r === 'no_show' && !$messages): ?> <span class="muted small">（需有訂單留言紀錄）</span><?php endif; ?></span>
        </label>
      <?php endforeach; ?>
      <?= field_error($errors, 'reason') ?>
    </fieldset>
    <div class="form-group">
      <label for="detail">說明（<?= REPORT_DETAIL_MIN ?>–<?= REPORT_DETAIL_MAX ?> 字）</label>
      <textarea id="detail" name="detail" maxlength="<?= REPORT_DETAIL_MAX ?>" rows="5" data-counter="detail-count" required><?= e($form['detail']) ?></textarea>
      <p class="hint">請具體說明發生的情況（時間、地點、違規之處），方便管理員審查。<span id="detail-count" class="char-count"></span></p>
      <?= field_error($errors, 'detail') ?>
    </div>
    <p class="hint">惡意或不實檢舉經查證屬實者，可能被列入黑名單。</p>
    <div class="actions">
      <button type="submit" class="btn btn-danger">送出檢舉</button>
      <a class="btn" href="<?= e(url($target['link'])) ?>">取消</a>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
