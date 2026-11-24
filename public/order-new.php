<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/orders.php';
require_once __DIR__ . '/../src/reviews.php';

// 下單：記錄雙方約定的交易方式與付款方式（平台不經手金流）

$user = require_login();
$uid = (int)$user['id'];

$productId = input_int('product_id');
if ($productId === null || $productId <= 0) {
    abort(404);
}
$product = db_one(
    'SELECT p.*, u.nickname AS seller_nickname, u.status AS seller_status
       FROM products p JOIN users u ON u.id = p.seller_id WHERE p.id = ?',
    [$productId]
);
if ($product === null) {
    abort(404);
}

$blocked = order_block_reason($product, $uid);
$existing = $blocked === null ? order_open_for($productId, $uid) : null;
$methods = order_trade_methods($product);
$errors = [];
$form = [
    'trade_method'   => count($methods) === 1 ? $methods[0] : '',
    'payment_method' => '',
    'payment_note'   => '',
    'trade_note'     => '',
    'message'        => '',
];

if (is_post() && $blocked === null && $existing === null) {
    [$form, $errors] = order_validate_input($product, $_POST);
    if (!$errors) {
        try {
            $orderId = order_create($uid, $productId, $form);
            flash('success', '已送出訂單，請等待賣家確認。可在訂單頁留言與賣家約定細節。');
            redirect('order.php?id=' . $orderId);
        } catch (OrderException $e) {
            $errors['_'] = $e->getMessage();
            // 交易中重新檢查後才發現不能下單（例如剛被其他人買走）→ 改顯示原因
            $product = db_one('SELECT p.*, u.nickname AS seller_nickname, u.status AS seller_status FROM products p JOIN users u ON u.id = p.seller_id WHERE p.id = ?', [$productId]) ?? $product;
            $blocked = order_block_reason($product, $uid);
            $existing = $blocked === null ? order_open_for($productId, $uid) : null;
        }
    }
}

if ($blocked !== null || $existing !== null) {
    http_response_code($blocked === '不能購買自己上架的商品' ? 403 : 409);
}

$sellerRating = user_rating_summary((int)$product['seller_id']);
render_header('下單購買', ['css' => ['orders.css'], 'js' => ['orders.js']]);
?>
<section class="page-head">
  <h1>下單購買</h1>
  <a class="btn btn-sm" href="<?= e(url('listing.php?id=' . $productId)) ?>">回商品頁</a>
</section>

<?php if ($blocked !== null): ?>
  <section class="card">
    <div class="alert alert-error" role="alert"><?= e($blocked) ?></div>
    <div class="actions">
      <a class="btn" href="<?= e(url('search.php')) ?>">繼續找書</a>
      <a class="btn" href="<?= e(url('orders.php')) ?>">我的訂單</a>
    </div>
  </section>
<?php elseif ($existing !== null): ?>
  <section class="card">
    <div class="alert alert-warning" role="alert">
      您已經對此商品下單（訂單 #<?= (int)$existing['id'] ?>，<?= e(label(ORDER_STATUS_LABELS, $existing['status'])) ?>），請勿重複下單。
    </div>
    <div class="actions">
      <a class="btn btn-primary" href="<?= e(url('order.php?id=' . (int)$existing['id'])) ?>">查看這筆訂單</a>
    </div>
  </section>
<?php else: ?>
  <section class="card order-product">
    <div class="order-product-inner">
      <?= cover_img($product['cover_url'], $product['title']) ?>
      <div class="info">
        <h2 class="order-product-title"><?= e($product['title']) ?></h2>
        <p class="meta">
          <span>ISBN <?= e($product['isbn13']) ?></span>
          <?php if ($product['edition'] !== ''): ?><span><?= e($product['edition']) ?></span><?php endif; ?>
          <span><?= e(label(CONDITION_LABELS, $product['condition_grade'])) ?></span>
        </p>
        <p class="price"><?= e(format_price($product['price'])) ?></p>
        <p class="small">
          賣家：<a href="<?= e(url('user.php?id=' . (int)$product['seller_id'])) ?>"><?= e($product['seller_nickname']) ?></a>
          <?= stars($sellerRating['avg']) ?>
          <?php if ($sellerRating['count'] > 0): ?><span class="muted">（<?= e(number_format((float)$sellerRating['avg'], 1)) ?>，<?= (int)$sellerRating['count'] ?> 則評價）</span><?php endif; ?>
        </p>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="alert alert-info no-cash-flow" role="note">
      <strong>平台不經手金流：</strong>付款方式只做紀錄，款項由買賣雙方自行交付，平台不代收款項、也不處理退款。請當面確認書況後再付款，避免事先匯款給不認識的人。
    </div>
    <?= error_summary(array_diff_key($errors, ['_' => true])) ?>
    <?php if (isset($errors['_'])): ?><div class="alert alert-error" role="alert"><?= e($errors['_']) ?></div><?php endif; ?>

    <form method="post" action="<?= e(url('order-new.php?product_id=' . $productId)) ?>" class="order-form" data-once>
      <?= csrf_field() ?>

      <fieldset>
        <legend>交易方式</legend>
        <?php foreach ($methods as $m): ?>
          <label class="radio">
            <input type="radio" name="trade_method" value="<?= e($m) ?>" required <?= $form['trade_method'] === $m ? 'checked' : '' ?>>
            <span><?= e(TRADE_METHOD_LABELS[$m]) ?><?php if ($m === 'meetup' && $product['meetup_location'] !== ''): ?>
              <span class="muted small">（賣家建議地點：<?= e($product['meetup_location']) ?>）</span><?php endif; ?></span>
          </label>
        <?php endforeach; ?>
        <?php if (count($methods) === 1): ?><p class="hint">賣家只接受<?= e(TRADE_METHOD_LABELS[$methods[0]]) ?>。</p><?php endif; ?>
        <?= field_error($errors, 'trade_method') ?>
      </fieldset>

      <div class="form-row">
        <div class="form-group">
          <label for="payment_method">付款方式（只做紀錄）</label>
          <select id="payment_method" name="payment_method" required>
            <option value="">請選擇</option>
            <?php foreach (PAYMENT_METHOD_LABELS as $key => $text): ?>
              <option value="<?= e($key) ?>" data-requires="<?= e(ORDER_PAYMENT_REQUIRES_TRADE[$key] ?? '') ?>" <?= $form['payment_method'] === $key ? 'selected' : '' ?>><?= e($text) ?></option>
            <?php endforeach; ?>
          </select>
          <?= field_error($errors, 'payment_method') ?>
        </div>
        <div class="form-group">
          <label for="payment_note">付款備註（選填）</label>
          <input type="text" id="payment_note" name="payment_note" maxlength="<?= ORDER_PAYMENT_NOTE_MAX ?>" value="<?= e($form['payment_note']) ?>" placeholder="例如：面交時付現金、確認書況後轉帳">
          <?= field_error($errors, 'payment_note') ?>
        </div>
      </div>

      <div class="form-group">
        <label for="trade_note">交易備註（選填）</label>
        <textarea id="trade_note" name="trade_note" maxlength="<?= ORDER_TRADE_NOTE_MAX ?>" data-counter rows="3"
          data-placeholder-meetup="希望的面交時間與地點，例如：週三中午 12:10 圖書館一樓大門"
          data-placeholder-shipping="物流方式，例如：7-11 店到店（門市與收件資訊請另行私下提供）"
          placeholder="面交時間地點，或物流方式"><?= e($form['trade_note']) ?></textarea>
        <p class="hint">請勿填寫完整地址、電話、身分證字號等個人資料；寄件資訊請等賣家確認後再私下提供。</p>
        <?= field_error($errors, 'trade_note') ?>
      </div>

      <div class="form-group">
        <label for="message">給賣家的第一則留言（選填）</label>
        <textarea id="message" name="message" maxlength="<?= ORDER_MESSAGE_MAX ?>" data-counter rows="3" placeholder="例如：請問書內筆記多嗎？"><?= e($form['message']) ?></textarea>
        <p class="hint">留言會完整保存在訂單中並顯示時間，可作為交易紀錄。</p>
        <?= field_error($errors, 'message') ?>
      </div>

      <button type="submit" class="btn btn-primary btn-block">送出訂單（<?= e(format_price($product['price'])) ?>）</button>
      <p class="hint center">送出後訂單為「待確認」，賣家確認後才算成立；確認前您可以隨時取消。</p>
    </form>
  </section>
<?php endif; ?>
<?php render_footer(); ?>
