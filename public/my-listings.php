<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';

$user = require_login();
$rows = db_all(
    'SELECT id, isbn13, title, authors, edition, cover_url, condition_grade, has_notes, price, course_name, professor, status, created_at, updated_at
       FROM products WHERE seller_id = ? ORDER BY updated_at DESC, id DESC',
    [(int)$user['id']]
);
$groups = array_fill_keys(array_keys(PRODUCT_STATUS_LABELS), []);
foreach ($rows as $r) {
    $groups[$r['status']][] = $r;
}
$hints = [
    'available'  => '其他人可以搜尋到並下單。',
    'reserved'   => '已確認訂單、交易進行中，請到「我的訂單」處理。',
    'sold'       => '交易完成。',
    'removed'    => '你自行下架的商品，可以重新上架。',
    'taken_down' => '被管理員判定違規而下架，如有疑問可提出申訴。',
];

render_header('我的上架', ['css' => ['listings.css']]);
?>
<section class="page-head">
  <h1>我的上架</h1>
  <a class="btn btn-primary" href="<?= e(url('sell.php')) ?>">＋ 上架新書</a>
</section>

<?php if (!$rows): ?>
  <p class="empty">你還沒有上架任何書。<a href="<?= e(url('sell.php')) ?>">現在就上架第一本</a></p>
<?php else: ?>
  <nav class="row lst-chips" aria-label="狀態">
    <?php foreach ($groups as $status => $items): ?>
      <?php if ($items): ?><a class="tag" href="#status-<?= e($status) ?>"><?= e(label(PRODUCT_STATUS_LABELS, $status)) ?> <?= count($items) ?></a><?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <?php foreach ($groups as $status => $items): ?>
    <?php if (!$items) { continue; } ?>
    <section class="lst-status-group" id="status-<?= e($status) ?>">
      <h2><?= listing_status_tag($status) ?> <span class="muted small"><?= count($items) ?> 本・<?= e($hints[$status] ?? '') ?></span></h2>
      <ul class="list lst-mine">
        <?php foreach ($items as $r): ?>
          <li class="lst-mine-item">
            <?= cover_img($r['cover_url'], (string)$r['title']) ?>
            <div class="lst-mine-info">
              <a href="<?= e(url('listing.php?id=' . (int)$r['id'])) ?>"><strong><?= e($r['title']) ?></strong></a>
              <div class="meta"><span>ISBN <?= e($r['isbn13']) ?></span><span><?= e($r['edition']) ?></span><span><?= e(label(CONDITION_LABELS, $r['condition_grade'])) ?></span></div>
              <?php if ($r['course_name'] !== '' || $r['professor'] !== ''): ?><div class="meta"><?= e(trim($r['course_name'] . ' ' . $r['professor'])) ?></div><?php endif; ?>
              <div class="row">
                <span class="price"><?= e(format_price($r['price'])) ?></span>
                <span class="muted small">上架 <?= e(format_datetime($r['created_at'])) ?></span>
              </div>
              <div class="actions">
                <a class="btn btn-sm" href="<?= e(url('listing.php?id=' . (int)$r['id'])) ?>">商品頁</a>
                <?php if (in_array($r['status'], LISTING_EDITABLE_STATUSES, true)): ?>
                  <a class="btn btn-sm" href="<?= e(url('listing-edit.php?id=' . (int)$r['id'])) ?>">編輯</a>
                <?php endif; ?>
                <?php if ($r['status'] === 'removed'): ?>
                  <form method="post" action="<?= e(url('listing-edit.php?id=' . (int)$r['id'])) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="relist">
                    <button type="submit" class="btn btn-sm btn-primary">重新上架</button>
                  </form>
                <?php elseif ($r['status'] === 'reserved'): ?>
                  <a class="btn btn-sm" href="<?= e(url('orders.php')) ?>">我的訂單</a>
                <?php elseif ($r['status'] === 'taken_down'): ?>
                  <a class="btn btn-sm" href="<?= e(url('appeal.php?type=takedown&related_id=' . (int)$r['id'])) ?>">提出申訴</a>
                <?php endif; ?>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
<?php render_footer(); ?>
