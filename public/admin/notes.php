<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

if (is_post()) {
    $noteId = input_int('note_id');
    try {
        if ($noteId === null) {
            throw new AdminActionError('找不到這份共筆');
        }
        switch (input('action')) {
            case 'takedown':
                admin_tx(fn() => admin_note_takedown_tx($admin, $noteId, input('reason')));
                flash('success', '共筆 #' . $noteId . ' 已違規下架，並已通知作者。');
                break;
            case 'restore':
                admin_tx(fn() => admin_note_restore_tx($admin, $noteId, mb_substr(input('reason'), 0, 200)));
                flash('success', '共筆 #' . $noteId . ' 已恢復公開，並已通知作者。');
                break;
            default:
                throw new AdminActionError('未知的操作');
        }
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect(admin_return_path('admin/notes.php'));
}

$q = mb_substr(input('q'), 0, 100);
$status = input('status');
$userId = input_int('user_id');
$id = input_int('id');

$where = ['1 = 1'];
$params = [];
if ($q !== '') {
    $where[] = '(n.title LIKE ? OR n.course_name LIKE ? OR n.professor LIKE ? OR u.email LIKE ? OR u.nickname LIKE ?)';
    array_push($params, ...array_fill(0, 5, admin_like($q)));
}
if (isset(NOTE_STATUS_LABELS[$status])) {
    $where[] = 'n.status = ?';
    $params[] = $status;
}
if ($userId !== null && $userId > 0) {
    $where[] = 'n.user_id = ?';
    $params[] = $userId;
}
if ($id !== null && $id > 0) {
    $where[] = 'n.id = ?';
    $params[] = $id;
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value("SELECT COUNT(*) FROM notes n JOIN users u ON u.id = n.user_id WHERE {$whereSql}", $params);
$notes = db_all(
    "SELECT n.id, n.title, n.course_name, n.professor, n.external_url, n.status, n.created_at, n.updated_at, n.user_id,
            u.nickname AS author_name, u.status AS author_status,
            (SELECT COUNT(*) FROM reports r WHERE r.target_type = 'note' AND r.target_id = n.id AND r.status = 'open') AS open_reports,
            (SELECT MIN(r.id) FROM reports r WHERE r.target_type = 'note' AND r.target_id = n.id AND r.status = 'open') AS first_open_report
       FROM notes n JOIN users u ON u.id = n.user_id
      WHERE {$whereSql}
      ORDER BY (n.status = 'hidden') DESC, n.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);
$returnPath = admin_current_path(['q', 'status', 'user_id', 'id', 'page']);

admin_header('共筆管理');
?>
<section class="page-head">
  <h1>共筆管理</h1>
  <span class="muted small">共 <?= $total ?> 筆・被檢舉的共筆會自動改為「檢舉審查中」</span>
</section>

<form method="get" action="<?= e(url('admin/notes.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="q">搜尋標題、課程、教授或作者</label>
    <input type="search" id="q" name="q" value="<?= e($q) ?>">
  </div>
  <div class="form-group">
    <label for="status">狀態</label>
    <select id="status" name="status">
      <option value="">全部</option>
      <?php foreach (NOTE_STATUS_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($v) ?><?= $k === 'hidden' ? '（待審）' : '' ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($userId): ?><input type="hidden" name="user_id" value="<?= (int)$userId ?>"><?php endif; ?>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">搜尋</button>
    <a class="btn" href="<?= e(url('admin/notes.php?status=hidden')) ?>">只看待審</a>
    <a class="btn" href="<?= e(url('admin/notes.php')) ?>">清除</a>
  </div>
</form>

<?php if (!$notes): ?>
  <p class="empty">沒有符合條件的共筆。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>標題</th><th>作者</th><th>狀態</th><th>管理</th></tr></thead>
      <tbody>
        <?php foreach ($notes as $n): ?>
          <tr>
            <td><?= (int)$n['id'] ?></td>
            <td>
              <strong><?= e($n['title']) ?></strong><br>
              <span class="small muted"><?= e($n['course_name']) ?> <?= e($n['professor']) ?>・<?= e(format_datetime($n['created_at'])) ?></span><br>
              <span class="small break"><?php if (is_valid_http_url((string)$n['external_url'])): ?><a href="<?= e($n['external_url']) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= e(str_limit($n['external_url'], 60)) ?></a><?php else: ?><?= e(str_limit($n['external_url'], 60)) ?><?php endif; ?></span>
              <?php if ((int)$n['open_reports'] > 0): ?><br><a href="<?= e(url('admin/report.php?id=' . (int)$n['first_open_report'])) ?>"><?= admin_status_tag('未處理檢舉 ' . (int)$n['open_reports'], 'orange') ?></a><?php endif; ?>
            </td>
            <td><a href="<?= e(url('admin/user.php?id=' . (int)$n['user_id'])) ?>"><?= e($n['author_name']) ?></a><?php if ($n['author_status'] === 'blocked'): ?> <?= admin_user_tag('blocked') ?><?php endif; ?></td>
            <td><?= admin_note_tag($n['status']) ?></td>
            <td class="admin-action-cell">
              <?php if (in_array($n['status'], ['hidden', 'taken_down'], true)): ?>
                <form method="post" action="<?= e(url('admin/notes.php')) ?>" class="inline-action" data-confirm="確定要恢復公開這份共筆嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="restore">
                  <input type="hidden" name="note_id" value="<?= (int)$n['id'] ?>">
                  <input type="hidden" name="return" value="<?= e($returnPath) ?>">
                  <input type="text" name="reason" maxlength="200" placeholder="說明（選填）" aria-label="恢復說明">
                  <button type="submit" class="btn btn-sm">恢復公開</button>
                </form>
              <?php endif; ?>
              <?php if (in_array($n['status'], ['active', 'hidden'], true)): ?>
                <form method="post" action="<?= e(url('admin/notes.php')) ?>" class="inline-action" data-confirm="確定要將此共筆違規下架嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="takedown">
                  <input type="hidden" name="note_id" value="<?= (int)$n['id'] ?>">
                  <input type="hidden" name="return" value="<?= e($returnPath) ?>">
                  <input type="text" name="reason" maxlength="200" required placeholder="下架原因" aria-label="下架原因">
                  <button type="submit" class="btn btn-sm btn-outline-danger">違規下架</button>
                </form>
              <?php endif; ?>
              <?php if ($n['status'] === 'removed'): ?><span class="small muted">作者已刪除</span><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['q' => $q, 'status' => $status, 'user_id' => $userId ? (string)$userId : '', 'id' => $id ? (string)$id : ''])) ?>
<?php endif; ?>
<?php render_footer(); ?>
