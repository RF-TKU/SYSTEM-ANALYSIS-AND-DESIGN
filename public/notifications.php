<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$user = require_login();
$uid = (int)$user['id'];

if (is_post()) {
    if (input('action') === 'read_all') {
        db_exec('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$uid]);
        flash('success', '已全部標示為已讀');
        redirect('notifications.php');
    }
    if (input('action') === 'open' && ($id = input_int('id'))) {
        $n = db_one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$id, $uid]);
        if ($n) {
            db_exec('UPDATE notifications SET is_read = 1 WHERE id = ?', [$id]);
            redirect($n['link'] ?: 'notifications.php');
        }
    }
    redirect('notifications.php');
}

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$uid]);
$items = db_all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ? OFFSET ?', [$uid, $perPage, $offset]);

render_header('通知');
?>
<section class="page-head">
  <h1>站內通知</h1>
  <form method="post" action="<?= e(url('notifications.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="read_all">
    <button type="submit" class="btn btn-secondary btn-sm">全部標為已讀</button>
  </form>
</section>
<?php if (!$items): ?>
  <p class="empty">目前沒有通知。</p>
<?php else: ?>
  <ul class="list notification-list">
    <?php foreach ($items as $n): ?>
      <li class="<?= $n['is_read'] ? '' : 'unread' ?>">
        <form method="post" action="<?= e(url('notifications.php')) ?>" class="notification-item">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="open">
          <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
          <button type="submit" class="link-button notification-button">
            <?php if (!$n['is_read']): ?><span class="badge">新</span><?php endif; ?>
            <?= e($n['message']) ?>
          </button>
          <time class="muted small"><?= e(format_datetime($n['created_at'])) ?></time>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
  <?= pagination_links($page, $perPage, $total) ?>
<?php endif; ?>
<?php render_footer(); ?>
