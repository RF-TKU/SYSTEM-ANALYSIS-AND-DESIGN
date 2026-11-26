<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

if (is_post()) {
    $reviewId = input_int('review_id');
    try {
        if ($reviewId === null) {
            throw new AdminActionError('找不到這則評價');
        }
        $action = input('action');
        if (!in_array($action, ['hide', 'unhide'], true)) {
            throw new AdminActionError('未知的操作');
        }
        admin_tx(fn() => admin_review_set_hidden_tx($admin, $reviewId, $action === 'hide', mb_substr(input('note'), 0, 200)));
        flash('success', '評價 #' . $reviewId . ($action === 'hide' ? ' 已隱藏，不列入平均評價。' : ' 已取消隱藏。'));
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect(admin_return_path('admin/reviews.php'));
}

$anomalies = review_anomalies();

$id = input_int('id');
$revieweeId = input_int('reviewee_id');
$reviewerId = input_int('reviewer_id');
$low = input('low') === '1';
$recent = input('recent') === '1';
$hidden = input('hidden');

$where = ['1 = 1'];
$params = [];
if ($id !== null && $id > 0) {
    $where[] = 'r.id = ?';
    $params[] = $id;
}
if ($revieweeId !== null && $revieweeId > 0) {
    $where[] = 'r.reviewee_id = ?';
    $params[] = $revieweeId;
}
if ($reviewerId !== null && $reviewerId > 0) {
    $where[] = 'r.reviewer_id = ?';
    $params[] = $reviewerId;
}
if ($low) {
    $where[] = 'r.rating <= ?';
    $params[] = REVIEW_LOW_RATING;
}
if ($recent) {
    $where[] = 'r.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
    $params[] = REVIEW_ANOMALY_DAYS;
}
if ($hidden === '1' || $hidden === '0') {
    $where[] = 'r.is_hidden = ?';
    $params[] = (int)$hidden;
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value("SELECT COUNT(*) FROM reviews r WHERE {$whereSql}", $params);
$reviews = db_all(
    "SELECT r.*, a.nickname AS reviewer_name, b.nickname AS reviewee_name
       FROM reviews r JOIN users a ON a.id = r.reviewer_id JOIN users b ON b.id = r.reviewee_id
      WHERE {$whereSql}
      ORDER BY r.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);
$returnPath = admin_current_path(['id', 'reviewee_id', 'reviewer_id', 'low', 'recent', 'hidden', 'page']);

admin_header('評價管理');
?>
<section class="page-head">
  <h1>評價管理</h1>
</section>

<section class="card">
  <h2>評價異常（人工複查）</h2>
  <p class="hint"><?= REVIEW_ANOMALY_DAYS ?> 天內收到或給出 <?= REVIEW_ANOMALY_MIN ?> 則以上 <?= REVIEW_LOW_RATING ?> 星（含）以下評價的使用者（已隱藏的評價不計）。可能是報復性評價或惡意洗評價，請檢視後決定是否隱藏。</p>
  <div class="grid grid-2">
    <div>
      <h3>集中收到低分評價</h3>
      <?php if (!$anomalies['received']): ?>
        <p class="muted small">無</p>
      <?php else: ?>
        <ul class="list compact-list">
          <?php foreach ($anomalies['received'] as $a): ?>
            <li><a href="<?= e(url('admin/user.php?id=' . (int)$a['id'])) ?>"><?= e($a['nickname']) ?></a>
              <span class="small muted">收到 <?= (int)$a['low_count'] ?> 則・最近 <?= e(format_datetime($a['last_at'])) ?></span>
              <a class="small" href="<?= e(url('admin/reviews.php?reviewee_id=' . (int)$a['id'] . '&low=1&recent=1')) ?>">檢視評價</a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <div>
      <h3>集中給出低分評價</h3>
      <?php if (!$anomalies['given']): ?>
        <p class="muted small">無</p>
      <?php else: ?>
        <ul class="list compact-list">
          <?php foreach ($anomalies['given'] as $a): ?>
            <li><a href="<?= e(url('admin/user.php?id=' . (int)$a['id'])) ?>"><?= e($a['nickname']) ?></a>
              <span class="small muted">給出 <?= (int)$a['low_count'] ?> 則・最近 <?= e(format_datetime($a['last_at'])) ?></span>
              <a class="small" href="<?= e(url('admin/reviews.php?reviewer_id=' . (int)$a['id'] . '&low=1&recent=1')) ?>">檢視評價</a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>
</section>

<form method="get" action="<?= e(url('admin/reviews.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="hidden">顯示狀態</label>
    <select id="hidden" name="hidden">
      <option value="">全部</option>
      <option value="0"<?= $hidden === '0' ? ' selected' : '' ?>>顯示中</option>
      <option value="1"<?= $hidden === '1' ? ' selected' : '' ?>>已隱藏</option>
    </select>
  </div>
  <div class="form-group">
    <label class="checkbox"><input type="checkbox" name="low" value="1"<?= $low ? ' checked' : '' ?>> 只看 <?= REVIEW_LOW_RATING ?> 星以下</label>
    <label class="checkbox"><input type="checkbox" name="recent" value="1"<?= $recent ? ' checked' : '' ?>> 只看 <?= REVIEW_ANOMALY_DAYS ?> 天內</label>
  </div>
  <?php if ($revieweeId): ?><input type="hidden" name="reviewee_id" value="<?= (int)$revieweeId ?>"><?php endif; ?>
  <?php if ($reviewerId): ?><input type="hidden" name="reviewer_id" value="<?= (int)$reviewerId ?>"><?php endif; ?>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">篩選</button>
    <a class="btn" href="<?= e(url('admin/reviews.php')) ?>">清除</a>
  </div>
</form>
<?php if ($revieweeId || $reviewerId || $id): ?>
  <p class="small">已篩選<?= $revieweeId ? '被評價者 #' . (int)$revieweeId : '' ?><?= $reviewerId ? '評價者 #' . (int)$reviewerId : '' ?><?= $id ? '評價 #' . (int)$id : '' ?>・<a href="<?= e(url('admin/reviews.php')) ?>">顯示全部</a></p>
<?php endif; ?>

<?php if (!$reviews): ?>
  <p class="empty">沒有符合條件的評價。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>評價者 → 被評價者</th><th>星等／內容</th><th>時間</th><th>管理</th></tr></thead>
      <tbody>
        <?php foreach ($reviews as $r): ?>
          <tr<?= (int)$r['is_hidden'] === 1 ? ' class="row-muted"' : '' ?>>
            <td><?= (int)$r['id'] ?></td>
            <td><a href="<?= e(url('admin/user.php?id=' . (int)$r['reviewer_id'])) ?>"><?= e($r['reviewer_name']) ?></a>（<?= $r['reviewer_role'] === 'buyer' ? '買方' : '賣方' ?>）→
              <a href="<?= e(url('admin/user.php?id=' . (int)$r['reviewee_id'])) ?>"><?= e($r['reviewee_name']) ?></a><br>
              <a class="small" href="<?= e(url('order.php?id=' . (int)$r['order_id'])) ?>">訂單 #<?= (int)$r['order_id'] ?></a></td>
            <td><?= stars((int)$r['rating']) ?><?php if ((int)$r['is_hidden'] === 1): ?> <?= admin_status_tag('已隱藏', 'gray') ?><?php endif; ?>
              <?php if ($r['comment'] !== ''): ?><br><span class="small pre-wrap"><?= e($r['comment']) ?></span><?php endif; ?></td>
            <td class="small nowrap"><?= e(format_datetime($r['created_at'])) ?></td>
            <td class="admin-action-cell">
              <form method="post" action="<?= e(url('admin/reviews.php')) ?>" class="inline-action" data-confirm="<?= (int)$r['is_hidden'] === 1 ? '確定要取消隱藏這則評價嗎？取消後會重新列入平均。' : '確定要隱藏這則評價嗎？隱藏後不列入平均。' ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="return" value="<?= e($returnPath) ?>">
                <?php if ((int)$r['is_hidden'] === 1): ?>
                  <input type="hidden" name="action" value="unhide">
                  <button type="submit" class="btn btn-sm">取消隱藏</button>
                <?php else: ?>
                  <input type="hidden" name="action" value="hide">
                  <input type="text" name="note" maxlength="200" placeholder="原因（選填）" aria-label="隱藏原因">
                  <button type="submit" class="btn btn-sm btn-outline-danger">隱藏</button>
                <?php endif; ?>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['id' => $id ? (string)$id : '', 'reviewee_id' => $revieweeId ? (string)$revieweeId : '', 'reviewer_id' => $reviewerId ? (string)$reviewerId : '', 'low' => $low ? '1' : '', 'recent' => $recent ? '1' : '', 'hidden' => $hidden], fn($v) => $v !== '')) ?>
<?php endif; ?>
<?php render_footer(); ?>
