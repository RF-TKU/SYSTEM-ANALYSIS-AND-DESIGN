<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';
require_once __DIR__ . '/../src/reviews.php';   // user_rating_summary()（orders 模組）

$viewer = current_user();
$id = input_int('id');
$p = $id ? listing_find($id) : null;
if ($p === null || !listing_can_view($p, $viewer)) {
    abort(404);
}

$isOwner = $viewer !== null && (int)$viewer['id'] === (int)$p['seller_id'];
$isAdmin = $viewer !== null && $viewer['role'] === 'admin';
$status = (string)$p['status'];
$rating = user_rating_summary((int)$p['seller_id']);   // 不含被隱藏的評價
$others = listing_other_sellers((string)$p['isbn13'], (int)$p['id']);
$isbn10 = isbn13_to_10((string)$p['isbn13']);
$inWishlist = $viewer && !$isOwner
    ? (bool)db_value('SELECT 1 FROM wishlists WHERE user_id = ? AND isbn13 = ? LIMIT 1', [(int)$viewer['id'], $p['isbn13']])
    : false;
$selfUrl = 'listing.php?id=' . (int)$p['id'];

render_header((string)$p['title'], ['css' => ['listings.css'], 'js' => ['listings.js']]);
?>
<?php if (!$isOwner && $isAdmin && ($status === 'removed' || $status === 'taken_down' || $p['seller_status'] !== 'active')): ?>
  <div class="alert alert-info">管理員檢視：此商品目前一般使用者看不到（<?= e(label(PRODUCT_STATUS_LABELS, $status)) ?><?= $p['seller_status'] !== 'active' ? '，賣家已被封鎖' : '' ?>）。</div>
<?php endif; ?>
<?php if ($isOwner && $status === 'taken_down'): ?>
  <div class="alert alert-error">此商品已被管理員違規下架，其他人看不到。如有疑問可以<a href="<?= e(url('appeal.php?type=takedown&related_id=' . (int)$p['id'])) ?>">提出申訴</a>。</div>
<?php elseif ($isOwner && $status === 'removed'): ?>
  <div class="alert alert-warning">此商品已下架，其他人看不到。需要時可以重新上架。</div>
<?php elseif ($status === 'reserved'): ?>
  <div class="alert alert-info">此商品交易中（賣家已確認一筆訂單）。</div>
<?php elseif ($status === 'sold'): ?>
  <div class="alert alert-info">此商品已售出。</div>
<?php endif; ?>

<article class="card lst-detail">
  <div class="lst-detail-main">
    <div class="lst-detail-cover"><?= cover_img($p['cover_url'], (string)$p['title'], 'cover-lg') ?></div>
    <div class="lst-detail-info">
      <div class="row">
        <?= listing_status_tag($status) ?>
        <span class="tag">書目來源：<?= e(isbn_source_label($p['data_source'])) ?></span>
      </div>
      <h1 class="lst-title"><?= e($p['title']) ?></h1>
      <?php if ($p['authors'] !== '' || $p['publisher'] !== ''): ?>
        <p class="meta"><?php if ($p['authors'] !== ''): ?><span><?= e($p['authors']) ?></span><?php endif; ?><?php if ($p['publisher'] !== ''): ?><span><?= e($p['publisher']) ?></span><?php endif; ?></p>
      <?php endif; ?>
      <p class="lst-price-lg price"><?= e(format_price($p['price'])) ?>
        <?php if ($p['original_price'] !== null): ?><span class="muted small lst-orig">原價 <?= e(format_price($p['original_price'])) ?></span><?php endif; ?>
      </p>
      <?php if ($p['suggested_low'] !== null && $p['suggested_high'] !== null): ?>
        <p class="small muted">上架時系統建議區間：<?= e(format_price($p['suggested_low'])) ?> – <?= e(format_price($p['suggested_high'])) ?>（<?= $p['suggested_method'] === 'history' ? '依歷史成交估算' : '規則估算' ?>）</p>
      <?php endif; ?>

      <div class="actions">
        <?php if (!$isOwner && $status === 'available'): ?>
          <?php if ($viewer): ?>
            <a class="btn btn-primary" href="<?= e(url('order-new.php?product_id=' . (int)$p['id'])) ?>">我要購買</a>
          <?php else: ?>
            <a class="btn btn-primary" href="<?= e(url('login.php?next=' . rawurlencode($selfUrl))) ?>">登入後購買</a>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($viewer && !$isOwner): ?>
          <?php if ($inWishlist): ?>
            <a class="btn" href="<?= e(url('wishlist.php')) ?>">已在願望清單</a>
          <?php else: ?>
            <form method="post" action="<?= e(url('wishlist.php')) ?>" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="add">
              <input type="hidden" name="isbn" value="<?= e($p['isbn13']) ?>">
              <input type="hidden" name="title_hint" value="<?= e(str_limit((string)$p['title'], 250)) ?>">
              <button type="submit" class="btn">加入願望清單</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($isOwner): ?>
          <?php if (in_array($status, LISTING_EDITABLE_STATUSES, true)): ?>
            <a class="btn" href="<?= e(url('listing-edit.php?id=' . (int)$p['id'])) ?>">編輯</a>
          <?php endif; ?>
          <?php if ($status === 'available'): ?>
            <form method="post" action="<?= e(url('listing-edit.php?id=' . (int)$p['id'])) ?>" class="inline-form" data-confirm="確定要下架這本書嗎？下架後其他人就看不到了。">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="remove">
              <button type="submit" class="btn btn-outline-danger">下架</button>
            </form>
          <?php elseif ($status === 'removed'): ?>
            <form method="post" action="<?= e(url('listing-edit.php?id=' . (int)$p['id'])) ?>" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="relist">
              <button type="submit" class="btn btn-primary">重新上架</button>
            </form>
          <?php elseif ($status === 'reserved'): ?>
            <a class="btn" href="<?= e(url('orders.php')) ?>">到我的訂單處理</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <dl class="details lst-details">
    <dt>ISBN-13</dt><dd><?= e($p['isbn13']) ?></dd>
    <?php if ($isbn10 !== null): ?><dt>ISBN-10</dt><dd><?= e($isbn10) ?></dd><?php endif; ?>
    <dt>版次</dt><dd><?= e($p['edition']) ?></dd>
    <dt>書目來源</dt><dd><?= e(isbn_source_label($p['data_source'])) ?><?= $p['data_source'] !== 'manual' ? '<span class="muted small">（自動帶入，賣家已確認版次）</span>' : '' ?></dd>
    <?php if ($p['publisher'] !== ''): ?><dt>出版社</dt><dd><?= e($p['publisher']) ?></dd><?php endif; ?>
    <dt>課程</dt><dd><?= $p['course_name'] !== '' ? e($p['course_name']) : '<span class="muted">未填寫</span>' ?></dd>
    <dt>授課教授</dt><dd><?= $p['professor'] !== '' ? e($p['professor']) : '<span class="muted">未填寫</span>' ?></dd>
    <?php if ($p['school'] !== ''): ?><dt>學校</dt><dd><?= e($p['school']) ?></dd><?php endif; ?>
    <dt>書況</dt><dd><?= e(label(CONDITION_LABELS, $p['condition_grade'])) ?></dd>
    <dt>筆記劃記</dt><dd><?= (int)$p['has_notes'] === 1 ? '有筆記或劃記' : '無' ?></dd>
    <dt>交易方式</dt><dd><?= e(implode('、', listing_trade_labels($p['trade_methods']))) ?></dd>
    <?php if ($p['meetup_location'] !== ''): ?><dt>建議面交地點</dt><dd><?= e($p['meetup_location']) ?></dd><?php endif; ?>
    <dt>狀態</dt><dd><?= e(label(PRODUCT_STATUS_LABELS, $status)) ?></dd>
    <dt>上架時間</dt><dd><?= e(format_datetime($p['created_at'])) ?></dd>
  </dl>

  <?php if (trim((string)$p['description']) !== ''): ?>
    <h2 class="lst-subhead">說明</h2>
    <div class="lst-description"><?= nl2br(e($p['description'])) ?></div>
  <?php endif; ?>

  <p class="small muted lst-report">
    書目資料由 <?= e(isbn_source_label($p['data_source'])) ?> 提供，可能與實體書有出入，交易前請與賣家確認版次。
    <?php if (!$isOwner): ?>
      發現盜版影印書或不實資訊？<a href="<?= e(url('report.php?type=product&id=' . (int)$p['id'])) ?>">檢舉這個商品</a>
    <?php endif; ?>
  </p>
</article>

<section class="card lst-seller">
  <h2>賣家</h2>
  <p>
    <a href="<?= e(url('user.php?id=' . (int)$p['seller_id'])) ?>"><strong><?= e($p['seller_nickname']) ?></strong></a>
    <span class="muted small"><?= e(trim($p['seller_school'] . ' ' . $p['seller_department'])) ?></span>
  </p>
  <p><?= stars($rating['avg']) ?> <?php if ($rating['count'] > 0): ?><span class="small"><?= e(number_format((float)$rating['avg'], 1)) ?> 分（<?= (int)$rating['count'] ?> 則評價）</span><?php endif; ?></p>
  <?php if ($viewer && !$isOwner): ?>
    <p class="small"><a href="<?= e(url('report.php?type=user&id=' . (int)$p['seller_id'])) ?>">檢舉賣家</a></p>
  <?php endif; ?>
</section>

<section class="card lst-others">
  <div class="page-head">
    <h2>同一 ISBN 的其他賣家</h2>
    <?php if ($viewer && !$isOwner): ?><a class="btn btn-sm" href="<?= e(url('sell.php?isbn=' . $p['isbn13'])) ?>">我也有這本，我要賣</a><?php endif; ?>
  </div>
  <?php if (!$others): ?>
    <p class="muted">目前沒有其他賣家上架同一 ISBN 的書。</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>賣家</th><th>書況</th><th>版次</th><th>筆記</th><th>價格</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($others as $o): ?>
            <tr>
              <td><?= e($o['seller_nickname']) ?></td>
              <td><?= e(label(CONDITION_LABELS, $o['condition_grade'])) ?></td>
              <td><?= e($o['edition']) ?></td>
              <td><?= (int)$o['has_notes'] === 1 ? '有' : '無' ?></td>
              <td class="price"><?= e(format_price($o['price'])) ?></td>
              <td><a href="<?= e(url('listing.php?id=' . (int)$o['id'])) ?>">查看</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="small"><a href="<?= e(url('search.php?q=' . $p['isbn13'] . '&sort=price_asc')) ?>">比較此 ISBN 的所有賣家與價格</a></p>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
