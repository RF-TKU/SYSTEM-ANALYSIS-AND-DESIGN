<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();
$stats = admin_dashboard_stats();
$overdueIds = overdue_report_ids();
$openReports = db_all(
    "SELECT r.id, r.target_type, r.target_id, r.reason, r.created_at, u.nickname AS reported_name, r.reported_user_id
       FROM reports r LEFT JOIN users u ON u.id = r.reported_user_id
      WHERE r.status = 'open'
      ORDER BY r.created_at ASC, r.id ASC
      LIMIT 10"
);
$flagged = admin_flagged_users(10);

$cards = [
    ['未處理檢舉', $stats['open_reports'], 'admin/reports.php?status=open', $stats['open_reports'] > 0 ? 'warn' : ''],
    ['逾 2 個工作日未處理', $stats['overdue_reports'], 'admin/reports.php?status=open&overdue=1', $stats['overdue_reports'] > 0 ? 'danger' : ''],
    ['待處理申訴', $stats['pending_appeals'], 'admin/appeals.php?status=pending', $stats['pending_appeals'] > 0 ? 'warn' : ''],
    ['待審共筆（檢舉隱藏中）', $stats['hidden_notes'], 'admin/notes.php?status=hidden', $stats['hidden_notes'] > 0 ? 'warn' : ''],
    ['待審查使用者（檢舉累計 ≥ ' . REPORT_REVIEW_THRESHOLD . '）', $stats['flagged_users'], 'admin/users.php?flag=1', $stats['flagged_users'] > 0 ? 'danger' : ''],
    ['評價異常', $stats['review_anomalies'], 'admin/reviews.php', $stats['review_anomalies'] > 0 ? 'warn' : ''],
    ['封鎖中的使用者', $stats['blocked_users'], 'admin/users.php?status=blocked', ''],
    ['違規下架商品', $stats['taken_down'], 'admin/listings.php?status=taken_down', ''],
];

admin_header('儀表板');
?>
<section class="page-head">
  <h1>管理後台</h1>
  <span class="muted small">管理員：<?= e($admin['nickname']) ?></span>
</section>

<div class="stat-grid">
  <?php foreach ($cards as [$label, $num, $href, $tone]): ?>
    <a class="stat-card<?= $tone ? ' stat-' . e($tone) : '' ?>" href="<?= e(url($href)) ?>">
      <span class="stat-num"><?= (int)$num ?></span>
      <span class="stat-label"><?= e($label) ?></span>
    </a>
  <?php endforeach; ?>
</div>

<div class="grid grid-2">
  <section class="card">
    <div class="row"><h2>最早的未處理檢舉</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/reports.php?status=open')) ?>">全部</a></div>
    <?php if (!$openReports): ?>
      <p class="muted">目前沒有未處理的檢舉。</p>
    <?php else: ?>
      <ul class="list compact-list">
        <?php foreach ($openReports as $r): ?>
          <li>
            <a href="<?= e(url('admin/report.php?id=' . (int)$r['id'])) ?>">#<?= (int)$r['id'] ?> <?= e(label(REPORT_TARGET_LABELS, $r['target_type'])) ?> #<?= (int)$r['target_id'] ?>・<?= e(report_reason_label($r['target_type'], $r['reason'])) ?></a>
            <?php if (in_array((int)$r['id'], $overdueIds, true)): ?><?= admin_status_tag('逾期', 'red') ?><?php endif; ?>
            <div class="meta"><span>被檢舉人：<?= e($r['reported_name'] ?? '—') ?></span><span><?= e(format_datetime($r['created_at'])) ?></span><span>期限 <?= e(report_deadline((string)$r['created_at'])->format('Y/m/d H:i')) ?></span></div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="row"><h2>待審查使用者</h2><span class="spacer"></span><a class="small" href="<?= e(url('admin/users.php?flag=1')) ?>">全部</a></div>
    <p class="hint">成立的檢舉＋未處理檢舉累計達 <?= REPORT_REVIEW_THRESHOLD ?> 件（未封鎖者）。</p>
    <?php if (!$flagged): ?>
      <p class="muted">目前沒有達到門檻的使用者。</p>
    <?php else: ?>
      <ul class="list compact-list">
        <?php foreach ($flagged as $f): ?>
          <li>
            <a href="<?= e(url('admin/user.php?id=' . (int)$f['id'])) ?>"><?= e($f['nickname']) ?></a>
            <span class="muted small"><?= e($f['email']) ?></span>
            <div class="meta"><span>累計 <?= (int)$f['report_count'] ?> 件</span><span>成立 <?= (int)$f['resolved_count'] ?></span><span>未處理 <?= (int)$f['open_count'] ?></span></div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
<?php render_footer(); ?>
