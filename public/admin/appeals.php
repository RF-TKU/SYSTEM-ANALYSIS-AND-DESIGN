<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

if (is_post()) {
    $appealId = input_int('appeal_id');
    $restore = input('restore_kind');
    try {
        if ($appealId === null) {
            throw new AdminActionError('找不到這筆申訴');
        }
        $summary = admin_handle_appeal($admin, $appealId, input('decision'), input('reply'), in_array($restore, ['product', 'note'], true) ? $restore : null);
        flash('success', '申訴 #' . $appealId . ' 已處理：' . $summary . '，已通知申訴人。');
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect(admin_return_path('admin/appeals.php'));
}

$status = input('status', 'pending');
$type = input('type');
$id = input_int('id');

$where = ['1 = 1'];
$params = [];
if (isset(APPEAL_STATUS_LABELS[$status])) {
    $where[] = 'a.status = ?';
    $params[] = $status;
} else {
    $status = 'all';
}
if (isset(APPEAL_TYPE_LABELS[$type])) {
    $where[] = 'a.appeal_type = ?';
    $params[] = $type;
}
if ($id !== null && $id > 0) {
    $where[] = 'a.id = ?';
    $params[] = $id;
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(20);
$total = (int)db_value("SELECT COUNT(*) FROM appeals a WHERE {$whereSql}", $params);
$appeals = db_all(
    "SELECT a.*, u.nickname, u.email, u.status AS user_status, u.blocked_reason, u.blocked_at, h.nickname AS handler_name
       FROM appeals a
       JOIN users u ON u.id = a.user_id
       LEFT JOIN users h ON h.id = a.handled_by
      WHERE {$whereSql}
      ORDER BY (a.status = 'pending') DESC, a.created_at " . ($status === 'pending' ? 'ASC' : 'DESC') . ", a.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);
$returnPath = admin_current_path(['status', 'type', 'id', 'page']);

admin_header('申訴管理');
?>
<section class="page-head">
  <h1>申訴管理</h1>
  <span class="muted small">共 <?= $total ?> 筆</span>
</section>

<form method="get" action="<?= e(url('admin/appeals.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="status">狀態</label>
    <select id="status" name="status">
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>全部</option>
      <?php foreach (APPEAL_STATUS_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-group">
    <label for="type">類型</label>
    <select id="type" name="type">
      <option value="">全部</option>
      <?php foreach (APPEAL_TYPE_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">篩選</button>
    <a class="btn" href="<?= e(url('admin/appeals.php')) ?>">清除</a>
  </div>
</form>

<?php if (!$appeals): ?>
  <p class="empty">沒有符合條件的申訴。</p>
<?php else: ?>
  <?php foreach ($appeals as $a):
      $aid = (int)$a['id'];
      $relatedId = $a['related_id'] !== null ? (int)$a['related_id'] : null;
      $candidates = $a['appeal_type'] === 'takedown' && $relatedId !== null ? appeal_takedown_candidates((int)$a['user_id'], $relatedId) : [];
      ?>
    <article class="card appeal-card" id="appeal-<?= $aid ?>">
      <div class="row">
        <h2 class="appeal-title">#<?= $aid ?> <?= e(label(APPEAL_TYPE_LABELS, $a['appeal_type'])) ?></h2>
        <?= appeal_status_tag($a['status']) ?>
        <span class="spacer"></span>
        <time class="small muted"><?= e(format_datetime($a['created_at'])) ?></time>
      </div>
      <dl class="details">
        <dt>申訴人</dt><dd><a href="<?= e(url('admin/user.php?id=' . (int)$a['user_id'])) ?>"><?= e($a['nickname']) ?></a> <?= admin_user_tag($a['user_status']) ?> <span class="small muted break"><?= e($a['email']) ?></span></dd>
        <?php if ($a['appeal_type'] === 'block'): ?>
          <dt>封鎖原因</dt><dd><?= e($a['blocked_reason'] ?? '—') ?><?= $a['blocked_at'] ? '（' . e(format_datetime($a['blocked_at'])) . '）' : '' ?></dd>
        <?php elseif ($a['appeal_type'] === 'report'): ?>
          <dt>相關檢舉</dt><dd><?php if ($relatedId): ?><a href="<?= e(url('admin/report.php?id=' . $relatedId)) ?>">檢舉 #<?= $relatedId ?></a><?php else: ?>—<?php endif; ?></dd>
        <?php else: ?>
          <dt>相關內容</dt><dd>
            <?php if (!$candidates): ?>
              編號 #<?= e((string)$relatedId) ?><span class="small muted">（目前不在下架狀態）</span>
            <?php else: ?>
              <?php foreach ($candidates as $c): ?>
                <a href="<?= e(url($c['kind'] === 'product' ? 'admin/listings.php?id=' . $c['id'] : 'admin/notes.php?id=' . $c['id'])) ?>"><?= e($c['kind'] === 'product' ? '商品' : '共筆') ?> #<?= $c['id'] ?>《<?= e(str_limit($c['title'], 30)) ?>》</a>
                <?= $c['kind'] === 'product' ? admin_product_tag($c['status']) : admin_note_tag($c['status']) ?><br>
              <?php endforeach; ?>
            <?php endif; ?>
          </dd>
        <?php endif; ?>
      </dl>
      <p class="pre-wrap quote"><?= e($a['content']) ?></p>

      <?php if ($a['status'] === 'pending'): ?>
        <form method="post" action="<?= e(url('admin/appeals.php')) ?>" class="appeal-handle" data-confirm="確定送出申訴處理結果嗎？">
          <?= csrf_field() ?>
          <input type="hidden" name="appeal_id" value="<?= $aid ?>">
          <input type="hidden" name="return" value="<?= e($returnPath) ?>">
          <fieldset>
            <legend>處理結果</legend>
            <label class="radio"><input type="radio" name="decision" value="approved">
              申訴成立<?php if ($a['appeal_type'] === 'block'): ?>（解除封鎖並寄信通知）<?php elseif ($a['appeal_type'] === 'takedown'): ?>（恢復內容：共筆改為公開、商品改為上架中）<?php else: ?>（不會自動變更內容，請視需要另行處理）<?php endif; ?></label>
            <label class="radio"><input type="radio" name="decision" value="rejected"> 駁回</label>
          </fieldset>
          <?php if (count($candidates) > 1): ?>
            <div class="form-group">
              <label for="restore-<?= $aid ?>">此編號同時對應到商品與共筆，要恢復哪一個？</label>
              <select id="restore-<?= $aid ?>" name="restore_kind">
                <?php foreach ($candidates as $c): ?>
                  <option value="<?= e($c['kind']) ?>"><?= e($c['kind'] === 'product' ? '商品' : '共筆') ?> #<?= $c['id'] ?>《<?= e(str_limit($c['title'], 20)) ?>》</option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endif; ?>
          <div class="form-group">
            <label for="reply-<?= $aid ?>">回覆內容（必填，會通知申訴人<?= $a['appeal_type'] === 'block' ? '並寄 Email' : '' ?>）</label>
            <textarea id="reply-<?= $aid ?>" name="reply" rows="3" maxlength="1000" required></textarea>
          </div>
          <button type="submit" class="btn btn-primary">送出</button>
        </form>
      <?php else: ?>
        <div class="admin-reply">
          <strong>回覆</strong>（<?= e($a['handler_name'] ?? '—') ?>・<?= e(format_datetime($a['handled_at'])) ?>）：
          <span class="pre-wrap"><?= e($a['admin_reply']) ?></span>
        </div>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  <?= pagination_links($page, $perPage, $total, array_filter(['status' => $status, 'type' => $type, 'id' => $id ? (string)$id : ''])) ?>
<?php endif; ?>
<?php render_footer(); ?>
