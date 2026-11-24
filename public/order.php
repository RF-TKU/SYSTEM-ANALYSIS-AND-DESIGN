<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/orders.php';
require_once __DIR__ . '/../src/reviews.php';

// 訂單詳情：狀態與時間軸、交易／付款方式、留言串、狀態操作、雙向評價
// 只有買家、賣家、管理員（唯讀）可以看

$user = require_login();
$uid = (int)$user['id'];

$id = input_int('id');
if ($id === null || $id <= 0) {
    abort(404);
}
$order = order_find($id);
if ($order === null) {
    abort(404);
}
$role = order_role($order, $uid);              // 'buyer' | 'seller' | null
$readOnly = $role === null;
if ($readOnly && $user['role'] !== 'admin') {
    abort(403);
}

$errors = [];
$messageDraft = '';

if (is_post()) {
    if ($readOnly) {
        abort(403, '管理員只能檢視訂單，不能代替買賣雙方操作');
    }
    $action = input('action');
    $anchor = '';
    try {
        switch ($action) {
            case 'message':
                $messageDraft = input('body');
                if ($p = length_problem($messageDraft, '留言', 1, ORDER_MESSAGE_MAX)) {
                    $errors['body'] = $p;
                    break;
                }
                order_add_message($order, $uid, $messageDraft);
                flash('success', '已送出留言');
                $anchor = '#messages';
                break;
            case 'confirm':
                $auto = order_confirm($id, $uid);
                flash('success', '已確認訂單，商品已改為「交易中」' . ($auto > 0 ? "，另有 {$auto} 筆其他買家的待確認訂單已自動取消" : '') . '。請依約定完成交易。');
                break;
            case 'cancel':
                order_cancel($id, $uid, input('reason'));
                flash('success', $order['status'] === 'pending' && $role === 'seller' ? '已婉拒這筆訂單' : '已取消這筆訂單');
                $anchor = '#reviews';
                break;
            case 'complete':
                order_complete($id, $uid);
                flash('success', '交易已完成！歡迎給對方評價。');
                $anchor = '#reviews';
                break;
            default:
                flash('error', '不支援的操作');
        }
    } catch (OrderException $e) {
        flash('error', $e->getMessage());
    }
    if (!$errors) {
        redirect('order.php?id=' . $id . $anchor);
    }
}

$messages = order_messages($id);
$reviews = reviews_for_order($id);
$canReview = !$readOnly && review_block_reason($order, $uid) === null;
$reviewDraft = ['rating' => '', 'comment' => ''];
if (isset($_SESSION['_review_draft']) && (int)($_SESSION['_review_draft']['order_id'] ?? 0) === $id) {
    $reviewDraft = array_merge($reviewDraft, $_SESSION['_review_draft']);
    unset($_SESSION['_review_draft']);
}

$isBuyer = $role === 'buyer';
$status = $order['status'];
$actionUrl = url('order.php?id=' . $id);

render_header('訂單 #' . $id, ['css' => ['orders.css'], 'js' => ['orders.js']]);
?>
<section class="page-head">
  <h1>訂單 #<?= $id ?> <?= order_status_tag($status) ?></h1>
  <div class="row">
    <a class="btn btn-sm" href="<?= e(url('orders.php' . ($role === 'seller' ? '?tab=sell' : ''))) ?>">回我的訂單</a>
    <?php if (!$readOnly): ?>
      <a class="btn btn-sm btn-outline-danger" href="<?= e(url('report.php?type=order&id=' . $id)) ?>">檢舉（放鳥／交易糾紛）</a>
    <?php endif; ?>
  </div>
</section>

<?php if ($readOnly): ?>
  <div class="alert alert-info" role="status">管理員唯讀檢視：您不是這筆訂單的當事人，無法進行任何操作。</div>
<?php endif; ?>

<div class="order-layout">
  <div class="order-main">
    <section class="card order-product">
      <div class="order-product-inner">
        <?= cover_img($order['product_cover_url'], $order['product_title']) ?>
        <div class="info">
          <h2 class="order-product-title"><a href="<?= e(url('listing.php?id=' . (int)$order['product_id'])) ?>"><?= e($order['product_title']) ?></a></h2>
          <p class="meta">
            <span>ISBN <?= e($order['product_isbn13']) ?></span>
            <?php if ($order['product_edition'] !== ''): ?><span><?= e($order['product_edition']) ?></span><?php endif; ?>
            <span><?= e(label(CONDITION_LABELS, $order['product_condition'])) ?></span>
          </p>
          <p><span class="price"><?= e(format_price($order['price'])) ?></span> <span class="muted small">（下單時售價）</span></p>
        </div>
      </div>
      <dl class="details">
        <dt>賣家</dt>
        <dd><a href="<?= e(url('user.php?id=' . (int)$order['seller_id'])) ?>"><?= e($order['seller_nickname']) ?></a><?= $role === 'seller' ? ' <span class="tag">我</span>' : '' ?></dd>
        <dt>買家</dt>
        <dd><a href="<?= e(url('user.php?id=' . (int)$order['buyer_id'])) ?>"><?= e($order['buyer_nickname']) ?></a><?= $role === 'buyer' ? ' <span class="tag">我</span>' : '' ?></dd>
        <dt>交易方式</dt>
        <dd><?= e(label(TRADE_METHOD_LABELS, $order['trade_method'])) ?></dd>
        <dt>付款方式</dt>
        <dd>
          <?= e(label(PAYMENT_METHOD_LABELS, $order['payment_method'])) ?>
          <?php if ($order['payment_note'] !== ''): ?><br><span class="small"><?= e($order['payment_note']) ?></span><?php endif; ?>
          <p class="hint">平台不經手金流，付款方式只做紀錄；款項由雙方自行交付，平台不代收、不處理退款。</p>
        </dd>
        <dt>交易備註</dt>
        <dd class="pre-wrap"><?= $order['trade_note'] !== '' ? e($order['trade_note']) : '<span class="muted">（未填寫）</span>' ?></dd>
      </dl>
    </section>

    <section class="card" aria-labelledby="timeline-title">
      <h2 id="timeline-title">訂單進度</h2>
      <ol class="order-timeline">
        <li class="done"><strong>下單</strong> <time class="muted small"><?= e(format_datetime($order['created_at'])) ?></time></li>
        <?php if ($status === 'cancelled'): ?>
          <?php if ($order['confirmed_at']): ?>
            <li class="done"><strong>賣家確認</strong> <time class="muted small"><?= e(format_datetime($order['confirmed_at'])) ?></time></li>
          <?php endif; ?>
          <li class="cancelled">
            <strong>已取消</strong> <time class="muted small"><?= e(format_datetime($order['cancelled_at'])) ?></time>
            <p class="small"><?= $order['cancelled_by_nickname'] !== null ? '由 ' . e($order['cancelled_by_nickname']) . ' 取消' : '系統取消' ?><?php if ($order['cancel_reason']): ?>：<?= e($order['cancel_reason']) ?><?php endif; ?></p>
          </li>
        <?php else: ?>
          <li class="<?= $order['confirmed_at'] ? 'done' : 'todo' ?>"><strong>賣家確認</strong>
            <?php if ($order['confirmed_at']): ?><time class="muted small"><?= e(format_datetime($order['confirmed_at'])) ?></time><?php else: ?><span class="muted small">等待中</span><?php endif; ?></li>
          <li class="<?= $order['completed_at'] ? 'done' : 'todo' ?>"><strong>完成交易</strong>
            <?php if ($order['completed_at']): ?><time class="muted small"><?= e(format_datetime($order['completed_at'])) ?></time><?php endif; ?></li>
        <?php endif; ?>
      </ol>

      <?php if (!$readOnly): ?>
        <?php if ($status === 'pending'): ?>
          <?php if ($isBuyer): ?>
            <p class="small">等待賣家確認。確認前可以在下方留言與賣家約定細節，也可以取消訂單。</p>
            <div class="actions">
              <details class="cancel-box">
                <summary class="btn btn-outline-danger btn-sm">取消訂單</summary>
                <form method="post" action="<?= e($actionUrl) ?>" data-confirm="確定要取消這筆訂單嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="cancel">
                  <label for="reason-cancel">取消原因（必填）</label>
                  <input type="text" id="reason-cancel" name="reason" maxlength="<?= ORDER_CANCEL_REASON_MAX ?>" required placeholder="例如：已在其他地方買到">
                  <button type="submit" class="btn btn-danger btn-sm">確定取消</button>
                </form>
              </details>
            </div>
          <?php else: ?>
            <?php if ($order['product_status'] !== 'available'): ?>
              <div class="alert alert-warning">商品目前為「<?= e(label(PRODUCT_STATUS_LABELS, $order['product_status'])) ?>」，無法確認此訂單，請婉拒並說明原因。</div>
            <?php else: ?>
              <p class="small">確認後商品會改為「交易中」，其他買家的待確認訂單會自動取消。</p>
            <?php endif; ?>
            <div class="actions">
              <?php if ($order['product_status'] === 'available'): ?>
                <form method="post" action="<?= e($actionUrl) ?>" class="inline-form" data-confirm="確認後商品會改為「交易中」，其他買家的待確認訂單將自動取消。確定要確認這筆訂單嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="confirm">
                  <button type="submit" class="btn btn-primary">確認訂單</button>
                </form>
              <?php endif; ?>
              <details class="cancel-box">
                <summary class="btn btn-outline-danger">婉拒訂單</summary>
                <form method="post" action="<?= e($actionUrl) ?>" data-confirm="確定要婉拒這筆訂單嗎？">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="cancel">
                  <label for="reason-decline">婉拒原因（必填，買家會看到）</label>
                  <input type="text" id="reason-decline" name="reason" maxlength="<?= ORDER_CANCEL_REASON_MAX ?>" required placeholder="例如：面交時間無法配合">
                  <button type="submit" class="btn btn-danger btn-sm">確定婉拒</button>
                </form>
              </details>
            </div>
          <?php endif; ?>
        <?php elseif ($status === 'confirmed'): ?>
          <p class="small">訂單已成立。完成面交或收到書（與款項）後，任一方按「完成交易」即可；若無法交易請取消並說明原因，商品會重新上架。</p>
          <div class="actions">
            <form method="post" action="<?= e($actionUrl) ?>" class="inline-form" data-confirm="請在實際完成交易後再按。確定交易已完成嗎？">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="complete">
              <button type="submit" class="btn btn-primary">完成交易</button>
            </form>
            <details class="cancel-box">
              <summary class="btn btn-outline-danger">取消訂單</summary>
              <form method="post" action="<?= e($actionUrl) ?>" data-confirm="取消後商品會重新上架。確定要取消這筆已確認的訂單嗎？">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cancel">
                <label for="reason-cancel2">取消原因（必填，對方會看到）</label>
                <input type="text" id="reason-cancel2" name="reason" maxlength="<?= ORDER_CANCEL_REASON_MAX ?>" required placeholder="例如：對方未依約面交">
                <button type="submit" class="btn btn-danger btn-sm">確定取消</button>
              </form>
            </details>
          </div>
          <p class="hint">對方放鳥或發生交易糾紛時，請保留下方留言紀錄並使用「檢舉」功能。</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="card" id="reviews" aria-labelledby="reviews-title">
      <h2 id="reviews-title">雙向評價</h2>
      <?php if (!in_array($status, REVIEWABLE_ORDER_STATUSES, true)): ?>
        <p class="muted small"><?= e(REVIEW_NOT_ALLOWED_STATUS) ?>，交易結束後即可互相評價。</p>
      <?php endif; ?>

      <?php if ($reviews): ?>
        <ul class="list review-list">
          <?php foreach ($reviews as $r): ?>
            <li>
              <?php if ((int)$r['is_hidden'] === 1): ?>
                <p class="muted">此評價已被管理員隱藏</p>
              <?php else: ?>
                <div class="row">
                  <strong><?= e($r['reviewer_nickname']) ?></strong>
                  <span class="tag"><?= e(REVIEW_ROLE_LABELS[$r['reviewer_role']] ?? '') ?></span>
                  <?= stars((int)$r['rating']) ?>
                  <span class="spacer"></span>
                  <time class="muted small"><?= e(format_datetime($r['created_at'])) ?></time>
                </div>
                <?php if ($r['comment'] !== ''): ?><p class="pre-wrap review-comment"><?= e($r['comment']) ?></p><?php endif; ?>
                <?php if ((int)$r['reviewee_id'] === $uid): ?>
                  <a class="small" href="<?= e(url('report.php?type=review&id=' . (int)$r['id'])) ?>">檢舉此評價</a>
                <?php endif; ?>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php elseif (in_array($status, REVIEWABLE_ORDER_STATUSES, true)): ?>
        <p class="muted small">雙方都還沒有評價。</p>
      <?php endif; ?>

      <?php if ($canReview): ?>
        <form method="post" action="<?= e(url('review.php')) ?>" class="review-form" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="order_id" value="<?= $id ?>">
          <h3>評價<?= $isBuyer ? '賣家' : '買家' ?>「<?= e($isBuyer ? $order['seller_nickname'] : $order['buyer_nickname']) ?>」</h3>
          <fieldset class="rating-fieldset">
            <legend>星等（必選）</legend>
            <div class="rating-input">
              <?php for ($i = 5; $i >= 1; $i--): ?>
                <input type="radio" id="rating-<?= $i ?>" name="rating" value="<?= $i ?>" required <?= (string)$reviewDraft['rating'] === (string)$i ? 'checked' : '' ?>>
                <label for="rating-<?= $i ?>" title="<?= $i ?> 顆星">★<span class="sr-only"><?= $i ?> 顆星</span></label>
              <?php endfor; ?>
            </div>
            <p class="hint rating-text" aria-live="polite"></p>
          </fieldset>
          <div class="form-group">
            <label for="comment">評語（選填，最多 <?= REVIEW_COMMENT_MAX ?> 字）</label>
            <textarea id="comment" name="comment" maxlength="<?= REVIEW_COMMENT_MAX ?>" data-counter rows="3" placeholder="例如：準時面交、書況與描述相符"><?= e($reviewDraft['comment']) ?></textarea>
          </div>
          <p class="hint">每筆訂單只能評價一次，送出後無法修改。請就事論事，報復性評價經檢舉查證後會被隱藏。</p>
          <button type="submit" class="btn btn-primary">送出評價</button>
        </form>
      <?php endif; ?>
    </section>
  </div>

  <section class="card order-chat-card" id="messages" aria-labelledby="messages-title">
    <h2 id="messages-title">訂單留言 <span class="muted small">（<?= count($messages) ?> 則）</span></h2>
    <p class="hint">留言會完整保存並記錄時間，可作為放鳥或交易糾紛的佐證；請勿留下完整地址、身分證字號等個資。</p>
    <?php if (!$messages): ?>
      <p class="muted small">還沒有留言。</p>
    <?php else: ?>
      <div class="chat order-chat" data-scroll-bottom>
        <?php foreach ($messages as $m): ?>
          <?php $mine = (int)$m['sender_id'] === $uid; ?>
          <div class="msg<?= $mine ? ' mine' : '' ?>">
            <div class="meta">
              <strong><?= e($m['sender_nickname']) ?></strong>
              （<?= (int)$m['sender_id'] === (int)$order['buyer_id'] ? '買家' : '賣家' ?>）・
              <time datetime="<?= e(date('c', strtotime($m['created_at']))) ?>" title="<?= e($m['created_at']) ?>"><?= e(date('Y/m/d H:i:s', strtotime($m['created_at']))) ?></time>
            </div>
            <div class="msg-body"><?= e($m['body']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!$readOnly): ?>
      <form method="post" action="<?= e($actionUrl . '#messages') ?>" class="chat-form" data-once>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="message">
        <label for="body" class="sr-only">留言內容</label>
        <textarea id="body" name="body" maxlength="<?= ORDER_MESSAGE_MAX ?>" data-counter rows="3" required placeholder="輸入留言給<?= $isBuyer ? '賣家' : '買家' ?>…"><?= e($messageDraft) ?></textarea>
        <?= field_error($errors, 'body') ?>
        <button type="submit" class="btn btn-primary btn-block">送出留言</button>
      </form>
    <?php endif; ?>
  </section>
</div>
<?php render_footer(); ?>
