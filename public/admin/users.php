<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

$q = mb_substr(input('q'), 0, 100);
$status = input('status');
$role = input('role');
$flag = input('flag') === '1';
$sort = input('sort');

$where = ['1 = 1'];
$params = [];
if ($q !== '') {
    $where[] = '(u.email LIKE ? OR u.nickname LIKE ?)';
    $params[] = admin_like($q);
    $params[] = admin_like($q);
}
if (in_array($status, ['active', 'blocked'], true)) {
    $where[] = 'u.status = ?';
    $params[] = $status;
}
if (in_array($role, ['user', 'admin'], true)) {
    $where[] = 'u.role = ?';
    $params[] = $role;
}
if ($flag) {
    // 待審查使用者：成立＋未處理檢舉累計達門檻、且未封鎖
    $where[] = "u.status = 'active' AND u.id IN (SELECT reported_user_id FROM reports WHERE status IN ('open', 'resolved') AND reported_user_id IS NOT NULL GROUP BY reported_user_id HAVING COUNT(*) >= ?)";
    $params[] = REPORT_REVIEW_THRESHOLD;
}
$orderBy = match ($sort) {                // 排序用白名單
    'reports' => 'report_total DESC, u.id DESC',
    'oldest'  => 'u.id ASC',
    default   => 'u.id DESC',
};
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value("SELECT COUNT(*) FROM users u WHERE {$whereSql}", $params);
$users = db_all(
    "SELECT u.id, u.email, u.nickname, u.school, u.department, u.role, u.status, u.email_verified_at, u.blocked_at, u.created_at,
            (SELECT COUNT(*) FROM reports r WHERE r.reported_user_id = u.id) AS report_total,
            (SELECT COUNT(*) FROM reports r WHERE r.reported_user_id = u.id AND r.status = 'open') AS report_open,
            (SELECT COUNT(*) FROM reports r WHERE r.reported_user_id = u.id AND r.status = 'resolved') AS report_resolved
       FROM users u
      WHERE {$whereSql}
      ORDER BY {$orderBy}
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

admin_header('使用者管理');
?>
<section class="page-head">
  <h1>使用者管理</h1>
  <span class="muted small">共 <?= $total ?> 人</span>
</section>

<form method="get" action="<?= e(url('admin/users.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="q">搜尋信箱或暱稱</label>
    <input type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="例如 s123@ 或 暱稱">
  </div>
  <div class="form-group">
    <label for="status">狀態</label>
    <select id="status" name="status">
      <option value="">全部</option>
      <?php foreach (USER_STATUS_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-group">
    <label for="role">身分</label>
    <select id="role" name="role">
      <option value="">全部</option>
      <option value="user"<?= $role === 'user' ? ' selected' : '' ?>>一般會員</option>
      <option value="admin"<?= $role === 'admin' ? ' selected' : '' ?>>管理員</option>
    </select>
  </div>
  <div class="form-group">
    <label for="sort">排序</label>
    <select id="sort" name="sort">
      <option value="">最新註冊</option>
      <option value="reports"<?= $sort === 'reports' ? ' selected' : '' ?>>被檢舉數</option>
      <option value="oldest"<?= $sort === 'oldest' ? ' selected' : '' ?>>最早註冊</option>
    </select>
  </div>
  <div class="form-group">
    <label class="checkbox"><input type="checkbox" name="flag" value="1"<?= $flag ? ' checked' : '' ?>> 只看待審查使用者（累計 ≥ <?= REPORT_REVIEW_THRESHOLD ?>）</label>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">搜尋</button>
    <a class="btn" href="<?= e(url('admin/users.php')) ?>">清除</a>
  </div>
</form>

<?php if (!$users): ?>
  <p class="empty">沒有符合條件的使用者。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>#</th><th>暱稱／信箱</th><th>學校</th><th>身分</th><th>狀態</th><th>被檢舉</th><th>註冊時間</th></tr>
      </thead>
      <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td><?= (int)$u['id'] ?></td>
            <td>
              <a href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>"><strong><?= e($u['nickname']) ?></strong></a><br>
              <span class="small muted"><?= e($u['email']) ?></span>
              <?php if ($u['email_verified_at'] === null): ?><?= admin_status_tag('未驗證信箱', 'gray') ?><?php endif; ?>
            </td>
            <td class="small"><?= e($u['school']) ?><br><span class="muted"><?= e($u['department']) ?></span></td>
            <td><?= $u['role'] === 'admin' ? admin_status_tag('管理員', 'orange') : '會員' ?></td>
            <td><?= admin_user_tag($u['status']) ?></td>
            <td class="nowrap">
              <a href="<?= e(url('admin/reports.php?status=all&user_id=' . (int)$u['id'])) ?>"><?= (int)$u['report_total'] ?> 件</a>
              <?php if ((int)$u['report_open'] > 0): ?><br><span class="small muted">未處理 <?= (int)$u['report_open'] ?></span><?php endif; ?>
              <?php if ((int)$u['report_resolved'] > 0): ?><br><span class="small muted">成立 <?= (int)$u['report_resolved'] ?></span><?php endif; ?>
            </td>
            <td class="small"><?= e(format_datetime($u['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['q' => $q, 'status' => $status, 'role' => $role, 'flag' => $flag ? '1' : '', 'sort' => $sort])) ?>
<?php endif; ?>
<?php render_footer(); ?>
