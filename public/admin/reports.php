<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

$status = input('status', 'open');
$reason = input('reason');
$type = input('type');
$userId = input_int('user_id');
$overdue = input('overdue') === '1';

$where = ['1 = 1'];
$params = [];
if (isset(REPORT_STATUS_LABELS[$status])) {
    $where[] = 'r.status = ?';
    $params[] = $status;
} else {
    $status = 'all';
}
if (isset(REPORT_REASON_LABELS[$reason])) {
    $where[] = 'r.reason = ?';
    $params[] = $reason;
}
if (isset(REPORT_TARGET_LABELS[$type])) {
    $where[] = 'r.target_type = ?';
    $params[] = $type;
}
if ($userId !== null && $userId > 0) {
    $where[] = 'r.reported_user_id = ?';
    $params[] = $userId;
}
$overdueIds = overdue_report_ids();
if ($overdue) {
    if ($overdueIds) {
        $where[] = 'r.id IN (' . implode(', ', array_fill(0, count($overdueIds), '?')) . ')';
        array_push($params, ...$overdueIds);
    } else {
        $where[] = '1 = 0';
    }
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value("SELECT COUNT(*) FROM reports r WHERE {$whereSql}", $params);
$reports = db_all(
    "SELECT r.*, a.nickname AS reporter_name, b.nickname AS reported_name
       FROM reports r
       JOIN users a ON a.id = r.reporter_id
       LEFT JOIN users b ON b.id = r.reported_user_id
      WHERE {$whereSql}
      ORDER BY (r.status = 'open') DESC, r.created_at " . ($status === 'open' ? 'ASC' : 'DESC') . ", r.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

admin_header('檢舉管理');
?>
<section class="page-head">
  <h1>檢舉管理</h1>
  <span class="muted small">共 <?= $total ?> 筆・管理員須於 <?= REPORT_SLA_BUSINESS_DAYS ?> 個工作日內審查</span>
</section>

<form method="get" action="<?= e(url('admin/reports.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="status">狀態</label>
    <select id="status" name="status">
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>全部</option>
      <?php foreach (REPORT_STATUS_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-group">
    <label for="reason">理由</label>
    <select id="reason" name="reason">
      <option value="">全部</option>
      <?php foreach (REPORT_REASON_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $reason === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="form-group">
    <label for="type">對象類型</label>
    <select id="type" name="type">
      <option value="">全部</option>
      <?php foreach (REPORT_TARGET_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $type === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($userId): ?><input type="hidden" name="user_id" value="<?= (int)$userId ?>"><?php endif; ?>
  <div class="form-group">
    <label class="checkbox"><input type="checkbox" name="overdue" value="1"<?= $overdue ? ' checked' : '' ?>> 只看逾期未處理（<?= count($overdueIds) ?>）</label>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">篩選</button>
    <a class="btn" href="<?= e(url('admin/reports.php')) ?>">清除</a>
  </div>
</form>
<?php if ($userId): ?>
  <p class="small">只顯示被檢舉人 #<?= (int)$userId ?> 的檢舉・<a href="<?= e(url('admin/user.php?id=' . (int)$userId)) ?>">查看使用者</a>・<a href="<?= e(url('admin/reports.php?status=' . rawurlencode($status))) ?>">取消篩選</a></p>
<?php endif; ?>

<?php if (!$reports): ?>
  <p class="empty">沒有符合條件的檢舉。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>對象</th><th>理由</th><th>被檢舉人</th><th>檢舉人</th><th>時間</th><th>狀態</th></tr></thead>
      <tbody>
        <?php foreach ($reports as $r): ?>
          <tr<?= in_array((int)$r['id'], $overdueIds, true) ? ' class="row-overdue"' : '' ?>>
            <td><a href="<?= e(url('admin/report.php?id=' . (int)$r['id'])) ?>"><strong>#<?= (int)$r['id'] ?></strong></a></td>
            <td><a href="<?= e(url('admin/report.php?id=' . (int)$r['id'])) ?>"><?= e(label(REPORT_TARGET_LABELS, $r['target_type'])) ?> #<?= (int)$r['target_id'] ?></a></td>
            <td><?= e(report_reason_label($r['target_type'], $r['reason'])) ?></td>
            <td><?php if ($r['reported_user_id']): ?><a href="<?= e(url('admin/user.php?id=' . (int)$r['reported_user_id'])) ?>"><?= e($r['reported_name']) ?></a><?php else: ?>—<?php endif; ?></td>
            <td><a href="<?= e(url('admin/user.php?id=' . (int)$r['reporter_id'])) ?>"><?= e($r['reporter_name']) ?></a></td>
            <td class="small nowrap"><?= e(format_datetime($r['created_at'])) ?>
              <?php if ($r['status'] === 'open'): ?><br><span class="muted">期限 <?= e(report_deadline((string)$r['created_at'])->format('m/d H:i')) ?></span><?php endif; ?></td>
            <td><?= report_status_tag($r['status']) ?>
              <?php if (in_array((int)$r['id'], $overdueIds, true)): ?><?= admin_status_tag('逾期', 'red') ?><?php endif; ?>
              <?php if ($r['resolution']): ?><br><span class="small muted"><?= e(report_resolution_label($r['resolution'])) ?></span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['status' => $status, 'reason' => $reason, 'type' => $type, 'user_id' => $userId ? (string)$userId : '', 'overdue' => $overdue ? '1' : ''])) ?>
<?php endif; ?>
<?php render_footer(); ?>
