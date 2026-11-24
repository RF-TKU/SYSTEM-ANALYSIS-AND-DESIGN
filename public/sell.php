<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/listings.php';

$user = require_login();
$errors = [];
$lookupMsg = null;
$form = listing_form_defaults();

if (is_post()) {
    $form = listing_form_input();
    $action = input('action', 'submit');

    if ($action === 'lookup') {
        // 沒有 JS 時：伺服器端查詢書目後重新顯示表單
        $isbn = normalize_isbn($form['isbn']);
        if ($isbn === null) {
            $errors['isbn'] = $form['isbn'] === '' ? '請輸入 ISBN' : 'ISBN 格式錯誤（請輸入 10 碼或 13 碼 ISBN，檢查碼需正確）';
        } else {
            $form['isbn'] = $isbn;
            $r = isbn_lookup_detail($isbn);
            if ($r['book'] !== null) {
                $form['title'] = $r['book']['title'];
                $form['authors'] = $r['book']['authors'];
                $form['publisher'] = $r['book']['publisher'];
                $lookupMsg = isbn_title_needs_review($isbn, $r['book']['title'])
                    ? ['type' => 'warning', 'text' => '已從 ' . isbn_source_label($r['book']['source']) . ' 帶入書目資料，但書名是羅馬拼音，請改成實體書上的中文書名，並確認封面與版次。']
                    : ['type' => 'success', 'text' => '已從 ' . isbn_source_label($r['book']['source']) . ' 帶入書目資料，請對照實體書確認書名、封面與版次。'];
            } elseif ($r['status'] === 'error') {
                $lookupMsg = ['type' => 'warning', 'text' => '書目查詢服務暫時無法連線，請手動填寫書名、作者等資料（仍可正常上架）。'];
            } else {
                $lookupMsg = ['type' => 'warning', 'text' => '查無書目資料，請手動填寫'];
            }
        }
    } else {
        [$errors, $data] = listing_validate($form, 'create');
        if (!$errors) {
            // 封面與書目來源由伺服器端依 isbn_cache 決定，不信任前端送來的資料
            $cached = isbn_cached_book($data['isbn13']);
            $sameBib = $cached !== null
                && listing_norm($cached['title']) === $data['title']
                && listing_norm($cached['authors']) === $data['authors'];
            $source = $sameBib ? $cached['source'] : 'manual';
            $cover = ($form['show_cover'] && $cached !== null) ? $cached['cover_url'] : null;

            $s = listing_price_suggestion($data['isbn13'], $data['condition_grade'], $data['original_price']);
            $hasRange = $s !== null && in_array($s['method'] ?? '', ['history', 'rule'], true) && isset($s['low'], $s['high']);

            $id = db_insert(
                'INSERT INTO products (seller_id, isbn13, title, authors, publisher, edition, cover_url, data_source,
                                       course_name, professor, school, condition_grade, has_notes, price, original_price,
                                       description, trade_methods, meetup_location, status, suggested_low, suggested_high, suggested_method)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int)$user['id'], $data['isbn13'], $data['title'], $data['authors'], $data['publisher'], $data['edition'], $cover, $source,
                    $data['course_name'], $data['professor'], (string)$user['school'], $data['condition_grade'], $data['has_notes'], $data['price'], $data['original_price'],
                    $data['description'] !== '' ? $data['description'] : null, $data['trade_methods'], $data['meetup_location'], 'available',
                    $hasRange ? max(0, (int)$s['low']) : null, $hasRange ? max(0, (int)$s['high']) : null, $hasRange ? $s['method'] : null,
                ]
            );
            $product = db_one('SELECT * FROM products WHERE id = ?', [$id]);
            $n = wishlist_notify_matches($product);
            flash('success', '上架成功！' . ($n > 0 ? "已通知 {$n} 位願望清單相符的同學。" : ''));
            redirect('listing.php?id=' . $id);
        }
    }
} else {
    // 從商品頁「我也要賣這本」帶入 ISBN（只讀快取，不打外部 API）
    $prefill = input('isbn');
    if ($prefill !== '' && ($isbn = normalize_isbn($prefill)) !== null) {
        $form['isbn'] = $isbn;
        if ($book = isbn_cached_book($isbn)) {
            $form['title'] = $book['title'];
            $form['authors'] = $book['authors'];
            $form['publisher'] = $book['publisher'];
        }
    }
}

// 預覽：封面、書目來源、價格建議（伺服器端計算，沒有 JS 也看得到）
$validIsbn = normalize_isbn($form['isbn']);
$cachedBook = $validIsbn ? isbn_cached_book($validIsbn) : null;
$previewCover = $cachedBook['cover_url'] ?? null;
$sourceLabel = null;
if ($cachedBook && $form['title'] !== '') {
    $same = listing_norm($cachedBook['title']) === listing_norm($form['title']) && listing_norm($cachedBook['authors']) === listing_norm($form['authors']);
    $sourceLabel = $same ? isbn_source_label($cachedBook['source']) . '（自動帶入）' : '賣家手動填寫（已修改自動帶入的資料）';
}
$suggestion = $validIsbn ? listing_price_suggestion($validIsbn, $form['condition_grade'], parse_price($form['original_price'])) : null;

render_header('我要賣書', ['css' => ['listings.css'], 'js' => ['listings.js']]);
?>
<section class="page-head">
  <h1>我要賣書</h1>
  <a class="btn btn-sm" href="<?= e(url('my-listings.php')) ?>">我的上架</a>
</section>
<?= error_summary($errors) ?>
<form method="post" action="<?= e(url('sell.php')) ?>" id="listing-form" class="card lst-form" novalidate
      data-mode="create" data-isbn-api="<?= e(url('api/isbn.php')) ?>" data-price-api="<?= e(url('api/price.php')) ?>">
  <?= csrf_field() ?>
  <!-- 讓在欄位中按 Enter 時預設為「確認上架」，而不是「查詢書目」 -->
  <button type="submit" name="action" value="submit" class="lst-hidden-submit" tabindex="-1" aria-hidden="true">確認上架</button>
  <?php listing_form_body($form, $errors, 'create', $previewCover, $sourceLabel, $suggestion, $lookupMsg); ?>
  <button type="submit" name="action" value="submit" class="btn btn-primary btn-block">確認上架</button>
  <p class="hint center">上架即表示同意<a href="<?= e(url('terms.php')) ?>">使用規範與上架聲明</a>。</p>
</form>
<?php render_footer(); ?>
