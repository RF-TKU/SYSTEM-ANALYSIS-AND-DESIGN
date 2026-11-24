<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/orders.php';

// 我的訂單：分頁籤「我買的／我賣的」，可依狀態篩選

$user = require_login();
$uid = (int)$user['id'];

$tab = input('tab') === 'sell' ? 'sell' : 'buy';
$status = input('status');
$status = array_key_exists($status, ORDER_STATUS_LABELS) ? $status : null;

[$page, $perPage, $offset] = pagination(20);
$counts = orders_status_counts($uid, $tab);
$otherCounts = orders_status_counts($uid, $tab === 'buy' ? 'sell' : 'buy');
$total = $status === null ? $counts['all'] : $counts[$status];
$orders = orders_for_user($uid, $tab, $status, $perPage, $offset);

$tabUrl = fn(string $t, ?string $s = null): string => url('orders.php?' . http_build_query(array_filter(['tab' => $t, 'status' => $s])));
$pendingFor = fn(string $t): int => ($t === $tab ? $counts : $otherCounts)['pending'];

render_header('我的訂單', ['css' => ['orders.css']]);
?>
<section class="page-head">
  <h1>我的訂單</h1>
</section>

<nav class="order-tabs" aria-label="訂單類別">
  <?php foreach (['buy' => '我買的', 'sell' => '我賣的'] as $t => $text): ?>
    <a href="<?= e($tabUrl($t)) ?>" class="<?= $t === $tab ? 'active' : '' ?>" <?= $t === $tab ? 'aria-current="page"' : '' ?>>
      <?= e($text) ?>
      <?php if ($pendingFor($t) > 0): ?><span class="badge" title="待確認訂單"><?= $pendingFor($t) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</nav>

<nav class="order-filters" aria-label="依狀態篩選">
  <a href="<?= e($tabUrl($tab)) ?>" class="chip<?= $status === null ? ' active' : '' ?>">全部 <span class="chip-count"><?= $counts['all'] ?></span></a>
  <?php foreach (ORDER_STATUS_LABELS as $key => $text): ?>
    <a href="<?= e($tabUrl($tab, $key)) ?>" class="chip<?= $status === $key ? ' active' : '' ?>"><?= e($text) ?> <span class="chip-count"><?= $counts[$key] ?></span></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'sell' && $counts['pending'] > 0 && $status === null): ?>
  <div class="alert alert-warning" role="status">您有 <?= $counts['pending'] ?> 筆待確認的訂單，請盡快確認或婉拒。</div>
<?php endif; ?>

<?php if (!$orders): ?>
  <p class="empty">
    <?= $status === null ? ($tab === 'buy' ? '您還沒有購買紀錄。' : '還沒有人向您下單。') : '沒有「' . e(ORDER_STATUS_LABELS[$status]) . '」的訂單。' ?>
    <?php if ($tab === 'buy'): ?><br><a href="<?= e(url('search.php')) ?>">去找書</a><?php endif; ?>
  </p>
<?php else: ?>
  <ul class="list order-list">
    <?php foreach ($orders as $o): ?>
      <li>
        <div class="order-item">
          <?= cover_img($o['product_cover_url'], $o['product_title']) ?>
          <div class="info">
            <a class="order-title" href="<?= e(url('order.php?id=' . (int)$o['id'])) ?>"><?= e($o['product_title']) ?></a>
            <p class="meta">
              <span>訂單 #<?= (int)$o['id'] ?></span>
              <span><?= $tab === 'buy' ? '賣家' : '買家' ?>
                <a href="<?= e(url('user.php?id=' . (int)$o['other_id'])) ?>"><?= e($o['other_nickname']) ?></a></span>
              <span><?= e(label(TRADE_METHOD_LABELS, $o['trade_method'])) ?></span>
            </p>
            <p class="meta"><span>下單 <time datetime="<?= e(date('c', strtotime($o['created_at']))) ?>"><?= e(format_datetime($o['created_at'])) ?></time></span></p>
          </div>
          <div class="order-side">
            <?= order_status_tag($o['status']) ?>
            <span class="price"><?= e(format_price($o['price'])) ?></span>
            <a class="btn btn-sm" href="<?= e(url('order.php?id=' . (int)$o['id'])) ?>">查看</a>
          </div>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
  <?= pagination_links($page, $perPage, $total, array_filter(['tab' => $tab, 'status' => $status])) ?>
<?php endif; ?>
<?php render_footer(); ?>
