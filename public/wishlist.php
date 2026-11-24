<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';

$user = require_login();
$uid = (int)$user['id'];
$errors = [];
$form = [
    'isbn'        => input('isbn'),
    'title_hint'  => mb_substr(listing_norm(input('title_hint')), 0, 255),
    'course_name' => listing_norm(input('course_name')),
    'professor'   => listing_norm(input('professor')),
    'max_price'   => input('max_price'),
];

if (is_post()) {
    $action = input('action');

    if ($action === 'delete') {
        $wid = input_int('id');
        $n = $wid ? db_exec('DELETE FROM wishlists WHERE id = ? AND user_id = ?', [$wid, $uid]) : 0;
        if ($n === 0) {
            abort(404);
        }
        flash('success', '已從願望清單移除。');
        redirect('wishlist.php');
    }

    if ($action === 'add') {
        $isbn = null;
        if ($form['isbn'] !== '') {
            $isbn = normalize_isbn($form['isbn']);
            if ($isbn === null) {
                $errors['isbn'] = 'ISBN 格式錯誤（請輸入 10 碼或 13 碼 ISBN，檢查碼需正確）';
            }
        }
        $hasCourse = $form['course_name'] !== '' && $form['professor'] !== '';
        if ($form['isbn'] === '' && !$hasCourse) {
            $errors['isbn'] = '請填寫 ISBN，或同時填寫「課程名稱」與「授課教授」（至少一項）';
        }
        foreach (['course_name' => ['課程名稱', 100], 'professor' => ['授課教授', 50]] as $k => [$name, $max]) {
            if ($p = length_problem($form[$k], $name, 0, $max)) {
                $errors[$k] = $p;
            }
        }
        $maxPrice = null;
        if ($form['max_price'] !== '') {
            $maxPrice = parse_price($form['max_price']);
            if ($maxPrice === null) {
                $errors['max_price'] = '最高價格必須是 1 到 100,000 之間的整數（不限可留空）';
            }
        }
        if (!$errors && (int)db_value('SELECT COUNT(*) FROM wishlists WHERE user_id = ?', [$uid]) >= WISHLIST_MAX_PER_USER) {
            $errors['isbn'] = '願望清單最多 ' . WISHLIST_MAX_PER_USER . ' 筆，請先刪除不需要的項目。';
        }
        if (!$errors) {
            // 已有相同條件的願望就不重複新增
            $dup = db_value(
                'SELECT id FROM wishlists WHERE user_id = ? AND isbn13 <=> ? AND course_name = ? AND professor = ? LIMIT 1',
                [$uid, $isbn, $form['course_name'], $form['professor']]
            );
            if ($dup) {
                db_exec('UPDATE wishlists SET max_price = ?, title_hint = IF(? <> \'\', ?, title_hint) WHERE id = ? AND user_id = ?',
                    [$maxPrice, $form['title_hint'], $form['title_hint'], (int)$dup, $uid]);
                flash('info', '這本書已經在願望清單中，已更新條件。');
                redirect('wishlist.php?added=' . (int)$dup . '#wish-' . (int)$dup);
            }
            $title = $form['title_hint'];
            if ($title === '' && $isbn !== null && ($book = isbn_cached_book($isbn))) {
                $title = mb_substr($book['title'], 0, 255);
            }
            $wid = db_insert(
                'INSERT INTO wishlists (user_id, isbn13, title_hint, course_name, professor, max_price) VALUES (?, ?, ?, ?, ?, ?)',
                [$uid, $isbn, $title, $form['course_name'], $form['professor'], $maxPrice]
            );
            $count = wishlist_match_count(db_one('SELECT * FROM wishlists WHERE id = ?', [$wid]));
            flash('success', '已加入願望清單。' . ($count > 0 ? "目前已有 {$count} 筆符合的上架商品，列在下方。" : '有符合的新書上架時會用站內通知告訴你。'));
            redirect('wishlist.php?added=' . $wid . '#wish-' . $wid);
        }
    } elseif (!$errors) {
        redirect('wishlist.php');
    }
}

$wishes = db_all('SELECT * FROM wishlists WHERE user_id = ? ORDER BY id DESC', [$uid]);
$addedId = input_int('added');

render_header('願望清單', ['css' => ['listings.css']]);
?>
<section class="page-head"><h1>願望清單</h1></section>
<p class="muted">以 <strong>ISBN</strong> 或「<strong>課程＋教授</strong>」登記想買的書，有人上架符合的書（且不超過你設定的最高價格）時，會用站內通知告訴你。</p>

<section class="card">
  <h2>新增願望</h2>
  <?= error_summary($errors) ?>
  <form method="post" action="<?= e(url('wishlist.php')) ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div class="form-row">
      <div class="form-group">
        <label for="w-isbn">ISBN</label>
        <input type="text" id="w-isbn" name="isbn" value="<?= e($form['isbn']) ?>" inputmode="numeric" maxlength="20" placeholder="10 碼或 13 碼">
        <?= field_error($errors, 'isbn') ?>
      </div>
      <div class="form-group">
        <label for="w-title">書名（選填，方便辨識）</label>
        <input type="text" id="w-title" name="title_hint" value="<?= e($form['title_hint']) ?>" maxlength="255">
      </div>
    </div>
    <p class="hint">或填寫課程與教授（兩者都要填），同課程同教授的書上架時通知你：</p>
    <div class="form-row">
      <div class="form-group">
        <label for="w-course">課程名稱</label>
        <input type="text" id="w-course" name="course_name" value="<?= e($form['course_name']) ?>" maxlength="100">
        <?= field_error($errors, 'course_name') ?>
      </div>
      <div class="form-group">
        <label for="w-prof">授課教授</label>
        <input type="text" id="w-prof" name="professor" value="<?= e($form['professor']) ?>" maxlength="50">
        <?= field_error($errors, 'professor') ?>
      </div>
    </div>
    <div class="form-group">
      <label for="w-max">最高價格（選填，NT$）</label>
      <input type="number" id="w-max" name="max_price" value="<?= e($form['max_price']) ?>" min="1" max="100000" step="1" inputmode="numeric" placeholder="不限">
      <?= field_error($errors, 'max_price') ?>
    </div>
    <button type="submit" class="btn btn-primary">加入願望清單</button>
  </form>
</section>

<section>
  <h2>我的願望（<?= count($wishes) ?>）</h2>
  <?php if (!$wishes): ?>
    <p class="empty">願望清單是空的。</p>
  <?php else: ?>
    <ul class="list lst-wishes">
      <?php foreach ($wishes as $w): ?>
        <?php
        $count = wishlist_match_count($w);
        $searchQuery = $w['isbn13'] ? ['q' => $w['isbn13']] : ['course' => $w['course_name'], 'professor' => $w['professor']];
        if ($w['max_price'] !== null) {
            $searchQuery['max_price'] = (int)$w['max_price'];
        }
        $searchQuery['sort'] = 'price_asc';
        $isAdded = $addedId === (int)$w['id'];
        ?>
        <li id="wish-<?= (int)$w['id'] ?>" class="lst-wish<?= $isAdded ? ' lst-wish-new' : '' ?>">
          <div class="lst-wish-head">
            <div>
              <strong><?= e(wishlist_label($w)) ?></strong>
              <div class="meta">
                <?php if ($w['isbn13']): ?><span>ISBN <?= e($w['isbn13']) ?></span><?php endif; ?>
                <?php if ($w['course_name'] !== '' || $w['professor'] !== ''): ?><span><?= e(trim($w['course_name'] . ' ' . $w['professor'])) ?></span><?php endif; ?>
                <span>最高價格 <?= $w['max_price'] !== null ? e(format_price($w['max_price'])) : '不限' ?></span>
              </div>
            </div>
            <div class="row">
              <?php if ($count > 0): ?>
                <a class="tag tag-green" href="<?= e(url('search.php?' . http_build_query($searchQuery))) ?>">目前 <?= $count ?> 筆符合</a>
              <?php else: ?>
                <span class="tag">目前 0 筆符合</span>
              <?php endif; ?>
              <form method="post" action="<?= e(url('wishlist.php')) ?>" class="inline-form" data-confirm="確定要移除這個願望嗎？">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger">刪除</button>
              </form>
            </div>
          </div>
          <?php if ($isAdded && $count > 0): ?>
            <div class="grid grid-2 lst-wish-matches">
              <?php foreach (wishlist_matches($w, 6) as $m): ?>
                <?= listing_card($m) ?>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
