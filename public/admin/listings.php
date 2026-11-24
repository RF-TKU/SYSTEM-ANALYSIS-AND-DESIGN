<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/admin.php';

$admin = require_admin();

if (is_post()) {
    $productId = input_int('product_id');
    try {
        if ($productId === null) {
            throw new AdminActionError('找不到這個商品');
        }
        switch (input('action')) {
            case 'takedown':
                admin_tx(fn() => admin_product_takedown_tx($admin, $productId, input('reason')));
                flash('success', '商品 #' . $productId . ' 已違規下架，並已通知賣家。');
                break;
            case 'restore':
                admin_tx(fn() => admin_product_restore_tx($admin, $productId, mb_substr(input('reason'), 0, 200)));
                flash('success', '商品 #' . $productId . ' 已恢復上架，並已通知賣家。');
                break;
            default:
                throw new AdminActionError('未知的操作');
        }
    } catch (AdminActionError $ex) {
        flash('error', $ex->getMessage());
    }
    redirect(admin_return_path('admin/listings.php'));
}

$q = mb_substr(input('q'), 0, 100);
$status = input('status');
$sellerId = input_int('seller_id');
$id = input_int('id');

$where = ['1 = 1'];
$params = [];
if ($q !== '') {
    $where[] = '(p.title LIKE ? OR p.isbn13 LIKE ? OR p.course_name LIKE ? OR u.email LIKE ? OR u.nickname LIKE ?)';
    array_push($params, ...array_fill(0, 5, admin_like($q)));
}
if (isset(PRODUCT_STATUS_LABELS[$status])) {
    $where[] = 'p.status = ?';
    $params[] = $status;
}
if ($sellerId !== null && $sellerId > 0) {
    $where[] = 'p.seller_id = ?';
    $params[] = $sellerId;
}
if ($id !== null && $id > 0) {
    $where[] = 'p.id = ?';
    $params[] = $id;
}
$whereSql = implode(' AND ', $where);

[$page, $perPage, $offset] = pagination(30);
$total = (int)db_value("SELECT COUNT(*) FROM products p JOIN users u ON u.id = p.seller_id WHERE {$whereSql}", $params);
$products = db_all(
    "SELECT p.id, p.title, p.isbn13, p.price, p.status, p.course_name, p.professor, p.created_at, p.seller_id,
            u.nickname AS seller_name, u.status AS seller_status,
            (SELECT COUNT(*) FROM reports r WHERE r.target_type = 'product' AND r.target_id = p.id AND r.status = 'open') AS open_reports,
            (SELECT MIN(r.id) FROM reports r WHERE r.target_type = 'product' AND r.target_id = p.id AND r.status = 'open') AS first_open_report
       FROM products p JOIN users u ON u.id = p.seller_id
      WHERE {$whereSql}
      ORDER BY p.id DESC
      LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);
$returnPath = admin_current_path(['q', 'status', 'seller_id', 'id', 'page']);

admin_header('商品管理');
?>
<section class="page-head">
  <h1>商品管理</h1>
  <span class="muted small">共 <?= $total ?> 筆</span>
</section>

<form method="get" action="<?= e(url('admin/listings.php')) ?>" class="filter-bar card">
  <div class="form-group">
    <label for="q">搜尋書名、ISBN、課程或賣家</label>
    <input type="search" id="q" name="q" value="<?= e($q) ?>">
  </div>
  <div class="form-group">
    <label for="status">狀態</label>
    <select id="status" name="status">
      <option value="">全部</option>
      <?php foreach (PRODUCT_STATUS_LABELS as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($sellerId): ?><input type="hidden" name="seller_id" value="<?= (int)$sellerId ?>"><?php endif; ?>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary">搜尋</button>
    <a class="btn" href="<?= e(url('admin/listings.php')) ?>">清除</a>
  </div>
</form>
<?php if ($sellerId || $id): ?>
  <p class="small">已篩選<?= $sellerId ? '賣家 #' . (int)$sellerId : '' ?><?= $id ? '商品 #' . (int)$id : '' ?>・<a href="<?= e(url('admin/listings.php')) ?>">顯示全部</a></p>
<?php endif; ?>

<?php if (!$products): ?>
  <p class="empty">沒有符合條件的商品。</p>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>書名</th><th>賣家</th><th>售價</th><th>狀態</th><th>管理</th></tr></thead>
      <tbody>
        <?php foreach ($products as $p): ?>
          <tr>
            <td><?= (int)$p['id'] ?></td>
            <td>
              <a href="<?= e(url('listing.php?id=' . (int)$p['id'])) ?>"><strong><?= e($p['title']) ?></strong></a><br>
              <span class="small muted"><?= e($p['isbn13']) ?>・<?= e($p['course_name']) ?> <?= e($p['professor']) ?>・<?= e(format_datetime($p['created_at'])) ?></span>
              <?php if ((int)$p['open_reports'] > 0): ?><br><a href="<?= e(url('admin/report.php?id=' . (int)$p['first_open_report'])) ?>"><?= admin_status_tag('未處理檢舉 ' . (int)$p['open_reports'], 'orange') ?></a><?php endif; ?>
            </td>
            <td><a href="<?= e(url('admin/user.php?id=' . (int)$p['seller_id'])) ?>"><?= e($p['seller_name']) ?></a><?php if ($p['seller_status'] === 'blocked'): ?> <?= admin_user_tag('blocked') ?><?php endif; ?></td>
            <td class="nowrap"><?= e(format_price($p['price'])) ?></td>
            <td><?= admin_product_tag($p['status']) ?></td>
            <td class="admin-action-cell">
              <?php if ($p['status'] !== 'taken_down'): ?>
                <form method="post" action="<?= e(url('admin/listings.php')) ?>" class="inline-action" data-confirm="確定要將此商品違規下架嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="takedown">
                  <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                  <input type="hidden" name="return" value="<?= e($returnPath) ?>">
                  <input type="text" name="reason" maxlength="200" required placeholder="下架原因" aria-label="下架原因">
                  <button type="submit" class="btn btn-sm btn-outline-danger">違規下架</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= e(url('admin/listings.php')) ?>" class="inline-action" data-confirm="確定要恢復上架嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="restore">
                  <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                  <input type="hidden" name="return" value="<?= e($returnPath) ?>">
                  <input type="text" name="reason" maxlength="200" placeholder="說明（選填）" aria-label="恢復說明">
                  <button type="submit" class="btn btn-sm">恢復上架</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($page, $perPage, $total, array_filter(['q' => $q, 'status' => $status, 'seller_id' => $sellerId ? (string)$sellerId : '', 'id' => $id ? (string)$id : ''])) ?>
<?php endif; ?>
<?php render_footer(); ?>
