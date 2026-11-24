<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';

$user = current_user();
$latest = listing_latest(12);
$courses = listing_hot_courses(8);
$notes = db_all(
    "SELECT n.id, n.title, n.course_name, n.professor, n.created_at, u.nickname
       FROM notes n JOIN users u ON u.id = n.user_id
      WHERE n.status = 'active' AND u.status = 'active'
      ORDER BY n.created_at DESC, n.id DESC
      LIMIT 5"
);
$stats = db_one(
    "SELECT COUNT(*) AS listings, COUNT(DISTINCT p.isbn13) AS titles
       FROM products p JOIN users u ON u.id = p.seller_id
      WHERE p.status = 'available' AND u.status = 'active'"
);

render_header('首頁', ['css' => ['listings.css']]);
?>
<section class="hero lst-hero">
  <h1>二手教科書與共筆智慧媒合</h1>
  <p>以 ISBN 與「教授＋課程」媒合學長姐的二手書，參考歷史成交價定價；找不到的書加入願望清單，有人上架就通知你。</p>
  <form method="get" action="<?= e(url('search.php')) ?>" class="search-bar lst-hero-search" role="search">
    <input type="search" name="q" placeholder="輸入書名、作者或 ISBN" aria-label="搜尋書名、作者或 ISBN" maxlength="100">
    <button type="submit" class="btn lst-hero-btn">找書</button>
  </form>
  <p class="small lst-hero-stats">目前上架中 <?= (int)($stats['listings'] ?? 0) ?> 本・<?= (int)($stats['titles'] ?? 0) ?> 種書</p>
</section>

<nav class="grid grid-4 lst-quick" aria-label="快速連結">
  <a class="card lst-quick-item" href="<?= e(url('sell.php')) ?>"><strong>我要賣書</strong><span class="muted small">輸入 ISBN 自動帶入書目</span></a>
  <a class="card lst-quick-item" href="<?= e(url('search.php')) ?>"><strong>找書</strong><span class="muted small">依課程、教授、書況篩選</span></a>
  <a class="card lst-quick-item" href="<?= e(url('wishlist.php')) ?>"><strong>願望清單</strong><span class="muted small">有人上架就通知你</span></a>
  <a class="card lst-quick-item" href="<?= e(url('notes.php')) ?>"><strong>共筆分享</strong><span class="muted small">免費交流課程筆記</span></a>
</nav>

<?php if ($courses): ?>
  <section class="lst-section">
    <h2>熱門課程</h2>
    <div class="row lst-chips">
      <?php foreach ($courses as $c): ?>
        <a class="tag tag-green lst-chip" href="<?= e(url('search.php?' . http_build_query(array_filter(['course' => $c['course_name'], 'professor' => $c['professor']])))) ?>">
          <?= e($c['course_name']) ?><?= $c['professor'] !== '' ? '・' . e($c['professor']) : '' ?>（<?= (int)$c['cnt'] ?>）
        </a>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<section class="lst-section">
  <div class="page-head">
    <h2>最新上架</h2>
    <a class="small" href="<?= e(url('search.php')) ?>">看全部</a>
  </div>
  <?php if (!$latest): ?>
    <p class="empty">目前還沒有上架中的書。<?php if ($user): ?><a href="<?= e(url('sell.php')) ?>">上架第一本</a><?php endif; ?></p>
  <?php else: ?>
    <div class="grid grid-3 lst-grid">
      <?php foreach ($latest as $p): ?>
        <?= listing_card($p) ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="lst-section">
  <div class="page-head">
    <h2>最新共筆</h2>
    <a class="small" href="<?= e(url('notes.php')) ?>">看全部</a>
  </div>
  <?php if (!$notes): ?>
    <p class="empty">目前還沒有共筆。</p>
  <?php else: ?>
    <ul class="list">
      <?php foreach ($notes as $n): ?>
        <li>
          <a href="<?= e(url('note.php?id=' . (int)$n['id'])) ?>"><strong><?= e($n['title']) ?></strong></a>
          <div class="meta">
            <?php if ($n['course_name'] !== '' || $n['professor'] !== ''): ?><span><?= e(trim($n['course_name'] . ' ' . $n['professor'])) ?></span><?php endif; ?>
            <span><?= e($n['nickname']) ?></span>
            <span><?= e(format_datetime($n['created_at'])) ?></span>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
