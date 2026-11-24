<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/orders.php';
require_once __DIR__ . '/../src/reviews.php';

// 公開個人頁：暱稱、學校、科系、評價、完成交易數、上架中商品。絕不顯示 Email。

$viewer = current_user();
$id = input_int('id');
if ($id === null || $id <= 0) {
    abort(404);
}
// 只取公開欄位（不含 email、密碼雜湊、封鎖原因）
$profile = db_one(
    'SELECT id, nickname, school, department, role, status, created_at FROM users WHERE id = ? AND email_verified_at IS NOT NULL',
    [$id]
);
if ($profile === null) {
    abort(404);
}
$isBlocked = $profile['status'] === 'blocked';
$isSelf = $viewer !== null && (int)$viewer['id'] === $id;

$summary = user_rating_summary($id);
$distribution = user_rating_distribution($id);
$completed = orders_completed_counts($id);
$reviews = reviews_for_user($id, 20);
$products = $isBlocked ? [] : db_all(
    "SELECT id, title, cover_url, price, condition_grade, course_name, professor, created_at
       FROM products WHERE seller_id = ? AND status = 'available'
      ORDER BY created_at DESC, id DESC LIMIT 60",
    [$id]
);

render_header($profile['nickname'] . ' 的個人頁', ['css' => ['orders.css']]);
?>
<section class="card profile-card">
  <div class="profile-head">
    <div class="avatar" aria-hidden="true"><?= e(mb_substr($profile['nickname'], 0, 1)) ?></div>
    <div class="info">
      <h1 class="profile-name"><?= e($profile['nickname']) ?>
        <?php if ($profile['role'] === 'admin'): ?><span class="tag tag-green">管理員</span><?php endif; ?>
        <?php if ($isSelf): ?><span class="tag">這是您</span><?php endif; ?>
      </h1>
      <p class="meta">
        <span><?= e($profile['school']) ?></span>
        <?php if ($profile['department'] !== ''): ?><span><?= e($profile['department']) ?></span><?php endif; ?>
        <span><?= e(date('Y/m', strtotime($profile['created_at']))) ?> 加入</span>
      </p>
    </div>
  </div>

  <?php if ($isBlocked): ?>
    <div class="alert alert-error" role="status">此帳號已停權</div>
  <?php endif; ?>

  <div class="profile-stats">
    <div class="stat">
      <div class="stat-value"><?= $summary['avg'] !== null ? e(number_format((float)$summary['avg'], 1)) : '—' ?></div>
      <div class="stat-label"><?= stars($summary['avg']) ?><br><?= (int)$summary['count'] ?> 則評價</div>
    </div>
    <div class="stat">
      <div class="stat-value"><?= (int)$completed['seller'] ?></div>
      <div class="stat-label">以賣家身分<br>完成交易</div>
    </div>
    <div class="stat">
      <div class="stat-value"><?= (int)$completed['buyer'] ?></div>
      <div class="stat-label">以買家身分<br>完成交易</div>
    </div>
  </div>

  <?php if (!$isSelf): ?>
    <p class="right small"><a href="<?= e(url('report.php?type=user&id=' . $id)) ?>">檢舉此使用者</a></p>
  <?php endif; ?>
</section>

<?php if (!$isBlocked): ?>
<section class="card" aria-labelledby="products-title">
  <h2 id="products-title">上架中的書 <span class="muted small">（<?= count($products) ?>）</span></h2>
  <?php if (!$products): ?>
    <p class="muted">目前沒有上架中的書。</p>
  <?php else: ?>
    <div class="grid grid-2">
      <?php foreach ($products as $p): ?>
        <a class="book-card" href="<?= e(url('listing.php?id=' . (int)$p['id'])) ?>">
          <?= cover_img($p['cover_url'], $p['title']) ?>
          <div class="info">
            <div class="title"><?= e($p['title']) ?></div>
            <p class="meta">
              <span><?= e(label(CONDITION_LABELS, $p['condition_grade'])) ?></span>
              <?php if ($p['course_name'] !== ''): ?><span><?= e($p['course_name']) ?></span><?php endif; ?>
              <?php if ($p['professor'] !== ''): ?><span><?= e($p['professor']) ?></span><?php endif; ?>
            </p>
            <div class="price"><?= e(format_price($p['price'])) ?></div>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="reviews-title">
  <h2 id="reviews-title">收到的評價</h2>
  <?php if ($summary['count'] > 0): ?>
    <ul class="rating-bars" aria-label="星等分布">
      <?php foreach ($distribution as $star => $n): ?>
        <li>
          <span class="rating-bar-label"><?= $star ?> 星</span>
          <span class="rating-bar"><span class="rating-bar-fill" style="width: <?= (int)round($n / max(1, $summary['count']) * 100) ?>%"></span></span>
          <span class="rating-bar-count"><?= $n ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if (!$reviews): ?>
    <p class="muted">還沒有評價。</p>
  <?php else: ?>
    <ul class="list review-list">
      <?php foreach ($reviews as $r): ?>
        <li>
          <div class="row">
            <a href="<?= e(url('user.php?id=' . (int)$r['reviewer_id'])) ?>"><strong><?= e($r['reviewer_nickname']) ?></strong></a>
            <span class="tag"><?= e(REVIEW_ROLE_LABELS[$r['reviewer_role']] ?? '') ?></span>
            <?= stars((int)$r['rating']) ?>
            <span class="spacer"></span>
            <time class="muted small"><?= e(format_datetime($r['created_at'])) ?></time>
          </div>
          <?php if ($r['comment'] !== ''): ?><p class="pre-wrap review-comment"><?= e($r['comment']) ?></p><?php endif; ?>
          <?php if ($viewer !== null): ?>
            <a class="small muted" href="<?= e(url('report.php?type=review&id=' . (int)$r['id'])) ?>">檢舉此評價</a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
