<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';
require_once __DIR__ . '/../src/orders.php';   // order_cancel_open_for_product()

$user = require_login();
$id = input_int('id');
$p = $id ? db_one('SELECT * FROM products WHERE id = ?', [$id]) : null;
if ($p === null) {
    abort(404);
}
if ((int)$p['seller_id'] !== (int)$user['id']) {
    abort(403, '只有賣家本人可以編輯這個商品');
}
$id = (int)$p['id'];
$uid = (int)$user['id'];
$editable = in_array($p['status'], LISTING_EDITABLE_STATUSES, true);
$errors = [];
$form = listing_form_from_product($p);

if (is_post()) {
    $action = input('action', 'save');

    if ($action === 'remove') {
        // 同一個交易：鎖定商品 → 改為 removed → 取消該商品所有 pending／confirmed 訂單並通知買家（orders 模組介面）
        [$n, $cancelled] = db_transaction(function () use ($id, $uid): array {
            $status = db_value('SELECT status FROM products WHERE id = ? AND seller_id = ? FOR UPDATE', [$id, $uid]);
            if ($status !== 'available') {
                return [0, 0];
            }
            db_exec("UPDATE products SET status = 'removed' WHERE id = ? AND seller_id = ? AND status = 'available'", [$id, $uid]);
            return [1, order_cancel_open_for_product($id, '賣家已下架商品', $uid)];
        });
        if ($n) {
            flash('success', '已下架，其他人將看不到這本書。' . ($cancelled > 0 ? "已取消 {$cancelled} 筆待確認的訂單並通知買家。" : ''));
        } else {
            flash('error', '只有「上架中」的商品可以自行下架。');
        }
        redirect('listing.php?id=' . $id);
    }

    if ($action === 'relist') {
        $n = db_exec("UPDATE products SET status = 'available' WHERE id = ? AND seller_id = ? AND status = 'removed'", [$id, $uid]);
        if ($n) {
            $notified = wishlist_notify_matches(db_one('SELECT * FROM products WHERE id = ?', [$id]));
            flash('success', '已重新上架。' . ($notified > 0 ? "已通知 {$notified} 位願望清單相符的同學。" : ''));
        } else {
            flash('error', '只有「已下架」的商品可以重新上架（違規下架請提出申訴）。');
        }
        redirect('listing.php?id=' . $id);
    }

    // 儲存
    if (!$editable) {
        flash('error', '「' . label(PRODUCT_STATUS_LABELS, $p['status']) . '」的商品不能編輯。');
        redirect('listing.php?id=' . $id);
    }
    $form = listing_form_input();
    $form['isbn'] = $p['isbn13'];
    [$errors, $data] = listing_validate($form, 'edit');
    if (!$errors) {
        $bibChanged = listing_norm($p['title']) !== $data['title'] || listing_norm($p['authors']) !== $data['authors'];
        $source = $bibChanged ? 'manual' : $p['data_source'];
        $cover = null;
        if ($form['show_cover']) {
            $cover = $p['cover_url'] ?? (isbn_cached_book((string)$p['isbn13'])['cover_url'] ?? null);
        }
        db_exec(
            "UPDATE products SET title = ?, authors = ?, publisher = ?, edition = ?, cover_url = ?, data_source = ?,
                    course_name = ?, professor = ?, condition_grade = ?, has_notes = ?, price = ?, original_price = ?,
                    description = ?, trade_methods = ?, meetup_location = ?
              WHERE id = ? AND seller_id = ? AND status IN ('available', 'removed')",
            [
                $data['title'], $data['authors'], $data['publisher'], $data['edition'], $cover, $source,
                $data['course_name'], $data['professor'], $data['condition_grade'], $data['has_notes'], $data['price'], $data['original_price'],
                $data['description'] !== '' ? $data['description'] : null, $data['trade_methods'], $data['meetup_location'],
                $id, $uid,
            ]
        );
        flash('success', '已儲存修改。');
        redirect('listing.php?id=' . $id);
    }
}

$cachedBook = isbn_cached_book((string)$p['isbn13']);
$previewCover = $p['cover_url'] ?? ($cachedBook['cover_url'] ?? null);
$suggestion = listing_price_suggestion((string)$p['isbn13'], $form['condition_grade'], parse_price($form['original_price']));

render_header('編輯商品', ['css' => ['listings.css'], 'js' => ['listings.js']]);
?>
<section class="page-head">
  <h1>編輯商品</h1>
  <a class="btn btn-sm" href="<?= e(url('listing.php?id=' . $id)) ?>">回商品頁</a>
</section>
<p>目前狀態：<?= listing_status_tag((string)$p['status']) ?></p>

<?php if (!$editable): ?>
  <div class="alert alert-warning">
    「<?= e(label(PRODUCT_STATUS_LABELS, $p['status'])) ?>」的商品不能編輯。
    <?php if ($p['status'] === 'reserved'): ?>此商品有已確認的訂單，請到<a href="<?= e(url('orders.php')) ?>">我的訂單</a>處理。<?php endif; ?>
    <?php if ($p['status'] === 'taken_down'): ?>此商品已被違規下架，如有疑問可以<a href="<?= e(url('appeal.php?type=takedown&related_id=' . $id)) ?>">提出申訴</a>。<?php endif; ?>
  </div>
<?php else: ?>
  <?= error_summary($errors) ?>
  <form method="post" action="<?= e(url('listing-edit.php?id=' . $id)) ?>" id="listing-form" class="card lst-form" novalidate
        data-mode="edit" data-isbn="<?= e($p['isbn13']) ?>" data-price-api="<?= e(url('api/price.php')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php listing_form_body($form, $errors, 'edit', $previewCover, isbn_source_label($p['data_source']), $suggestion); ?>
    <button type="submit" class="btn btn-primary btn-block">儲存修改</button>
  </form>
<?php endif; ?>

<section class="card">
  <h2>上架狀態</h2>
  <?php if ($p['status'] === 'available'): ?>
    <form method="post" action="<?= e(url('listing-edit.php?id=' . $id)) ?>" data-confirm="確定要下架這本書嗎？">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="remove">
      <p class="muted">暫時不想賣或已在別處賣出，可以先下架，之後再重新上架。</p>
      <button type="submit" class="btn btn-outline-danger">下架</button>
    </form>
  <?php elseif ($p['status'] === 'removed'): ?>
    <form method="post" action="<?= e(url('listing-edit.php?id=' . $id)) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="relist">
      <p class="muted">重新上架後會通知願望清單相符的同學。</p>
      <button type="submit" class="btn btn-primary">重新上架</button>
    </form>
  <?php else: ?>
    <p class="muted">此狀態由訂單或管理員處理，無法自行下架或重新上架。</p>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
