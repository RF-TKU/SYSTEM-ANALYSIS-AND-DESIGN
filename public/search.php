<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';

$f = listing_search_filters($_GET);
[$page, $perPage, $offset] = pagination(LISTING_PER_PAGE);
$result = listing_search($f, $perPage, $offset);
$isbn = $result['isbn'];
$bookInfo = $isbn ? isbn_cached_book($isbn) : null;
$hasAdvanced = $f['course'] !== '' || $f['professor'] !== '' || $f['school'] !== '' || $f['condition'] !== ''
    || $f['min_price'] !== null || $f['max_price'] !== null || $f['trade'] !== '';
$searched = $f['q'] !== '' || $hasAdvanced;

// 分頁連結保留目前條件（去掉空值）
$query = array_filter([
    'q' => $f['q'], 'course' => $f['course'], 'professor' => $f['professor'], 'school' => $f['school'],
    'condition' => $f['condition'], 'min_price' => $f['min_price'], 'max_price' => $f['max_price'],
    'trade' => $f['trade'], 'sort' => $f['sort'] !== 'new' ? $f['sort'] : null,
], fn($v) => $v !== null && $v !== '');

// 找不到時：帶著條件去願望清單
$wishQuery = array_filter([
    'isbn' => $isbn,
    'title_hint' => $isbn === null ? $f['q'] : ($bookInfo['title'] ?? null),
    'course_name' => $f['course'],
    'professor' => $f['professor'],
], fn($v) => $v !== null && $v !== '');

render_header($f['q'] !== '' ? '搜尋：' . $f['q'] : '找書', ['css' => ['listings.css'], 'js' => ['listings.js']]);
?>
<section class="page-head"><h1>找書</h1></section>

<form method="get" action="<?= e(url('search.php')) ?>" class="card lst-search-form" role="search">
  <div class="search-bar">
    <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="書名、作者或 ISBN" aria-label="關鍵字（書名、作者或 ISBN）" maxlength="100">
    <button type="submit" class="btn btn-primary">搜尋</button>
  </div>
  <details class="lst-filters"<?= $hasAdvanced ? ' open' : '' ?>>
    <summary>進階篩選（課程、教授、學校、書況、價格、交易方式）</summary>
    <div class="form-row">
      <div class="form-group">
        <label for="f-course">課程名稱</label>
        <input type="text" id="f-course" name="course" value="<?= e($f['course']) ?>" maxlength="100">
      </div>
      <div class="form-group">
        <label for="f-professor">授課教授</label>
        <input type="text" id="f-professor" name="professor" value="<?= e($f['professor']) ?>" maxlength="50">
      </div>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label for="f-school">學校</label>
        <input type="text" id="f-school" name="school" value="<?= e($f['school']) ?>" maxlength="100">
      </div>
      <div class="form-group">
        <label for="f-condition">書況</label>
        <select id="f-condition" name="condition">
          <option value="">不限</option>
          <?php foreach (CONDITION_LABELS as $k => $v): ?>
            <option value="<?= e($k) ?>"<?= $f['condition'] === $k ? ' selected' : '' ?>><?= e($v) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label>價格區間（NT$）</label>
        <div class="lst-range">
          <input type="number" name="min_price" value="<?= e($f['min_price']) ?>" min="0" max="100000" placeholder="最低" aria-label="最低價格" inputmode="numeric">
          <span aria-hidden="true">–</span>
          <input type="number" name="max_price" value="<?= e($f['max_price']) ?>" min="0" max="100000" placeholder="最高" aria-label="最高價格" inputmode="numeric">
        </div>
      </div>
      <div class="form-group">
        <label for="f-trade">交易方式</label>
        <select id="f-trade" name="trade">
          <option value="">不限</option>
          <?php foreach (TRADE_METHOD_LABELS as $k => $v): ?>
            <option value="<?= e($k) ?>"<?= $f['trade'] === $k ? ' selected' : '' ?>><?= e($v) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="row">
      <button type="submit" class="btn btn-primary btn-sm">套用篩選</button>
      <a class="btn btn-sm" href="<?= e(url('search.php')) ?>">清除條件</a>
    </div>
  </details>
  <div class="row lst-sort">
    <label for="f-sort" class="small">排序</label>
    <select id="f-sort" name="sort" data-autosubmit>
      <?php foreach (LISTING_SORTS as $k => [$text]): ?>
        <option value="<?= e($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= e($text) ?></option>
      <?php endforeach; ?>
    </select>
    <noscript><button type="submit" class="btn btn-sm">排序</button></noscript>
  </div>
</form>

<?php if ($isbn !== null): ?>
  <section class="card lst-summary">
    <p class="small muted">以 ISBN 精確搜尋：<?= e($isbn) ?><?= ($isbn10 = isbn13_to_10($isbn)) ? '（ISBN-10：' . e($isbn10) . '）' : '' ?></p>
    <?php if ($bookInfo): ?><p><strong><?= e($bookInfo['title']) ?></strong> <span class="muted small"><?= e($bookInfo['authors']) ?></span></p><?php endif; ?>
    <?php if ($result['summary']): ?>
      <p class="lst-summary-line">共 <strong><?= (int)$result['summary']['sellers'] ?></strong> 位賣家，價格 <strong><?= e(format_price($result['summary']['min'])) ?><?= $result['summary']['max'] !== $result['summary']['min'] ? '–' . e(number_format($result['summary']['max'])) : '' ?></strong></p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($result['total'] === 0): ?>
  <div class="empty">
    <p><?= $searched ? '找不到符合條件的上架商品。' : '目前還沒有上架中的書。' ?></p>
    <?php if ($searched): ?>
      <p>把這本書加入願望清單，有人上架時會用站內通知告訴你。</p>
      <a class="btn btn-primary" href="<?= e(url('wishlist.php' . ($wishQuery ? '?' . http_build_query($wishQuery) : ''))) ?>">加入願望清單</a>
    <?php endif; ?>
  </div>
<?php else: ?>
  <p class="muted small">共 <?= (int)$result['total'] ?> 筆<?= $f['q'] !== '' ? '「' . e($f['q']) . '」' : '' ?>的上架商品</p>
  <div class="grid grid-3 lst-grid">
    <?php foreach ($result['rows'] as $row): ?>
      <?= listing_card($row) ?>
    <?php endforeach; ?>
  </div>
  <?= pagination_links($page, $perPage, $result['total'], $query) ?>
  <p class="small muted center">沒有找到想要的版本？<a href="<?= e(url('wishlist.php' . ($wishQuery ? '?' . http_build_query($wishQuery) : ''))) ?>">加入願望清單</a>，有新上架時通知你。</p>
<?php endif; ?>
<?php render_footer(); ?>
