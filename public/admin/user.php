<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();
$id = input_int('id');
if ($id === null || $id <= 0) {
    abort(404);
}
$u = db_one('SELECT * FROM users WHERE id = ?', [$id]);
if ($u === null) {
    abort(404);
}
$self = 'admin/user.php?id=' . $id;
$canBlock = $u['role'] !== 'admin' && (int)$u['id'] !== (int)$admin['id'];

if (is_post()) {
    $action = input('action');
    try {
        switch ($action) {
            case 'block':
                if (!$canBlock) {
                    throw new AdminActionError('不能封鎖管理員或自己');
                }
                admin_block_user($admin, $id, input('reason'));
                flash('success', '已封鎖「' . $u['nickname'] . '」，並已寄送 Email 與站內通知。');
                break;
            case 'unblock':
                admin_unblock_user($admin, $id, mb_substr(input('note'), 0, 200));
                flash('success', '已解除封鎖「' . $u['nickname'] . '」，並已寄送 Email 通知。');
                break;
            case 'warn':
                admin_tx(fn() => admin_warn_user_tx($admin, $id, input('message')));
                flash('success', '已發送站內警告給「' . $u['nickname'] . '」。');
                break;
            default:
                throw new AdminActionError('未知的操作');
        }
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect($self);
}

$counts = report_user_counts($id);
$reportsAgainst = db_all(
    'SELECT r.*, u.nickname AS reporter_name FROM reports r JOIN users u ON u.id = r.reporter_id
      WHERE r.reported_user_id = ? ORDER BY r.id DESC LIMIT 50',
    [$id]
);
$reportsFiled = (int)db_value('SELECT COUNT(*) FROM reports WHERE reporter_id = ?', [$id]);
$reviews = db_all(
    'SELECT r.*, u.nickname AS reviewer_name FROM reviews r JOIN users u ON u.id = r.reviewer_id
      WHERE r.reviewee_id = ? ORDER BY r.id DESC LIMIT 50',
    [$id]
);
$avg = db_value('SELECT AVG(rating) FROM reviews WHERE reviewee_id = ? AND is_hidden = 0', [$id]);
$products = db_all('SELECT id, title, isbn13, price, status, created_at FROM products WHERE seller_id = ? ORDER BY id DESC LIMIT 50', [$id]);
$notes = db_all('SELECT id, title, course_name, status, created_at FROM notes WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$id]);
$appeals = db_all('SELECT * FROM appeals WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]);

admin_header('使用者 ' . $u['nickname']);
?>
<p class="small"><a href="<?= e(url('admin/users.php')) ?>">← 使用者列表</a></p>
<section class="page-head">
  <h1><?= e($u['nickname']) ?> <?= admin_user_tag($u['status']) ?> <?php if ($u['role'] === 'admin'): ?><?= admin_status_tag('管理員', 'orange') ?><?php endif; ?></h1>
  <a class="btn btn-sm" href="<?= e(url('user.php?id=' . $id)) ?>">公開個人頁</a>
</section>

<div class="grid grid-2">
  <section class="card">
    <h2>基本資料</h2>
    <dl class="details">
      <dt>編號</dt><dd>#<?= (int)$u['id'] ?></dd>
      <dt>信箱</dt><dd class="break"><?= e($u['email']) ?></dd>
      <dt>學校</dt><dd><?= e($u['school']) ?></dd>
      <dt>科系</dt><dd><?= e($u['department']) ?: '—' ?></dd>
      <dt>信箱驗證</dt><dd><?= $u['email_verified_at'] ? e(format_datetime($u['email_verified_at'])) : '未驗證' ?></dd>
      <dt>註冊時間</dt><dd><?= e(format_datetime($u['created_at'])) ?></dd>
      <dt>平均評價</dt><dd><?= stars($avg !== null ? (float)$avg : null) ?> <span class="small muted">（<?= count($reviews) ?> 則）</span></dd>
      <dt>被檢舉</dt><dd>共 <?= $counts['total'] ?> 件（未處理 <?= $counts['open'] ?>、成立 <?= $counts['resolved'] ?>、不成立 <?= $counts['dismissed'] ?>）</dd>
      <dt>提出檢舉</dt><dd><?= $reportsFiled ?> 件</dd>
      <?php if ($u['status'] === 'blocked'): ?>
        <dt>封鎖原因</dt><dd><?= e($u['blocked_reason']) ?></dd>
        <dt>封鎖時間</dt><dd><?= e(format_datetime($u['blocked_at'])) ?></dd>
      <?php endif; ?>
    </dl>
    <?php if ($counts['open'] + $counts['resolved'] >= REPORT_REVIEW_THRESHOLD && $u['status'] === 'active'): ?>
      <p class="alert alert-warning">此使用者的成立＋未處理檢舉已達 <?= REPORT_REVIEW_THRESHOLD ?> 件，請審查是否列入黑名單。</p>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>黑名單</h2>
    <?php if (!$canBlock): ?>
      <p class="muted">管理員帳號或您自己的帳號不能封鎖。</p>
    <?php elseif ($u['status'] === 'active'): ?>
      <form method="post" action="<?= e(url($self)) ?>" data-confirm="確定要封鎖這個使用者嗎？對方將無法登入，並會收到 Email 通知。">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="block">
        <div class="form-group">
          <label for="reason">封鎖原因（必填，會通知使用者）</label>
          <input type="text" id="reason" name="reason" maxlength="200" required placeholder="例如：多次放鳥經檢舉成立">
        </div>
        <button type="submit" class="btn btn-danger">封鎖使用者</button>
      </form>
    <?php else: ?>
      <form method="post" action="<?= e(url($self)) ?>" data-confirm="確定要解除封鎖嗎？">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="unblock">
        <div class="form-group">
          <label for="note">說明（選填，會寫在通知信）</label>
          <input type="text" id="note" name="note" maxlength="200">
        </div>
        <button type="submit" class="btn btn-primary">解除封鎖</button>
      </form>
    <?php endif; ?>
    <?php if ($u['status'] === 'active'): ?>
      <hr>
      <form method="post" action="<?= e(url($self)) ?>" data-confirm="確定要發送這則警告嗎？對方會收到站內通知。">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="warn">
        <div class="form-group">
          <label for="message">站內警告</label>
          <input type="text" id="message" name="message" maxlength="200" required placeholder="例如：請依約定時間面交">
        </div>
        <button type="submit" class="btn btn-secondary">發送警告</button>
      </form>
    <?php endif; ?>
  </section>
</div>

<section class="card">
  <div class="row"><h2>被檢舉紀錄</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/reports.php?status=all&user_id=' . $id)) ?>">在檢舉列表中查看</a></div>
  <?php if (!$reportsAgainst): ?>
    <p class="muted">沒有被檢舉紀錄。</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>#</th><th>對象</th><th>理由</th><th>檢舉人</th><th>狀態</th><th>處置</th><th>時間</th></tr></thead>
        <tbody>
          <?php foreach ($reportsAgainst as $r): ?>
            <tr>
              <td><a href="<?= e(url('admin/report.php?id=' . (int)$r['id'])) ?>">#<?= (int)$r['id'] ?></a></td>
              <td><?= e(label(REPORT_TARGET_LABELS, $r['target_type'])) ?> #<?= (int)$r['target_id'] ?></td>
              <td><?= e(report_reason_label($r['target_type'], $r['reason'])) ?></td>
              <td><?= e($r['reporter_name']) ?></td>
              <td><?= report_status_tag($r['status']) ?></td>
              <td class="small"><?= e(report_resolution_label($r['resolution'])) ?></td>
              <td class="small"><?= e(format_datetime($r['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="row"><h2>收到的評價</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/reviews.php?reviewee_id=' . $id)) ?>">在評價管理中查看</a></div>
  <?php if (!$reviews): ?>
    <p class="muted">尚無評價。</p>
  <?php else: ?>
    <ul class="list compact-list">
      <?php foreach ($reviews as $r): ?>
        <li>
          <?= stars((int)$r['rating']) ?> <strong><?= e($r['reviewer_name']) ?></strong>
          <span class="small muted">（<?= $r['reviewer_role'] === 'buyer' ? '買方' : '賣方' ?>・訂單 #<?= (int)$r['order_id'] ?>・<?= e(format_datetime($r['created_at'])) ?>）</span>
          <?php if ((int)$r['is_hidden'] === 1): ?><?= admin_status_tag('已隱藏', 'gray') ?><?php endif; ?>
          <?php if ($r['comment'] !== ''): ?><p class="small pre-wrap"><?= e($r['comment']) ?></p><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<div class="grid grid-2">
  <section class="card">
    <div class="row"><h2>商品</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/listings.php?seller_id=' . $id)) ?>">管理</a></div>
    <?php if (!$products): ?>
      <p class="muted">沒有上架紀錄。</p>
    <?php else: ?>
      <ul class="list compact-list">
        <?php foreach ($products as $p): ?>
          <li><a href="<?= e(url('admin/listings.php?id=' . (int)$p['id'])) ?>">#<?= (int)$p['id'] ?> <?= e($p['title']) ?></a> <?= admin_product_tag($p['status']) ?>
            <div class="meta"><span><?= e(format_price($p['price'])) ?></span><span><?= e(format_datetime($p['created_at'])) ?></span></div></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="card">
    <div class="row"><h2>共筆</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/notes.php?user_id=' . $id)) ?>">管理</a></div>
    <?php if (!$notes): ?>
      <p class="muted">沒有共筆。</p>
    <?php else: ?>
      <ul class="list compact-list">
        <?php foreach ($notes as $n): ?>
          <li><a href="<?= e(url('admin/notes.php?id=' . (int)$n['id'])) ?>">#<?= (int)$n['id'] ?> <?= e($n['title']) ?></a> <?= admin_note_tag($n['status']) ?>
            <div class="meta"><span><?= e($n['course_name']) ?></span><span><?= e(format_datetime($n['created_at'])) ?></span></div></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>

<?php if ($appeals): ?>
<section class="card">
  <h2>申訴紀錄</h2>
  <ul class="list compact-list">
    <?php foreach ($appeals as $a): ?>
      <li><a href="<?= e(url('admin/appeals.php?status=all&id=' . (int)$a['id'])) ?>">#<?= (int)$a['id'] ?> <?= e(label(APPEAL_TYPE_LABELS, $a['appeal_type'])) ?></a> <?= appeal_status_tag($a['status']) ?>
        <span class="small muted"><?= e(format_datetime($a['created_at'])) ?></span></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php render_footer(); ?>
