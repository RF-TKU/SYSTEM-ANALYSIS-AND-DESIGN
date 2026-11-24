<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

$action = input('action');
$targetType = input('target_type');
$adminId = input_int('admin_id');

$where = ['1 = 1'];
$params = [];
if (isset(ADMIN_ACTION_LABELS[$action])) {
    $where[] = 'l.action = ?';
    $params[] = $action;
}
$targetTypes = ['user' => '使用者', 'product' => '商品', 'note' => '共筆', 'review' => '評價', 'report' => '檢舉', 'appeal' => '申訴'];
if (isset($targetTypes[$targetType])) {
    $where[] = 'l.target_type = ?';
    $params[] = $targetType;
}
if ($adminId !== null && $adminId > 0) {
    $where[] = 'l.admin_id = ?';
    $params[] = $adminId;
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(50);
$total = (int)db_value("SELECT COUNT(*) FROM admin_logs l WHERE {$whereSql}", $params);
$logs = db_all(
    "SELECT l.*, u.nickname AS admin_name
       FROM admin_logs l JOIN users u ON u.id = l.admin_id
      WHERE {$whereSql}
      ORDER BY l.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

admin_header('操作紀錄');
?>
<section class="page-head">
  <h1>管理員操作紀錄</h1>
  <span class="muted small">共 <?= $total ?> 筆</span>
</section>

<form method="get" action="<?= e(url('admin/logs.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="action">操作</label>
    <select id="action" name="action">
      <option value="">全部</option>
      <?php foreach (ADMIN_ACTION_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $action === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-group">
    <label for="target_type">對象</label>
    <select id="target_type" name="target_type">
      <option value="">全部</option>
      <?php foreach ($targetTypes as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $targetType === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($adminId): ?><input type="hidden" name="admin_id" value="<?= (int)$adminId ?>"><?php endif; ?>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">篩選</button>
    <a class="btn" href="<?= e(url('admin/logs.php')) ?>">清除</a>
  </div>
</form>

<?php if (!$logs): ?>
  <p class="empty">目前沒有操作紀錄。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>時間</th><th>管理員</th><th>操作</th><th>對象</th><th>內容</th></tr></thead>
      <tbody>
        <?php foreach ($logs as $l):
            $link = admin_target_link((string)$l['target_type'], $l['target_id'] !== null ? (int)$l['target_id'] : null); ?>
          <tr>
            <td class="small nowrap"><?= e(format_datetime($l['created_at'])) ?></td>
            <td><a href="<?= e(url('admin/logs.php?admin_id=' . (int)$l['admin_id'])) ?>"><?= e($l['admin_name']) ?></a></td>
            <td class="nowrap"><?= e(label(ADMIN_ACTION_LABELS, $l['action'])) ?></td>
            <td class="nowrap"><?= e($targetTypes[$l['target_type']] ?? $l['target_type']) ?>
              <?php if ($l['target_id'] !== null): ?><?php if ($link !== ''): ?><a href="<?= e(url($link)) ?>">#<?= (int)$l['target_id'] ?></a><?php else: ?>#<?= (int)$l['target_id'] ?><?php endif; ?><?php endif; ?></td>
            <td class="small"><?= e($l['detail']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['action' => $action, 'target_type' => $targetType, 'admin_id' => $adminId ? (string)$adminId : ''])) ?>
<?php endif; ?>
<?php render_footer(); ?>
