<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();
$id = input_int('id');
if ($id === null || $id <= 0) {
    abort(404);
}
$report = db_one(
    'SELECT r.*, a.nickname AS reporter_name, a.email AS reporter_email, h.nickname AS handler_name
       FROM reports r JOIN users a ON a.id = r.reporter_id LEFT JOIN users h ON h.id = r.handled_by
      WHERE r.id = ?',
    [$id]
);
if ($report === null) {
    abort(404);
}
$self = 'admin/report.php?id=' . $id;
$type = (string)$report['target_type'];
$actions = report_actions_for($type);

if (is_post()) {
    try {
        $summary = admin_handle_report(
            $admin,
            $id,
            input('decision'),
            input('action', 'none'),
            input('admin_note'),
            input('also_block') === '1',
            mb_substr(input('block_reason'), 0, 200)
        );
        flash('success', '檢舉 #' . $id . ' 已處理：' . $summary . '。已通知檢舉人與被檢舉人。');
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect($self);
}

$target = report_load_target($type, (int)$report['target_id']);
$row = $target['row'] ?? null;
$reported = $report['reported_user_id'] !== null
    ? db_one('SELECT id, nickname, email, role, status, blocked_reason FROM users WHERE id = ?', [(int)$report['reported_user_id']])
    : null;
$counts = $reported ? report_user_counts((int)$reported['id']) : null;
if ($reported === null || $reported['role'] === 'admin') {
    $actions = array_values(array_diff($actions, ['block_user']));   // 管理員不能被封鎖
}
$orderId = $report['order_id'] !== null ? (int)$report['order_id'] : ($type === 'order' ? (int)$report['target_id'] : null);
$messages = $orderId ? report_order_messages($orderId) : [];
$related = db_all(
    'SELECT r.id, r.reason, r.status, r.created_at, u.nickname AS reporter_name
       FROM reports r JOIN users u ON u.id = r.reporter_id
      WHERE r.target_type = ? AND r.target_id = ? AND r.id <> ?
      ORDER BY r.id DESC LIMIT 20',
    [$type, (int)$report['target_id'], $id]
);
$isOpen = $report['status'] === 'open';
$overdue = $isOpen && report_is_overdue((string)$report['created_at']);

admin_header('檢舉 #' . $id);
?>
<p class="small"><a href="<?= e(url('admin/reports.php')) ?>">← 檢舉列表</a></p>
<section class="page-head">
  <h1>檢舉 #<?= $id ?> <?= report_status_tag($report['status']) ?> <?php if ($overdue): ?><?= admin_status_tag('逾 2 個工作日', 'red') ?><?php endif; ?></h1>
</section>

<div class="grid grid-2">
  <section class="card">
    <h2>檢舉內容</h2>
    <dl class="details">
      <dt>對象</dt><dd><?= e(report_target_text($type, (int)$report['target_id'], $target['title'] ?? null)) ?></dd>
      <dt>理由</dt><dd><strong><?= e(report_reason_label($type, $report['reason'])) ?></strong></dd>
      <dt>檢舉人</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$report['reporter_id'])) ?>"><?= e($report['reporter_name']) ?></a> <span class="small muted break"><?= e($report['reporter_email']) ?></span></dd>
      <dt>檢舉時間</dt><dd><?= e(format_datetime($report['created_at'])) ?></dd>
      <?php if ($isOpen): ?><dt>審查期限</dt><dd><?= e(report_deadline((string)$report['created_at'])->format('Y/m/d H:i')) ?>（<?= REPORT_SLA_BUSINESS_DAYS ?> 個工作日，不含週末）</dd><?php endif; ?>
    </dl>
    <h3>說明</h3>
    <p class="pre-wrap quote"><?= e($report['detail']) ?></p>
    <?php if (!$isOpen): ?>
      <h3>處理結果</h3>
      <dl class="details">
        <dt>結果</dt><dd><?= e(label(REPORT_STATUS_LABELS, $report['status'])) ?></dd>
        <dt>處置</dt><dd><?= e(report_resolution_label($report['resolution'])) ?></dd>
        <dt>處理人</dt><dd><?= e($report['handler_name'] ?? '—') ?></dd>
        <dt>處理時間</dt><dd><?= e(format_datetime($report['handled_at'])) ?></dd>
      </dl>
      <p class="pre-wrap quote"><?= e($report['admin_note']) ?></p>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>被檢舉人</h2>
    <?php if ($reported === null): ?>
      <p class="muted">—</p>
    <?php else: ?>
      <dl class="details">
        <dt>暱稱</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$reported['id'])) ?>"><?= e($reported['nickname']) ?></a> <?= admin_user_tag($reported['status']) ?></dd>
        <dt>信箱</dt><dd class="break"><?= e($reported['email']) ?></dd>
        <dt>累計被檢舉</dt><dd><?= $counts['total'] ?> 件（未處理 <?= $counts['open'] ?>、成立 <?= $counts['resolved'] ?>、不成立 <?= $counts['dismissed'] ?>）</dd>
      </dl>
      <?php if ($counts['open'] + $counts['resolved'] >= REPORT_REVIEW_THRESHOLD): ?>
        <p class="alert alert-warning">成立＋未處理檢舉已達 <?= REPORT_REVIEW_THRESHOLD ?> 件，屬於「待審查使用者」，請考慮封鎖（列入黑名單）。</p>
      <?php endif; ?>
      <p><a class="small" href="<?= e(url('admin/reports.php?status=all&user_id=' . (int)$reported['id'])) ?>">查看此人所有被檢舉紀錄</a></p>
    <?php endif; ?>
  </section>
</div>

<section class="card">
  <h2>被檢舉對象預覽</h2>
  <?php if ($target === null): ?>
    <p class="muted">內容已不存在。</p>
  <?php elseif ($type === 'user'): ?>
    <dl class="details">
      <dt>暱稱</dt><dd><?= e($row['nickname']) ?></dd>
      <dt>學校</dt><dd><?= e($row['school']) ?> <?= e($row['department']) ?></dd>
      <dt>狀態</dt><dd><?= admin_user_tag($row['status']) ?></dd>
    </dl>
  <?php elseif ($type === 'product'): ?>
    <div class="preview">
      <?= cover_img($row['cover_url'], $row['title']) ?>
      <dl class="details">
        <dt>書名</dt><dd><a href="<?= e(url('listing.php?id=' . (int)$row['id'])) ?>"><?= e($row['title']) ?></a></dd>
        <dt>ISBN</dt><dd><?= e($row['isbn13']) ?></dd>
        <dt>作者／版次</dt><dd><?= e($row['authors']) ?> <?= e($row['edition']) ?></dd>
        <dt>課程</dt><dd><?= e($row['course_name']) ?> <?= e($row['professor']) ?></dd>
        <dt>售價</dt><dd><?= e(format_price($row['price'])) ?></dd>
        <dt>狀態</dt><dd><?= admin_product_tag($row['status']) ?></dd>
      </dl>
    </div>
    <?php if ($row['description']): ?><p class="pre-wrap quote"><?= e($row['description']) ?></p><?php endif; ?>
  <?php elseif ($type === 'note'): ?>
    <dl class="details">
      <dt>標題</dt><dd><?= e($row['title']) ?></dd>
      <dt>作者</dt><dd><?= e($row['author_name']) ?></dd>
      <dt>課程</dt><dd><?= e($row['course_name']) ?> <?= e($row['professor']) ?></dd>
      <dt>連結</dt><dd class="break"><?php if (is_valid_http_url((string)$row['external_url'])): ?><a href="<?= e($row['external_url']) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= e($row['external_url']) ?></a><?php else: ?><?= e($row['external_url']) ?><?php endif; ?></dd>
      <dt>狀態</dt><dd><?= admin_note_tag($row['status']) ?></dd>
    </dl>
    <?php if ($row['description']): ?><p class="pre-wrap quote"><?= e($row['description']) ?></p><?php endif; ?>
    <?php if ($isOpen): ?>
      <p class="hint">共筆在被檢舉時已自動暫時下架（檢舉審查中）。判定「不成立」且沒有其他待處理檢舉時恢復公開；「成立＋下架內容」改為違規下架；成立但選其他處置時維持隱藏，可到<a href="<?= e(url('admin/notes.php?id=' . (int)$row['id'])) ?>">共筆管理</a>另行處理。</p>
    <?php endif; ?>
  <?php elseif ($type === 'review'): ?>
    <dl class="details">
      <dt>評價者</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$row['reviewer_id'])) ?>"><?= e($row['reviewer_name']) ?></a>（<?= $row['reviewer_role'] === 'buyer' ? '買方' : '賣方' ?>）</dd>
      <dt>被評價者</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$row['reviewee_id'])) ?>"><?= e($row['reviewee_name']) ?></a></dd>
      <dt>星等</dt><dd><?= stars((int)$row['rating']) ?></dd>
      <dt>訂單</dt><dd><a href="<?= e(url('order.php?id=' . (int)$row['order_id'])) ?>">#<?= (int)$row['order_id'] ?></a></dd>
      <dt>狀態</dt><dd><?= (int)$row['is_hidden'] === 1 ? admin_status_tag('已隱藏', 'gray') : admin_status_tag('顯示中', 'green') ?></dd>
    </dl>
    <p class="pre-wrap quote"><?= e($row['comment']) ?></p>
  <?php elseif ($type === 'order'): ?>
    <dl class="details">
      <dt>訂單</dt><dd><a href="<?= e(url('order.php?id=' . (int)$row['id'])) ?>">#<?= (int)$row['id'] ?></a>《<?= e($row['product_title']) ?>》</dd>
      <dt>買方</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$row['buyer_id'])) ?>"><?= e($row['buyer_name']) ?></a></dd>
      <dt>賣方</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$row['seller_id'])) ?>"><?= e($row['seller_name']) ?></a></dd>
      <dt>狀態</dt><dd><?= e(label(ORDER_STATUS_LABELS, $row['status'])) ?></dd>
      <dt>金額</dt><dd><?= e(format_price($row['price'])) ?></dd>
      <dt>交易方式</dt><dd><?= e(label(TRADE_METHOD_LABELS, $row['trade_method'])) ?>・<?= e(label(PAYMENT_METHOD_LABELS, $row['payment_method'])) ?> <?= e($row['payment_note']) ?></dd>
      <dt>約定</dt><dd><?= e($row['trade_note']) ?></dd>
      <dt>時間</dt><dd>下單 <?= e(format_datetime($row['created_at'])) ?><?= $row['confirmed_at'] ? '・確認 ' . e(format_datetime($row['confirmed_at'])) : '' ?><?= $row['cancelled_at'] ? '・取消 ' . e(format_datetime($row['cancelled_at'])) : '' ?><?= $row['completed_at'] ? '・完成 ' . e(format_datetime($row['completed_at'])) : '' ?></dd>
      <?php if ($row['cancel_reason']): ?><dt>取消原因</dt><dd><?= e($row['cancel_reason']) ?></dd><?php endif; ?>
    </dl>
  <?php endif; ?>

  <?php if ($orderId): ?>
    <h3>訂單留言紀錄（<?= count($messages) ?> 則）</h3>
    <?php if (!$messages): ?>
      <p class="muted">沒有留言。</p>
    <?php else: ?>
      <div class="chat thread-box">
        <?php foreach ($messages as $m): ?>
          <div class="msg<?= (int)$m['sender_id'] === (int)$report['reporter_id'] ? ' mine' : '' ?>">
            <div class="meta"><?= e($m['sender_name']) ?><?= (int)$m['sender_id'] === (int)$report['reporter_id'] ? '（檢舉人）' : '' ?> ・ <?= e(format_datetime($m['created_at'])) ?><?= $m['created_at'] > $report['created_at'] ? ' ・ 檢舉後' : '' ?></div>
            <div class="msg-body"><?= nl2br(e($m['body'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($related): ?>
<section class="card">
  <h2>同一對象的其他檢舉</h2>
  <ul class="list compact-list">
    <?php foreach ($related as $o): ?>
      <li><a href="<?= e(url('admin/report.php?id=' . (int)$o['id'])) ?>">#<?= (int)$o['id'] ?></a> <?= e(report_reason_label($type, $o['reason'])) ?>・<?= e($o['reporter_name']) ?> <?= report_status_tag($o['status']) ?> <span class="small muted"><?= e(format_datetime($o['created_at'])) ?></span></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($isOpen): ?>
<section class="card">
  <h2>處理檢舉</h2>
  <form method="post" action="<?= e(url($self)) ?>" class="report-handle" data-confirm="確定送出處理結果嗎？會通知檢舉人與被檢舉人。">
    <?= csrf_field() ?>
    <fieldset>
      <legend>處理結果</legend>
      <label class="radio"><input type="radio" name="decision" value="dismissed"> 不成立<?= $type === 'note' ? '（共筆恢復公開）' : '' ?></label>
      <label class="radio"><input type="radio" name="decision" value="resolved"> 成立</label>
    </fieldset>
    <fieldset data-show-if="decision:resolved">
      <legend>處置</legend>
      <?php foreach ($actions as $i => $act): ?>
        <label class="radio"><input type="radio" name="action" value="<?= e($act) ?>"<?= $i === 0 ? ' checked' : '' ?>>
          <?= e(label(REPORT_ACTION_LABELS, $act)) ?><?= $act === 'takedown' ? ($type === 'product' ? '（商品改為違規下架）' : '（共筆改為違規下架）') : '' ?><?= $act === 'warn' ? '（以處理說明作為警告內容）' : '' ?></label>
      <?php endforeach; ?>
      <?php if ($reported && $reported['role'] !== 'admin'): ?>
        <label class="checkbox" data-show-if="action:takedown,hide_review,warn"><input type="checkbox" name="also_block" value="1"> 同時封鎖被檢舉人（屢犯者列入黑名單）</label>
        <div class="form-group" data-show-if="action:block_user|also_block:1">
          <label for="block_reason">封鎖原因（會通知被檢舉人；留空則使用檢舉理由）</label>
          <input type="text" id="block_reason" name="block_reason" maxlength="200">
        </div>
      <?php endif; ?>
    </fieldset>
    <div class="form-group">
      <label for="admin_note">處理說明（必填，記錄於檢舉與操作紀錄）</label>
      <textarea id="admin_note" name="admin_note" rows="3" maxlength="1000" required></textarea>
    </div>
    <button type="submit" class="btn btn-primary">送出處理結果</button>
  </form>
</section>
<?php endif; ?>
<?php render_footer(); ?>
