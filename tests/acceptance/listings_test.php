<?php
declare(strict_types=1);
// listings 模組：ISBN 書目帶入、上架、搜尋、商品頁、願望清單媒合（G2；B6 異常情境；A8 正版聲明／版次確認）
// 測試不依賴外部網路：書目資料一律預先寫入 isbn_cache，或把 API 網址指向本機模擬中斷。

require_once BASE_PATH . '/src/listings.php';

/** 產生一個檢查碼正確、且不會重複的 ISBN-13（978 開頭，可轉 ISBN-10） */
function lst_isbn(): string
{
    $first12 = '978' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    return $first12 . isbn13_check_digit($first12);
}

/** 上架表單資料；值為 null 的欄位會被移除（模擬沒勾選） */
function lst_sell_form(string $isbn, array $over = []): array
{
    $d = array_merge([
        'isbn' => $isbn, 'title' => '資料庫系統概論', 'authors' => '王大明', 'publisher' => '測試出版社',
        'edition' => '第 7 版', 'edition_confirmed' => '1', 'course_name' => '資料庫系統', 'professor' => '陳教授',
        'condition_grade' => 'good', 'has_notes' => '1', 'price' => '350', 'original_price' => '650',
        'description' => '少量螢光筆劃記', 'trade_methods' => ['meetup', 'shipping'], 'meetup_location' => '圖書館一樓大廳',
        'genuine' => '1', 'show_cover' => '1',
    ], $over);
    return array_filter($d, fn($v) => $v !== null);
}

/** 送出上架表單，回傳新商品 id（失敗時 fail） */
function lst_sell(TestClient $c, array $form): int
{
    $c->post('sell.php', $form);
    if (!preg_match('~listing\.php\?id=(\d+)~', $c->url, $m)) {
        fail('上架應導向商品頁，實際停在 ' . $c->url . snippet($c->body));
    }
    return (int)$m[1];
}

function lst_cache(string $isbn, array $over = []): array
{
    $d = array_merge([
        'found' => 1, 'title' => 'Operating System Concepts', 'authors' => 'Abraham Silberschatz、Peter B. Galvin',
        'publisher' => 'Wiley', 'published_date' => '2018', 'cover_url' => 'https://books.google.com/books/content?id=abc&printsec=frontcover&img=1',
        'source' => 'google',
    ], $over);
    db_exec(
        'INSERT INTO isbn_cache (isbn13, found, title, authors, publisher, published_date, cover_url, source, fetched_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
        [$isbn, $d['found'], $d['title'], $d['authors'], $d['publisher'], $d['published_date'], $d['cover_url'], $d['source']]
    );
    return $d;
}

function lst_link(int $id): string
{
    return 'listing.php?id=' . $id . '"';
}

function lst_wish_notifications(int $userId): array
{
    return db_all("SELECT * FROM notifications WHERE user_id = ? AND type = 'wishlist_match' ORDER BY id", [$userId]);
}

/* ------------------------------------------------------------------ */

test('AC-LST-01 書目 API 查無／中斷時可手動填寫上架，資料正確寫入（ISBN-10 自動轉 13 碼）', function () {
    $seller = make_user(['school' => '輔英科技大學']);
    $c = login_as($seller);
    $isbn = lst_isbn();
    $c->get('sell.php');
    assert_status(200, $c);
    assert_contains('本書為正版，非影印本或掃描檔', $c->body, '上架頁應有正版聲明');
    assert_contains('我已確認 ISBN 與版次正確', $c->body);

    $id = lst_sell($c, lst_sell_form((string)isbn13_to_10($isbn)));
    assert_contains('上架成功', $c->body);
    $p = db_one('SELECT * FROM products WHERE id = ?', [$id]);
    assert_eq((int)$seller['id'], (int)$p['seller_id']);
    assert_eq($isbn, $p['isbn13'], 'ISBN-10 應正規化為 ISBN-13');
    assert_eq('資料庫系統概論', $p['title']);
    assert_eq('第 7 版', $p['edition']);
    assert_eq('manual', $p['data_source'], '快取無資料時來源應為賣家手動填寫');
    assert_true($p['cover_url'] === null, '手動上架不應有封面');
    assert_eq('輔英科技大學', $p['school'], '學校應複製賣家的學校');
    assert_eq('good', $p['condition_grade']);
    assert_eq(1, (int)$p['has_notes']);
    assert_eq(350, (int)$p['price']);
    assert_eq(650, (int)$p['original_price']);
    assert_eq('meetup,shipping', $p['trade_methods']);
    assert_eq('圖書館一樓大廳', $p['meetup_location']);
    assert_eq('available', $p['status']);
    $s = price_suggest($isbn, 'good', 650);
    if (in_array($s['method'], ['history', 'rule'], true) && $s['low'] !== null) {
        assert_eq($s['low'], (int)$p['suggested_low'], '應保存上架當下的建議區間');
        assert_eq($s['high'], (int)$p['suggested_high']);
        assert_eq($s['method'], $p['suggested_method']);
    } else {
        assert_true($p['suggested_method'] === null);
    }
});

test('AC-LST-02 負數、0 元、小數價格、錯誤 ISBN、未勾正版聲明、未勾版次確認、未填版次都被拒絕', function () {
    $seller = make_user();
    $c = login_as($seller);
    $isbn = lst_isbn();
    $cases = [
        [['price' => '-100'], '售價必須是 1 到 100,000 之間的整數'],
        [['price' => '0'], '售價必須是 1 到 100,000 之間的整數'],
        [['price' => '99.5'], '售價必須是 1 到 100,000 之間的整數'],
        [['price' => 'abc'], '售價必須是 1 到 100,000 之間的整數'],
        [['original_price' => '-1'], '原價必須是'],
        [['isbn' => substr($isbn, 0, 12) . (((int)$isbn[12] + 1) % 10)], 'ISBN 格式錯誤'],
        [['isbn' => '12345'], 'ISBN 格式錯誤'],
        [['isbn' => ''], '請輸入 ISBN'],
        [['genuine' => null], '正版聲明'],
        [['edition_confirmed' => null], '請確認 ISBN 與版次正確'],
        [['edition' => ''], '請填寫版次'],
        [['title' => ''], '請填寫書名'],
        [['condition_grade' => 'mint'], '請選擇書況'],
        [['trade_methods' => null], '請至少選擇一種交易方式'],
    ];
    foreach ($cases as [$over, $msg]) {
        $before = (int)db_value('SELECT COUNT(*) FROM products WHERE seller_id = ?', [(int)$seller['id']]);
        $c->post('sell.php', lst_sell_form($isbn, $over));
        assert_status(200, $c);
        assert_contains($msg, $c->body, json_encode($over, JSON_UNESCAPED_UNICODE) . ' 應顯示錯誤');
        assert_contains('sell.php', $c->url);
        assert_eq($before, (int)db_value('SELECT COUNT(*) FROM products WHERE seller_id = ?', [(int)$seller['id']]), json_encode($over, JSON_UNESCAPED_UNICODE) . ' 不應建立商品');
    }
    // 錯誤時表單內容保留
    $c->post('sell.php', lst_sell_form($isbn, ['price' => '-5', 'title' => '保留的書名']));
    assert_contains('value="保留的書名"', $c->body);
});

test('AC-LST-03 自動帶入的書目：來源與封面由伺服器依快取決定，商品頁顯示 ISBN-13／ISBN-10、版次、書目來源', function () {
    $seller = make_user();
    $c = login_as($seller);
    $isbn = lst_isbn();
    $book = lst_cache($isbn);
    $id = lst_sell($c, lst_sell_form($isbn, [
        'title' => $book['title'], 'authors' => $book['authors'], 'publisher' => $book['publisher'], 'edition' => '10th Edition',
    ]));
    $p = db_one('SELECT * FROM products WHERE id = ?', [$id]);
    assert_eq('google', $p['data_source']);
    assert_eq($book['cover_url'], $p['cover_url']);

    $anon = new TestClient();
    $anon->get('listing.php', ['id' => $id]);
    assert_status(200, $anon);
    assert_contains($isbn, $anon->body, '應顯示 ISBN-13');
    assert_contains((string)isbn13_to_10($isbn), $anon->body, '應顯示 ISBN-10');
    assert_contains('10th Edition', $anon->body, '應顯示版次');
    assert_contains('Google Books', $anon->body, '應標示書目來源');
    assert_contains(e($book['cover_url']), $anon->body, '應顯示封面');
    assert_contains('report.php?type=product&amp;id=' . $id, $anon->body, '應有檢舉按鈕');
});

test('AC-LST-04 賣家修改書名則來源記為手動；前端偽造的封面與來源被忽略；可取消顯示錯誤封面', function () {
    $seller = make_user();
    $c = login_as($seller);
    $isbn = lst_isbn();
    $book = lst_cache($isbn, ['source' => 'openlibrary', 'cover_url' => 'https://covers.openlibrary.org/b/id/1-M.jpg']);
    $id = lst_sell($c, lst_sell_form($isbn, [
        'title' => $book['title'] . '（中譯本）', 'authors' => $book['authors'],
        'cover_url' => 'https://evil.example/fake.jpg', 'data_source' => 'google',
    ]));
    $p = db_one('SELECT * FROM products WHERE id = ?', [$id]);
    assert_eq('manual', $p['data_source'], '改了書名應記為手動');
    assert_eq($book['cover_url'], $p['cover_url'], '封面只能來自 isbn_cache');
    $c->get('listing.php', ['id' => $id]);
    assert_contains('賣家手動填寫', $c->body);
    assert_not_contains('evil.example', $c->body);

    $id2 = lst_sell($c, lst_sell_form($isbn, ['title' => $book['title'], 'authors' => $book['authors'], 'show_cover' => null]));
    $p2 = db_one('SELECT * FROM products WHERE id = ?', [$id2]);
    assert_eq('openlibrary', $p2['data_source']);
    assert_true($p2['cover_url'] === null, '取消勾選封面時不顯示封面');
});

test('AC-LST-05 輸入同一 ISBN，出現多個購買選項及價格（ISBN-10／含連字號也能精確比對）', function () {
    $isbn = lst_isbn();
    $a = make_user(['nickname' => '賣家甲']);
    $b = make_user(['nickname' => '賣家乙']);
    $pa = make_product((int)$a['id'], ['isbn13' => $isbn, 'title' => '同一本書', 'price' => 250, 'condition_grade' => 'like_new']);
    $pb = make_product((int)$b['id'], ['isbn13' => $isbn, 'title' => '同一本書', 'price' => 380, 'condition_grade' => 'fair']);
    $removed = make_product((int)$b['id'], ['isbn13' => $isbn, 'title' => '同一本書', 'price' => 99, 'status' => 'removed']);

    $c = new TestClient();
    $c->get('search.php', ['q' => $isbn]);
    assert_status(200, $c);
    assert_contains('共 2 位賣家', $c->body);
    assert_contains('NT$ 250–380', $c->body, '應顯示價格區間');
    assert_contains(lst_link((int)$pa['id']), $c->body);
    assert_contains(lst_link((int)$pb['id']), $c->body);
    assert_not_contains(lst_link((int)$removed['id']), $c->body);

    $isbn10 = (string)isbn13_to_10($isbn);
    $hyphen = substr($isbn10, 0, 3) . '-' . substr($isbn10, 3, 4) . '-' . substr($isbn10, 7);
    $c->get('search.php', ['q' => $hyphen]);
    assert_contains('共 2 位賣家', $c->body, 'ISBN-10 含連字號也應找到');

    // 商品頁下方列出同一 ISBN 的其他賣家
    $c->get('listing.php', ['id' => (int)$pa['id']]);
    assert_contains('同一 ISBN 的其他賣家', $c->body);
    assert_contains('賣家乙', $c->body);
    assert_contains('NT$ 380', $c->body);
    assert_not_contains(lst_link((int)$removed['id']), $c->body);
});

test('AC-LST-06 搜尋與首頁不顯示已下架、違規下架、交易中、已售出及被封鎖賣家的商品', function () {
    $kw = '隱藏測試' . bin2hex(random_bytes(3));
    $seller = make_user();
    $blocked = make_user();
    $visible = make_product((int)$seller['id'], ['title' => $kw . ' 正常']);
    $hidden = [];
    foreach (['removed', 'taken_down', 'reserved', 'sold'] as $st) {
        $hidden[$st] = make_product((int)$seller['id'], ['title' => $kw . ' ' . $st, 'status' => $st]);
    }
    $hidden['blocked'] = make_product((int)$blocked['id'], ['title' => $kw . ' 封鎖']);
    db_exec("UPDATE users SET status = 'blocked' WHERE id = ?", [(int)$blocked['id']]);

    $c = new TestClient();
    $c->get('search.php', ['q' => $kw]);
    assert_contains(lst_link((int)$visible['id']), $c->body);
    assert_contains('共 1 筆', $c->body);
    foreach ($hidden as $st => $p) {
        assert_not_contains(lst_link((int)$p['id']), $c->body, "{$st} 不應出現在搜尋結果");
    }
    $c->get('index.php');
    assert_status(200, $c);
    assert_contains(lst_link((int)$visible['id']), $c->body);
    foreach ($hidden as $st => $p) {
        assert_not_contains(lst_link((int)$p['id']), $c->body, "{$st} 不應出現在首頁");
    }
});

test('AC-LST-07 已下架／違規下架商品頁一般人 404，賣家本人與管理員可看；賣家被封鎖時一般人 404', function () {
    $seller = make_user();
    $other = make_user();
    $admin = make_admin();
    $removed = make_product((int)$seller['id'], ['status' => 'removed']);
    $taken = make_product((int)$seller['id'], ['status' => 'taken_down']);
    $anon = new TestClient();
    $co = login_as($other);
    $cs = login_as($seller);
    $ca = login_as($admin);
    foreach ([$removed, $taken] as $p) {
        $anon->get('listing.php', ['id' => (int)$p['id']]);
        assert_status(404, $anon, $p['status'] . ' 對訪客應 404');
        $co->get('listing.php', ['id' => (int)$p['id']]);
        assert_status(404, $co, $p['status'] . ' 對其他會員應 404');
        $cs->get('listing.php', ['id' => (int)$p['id']]);
        assert_status(200, $cs, '賣家本人可看');
        $ca->get('listing.php', ['id' => (int)$p['id']]);
        assert_status(200, $ca, '管理員可看');
    }
    $cs->get('listing.php', ['id' => (int)$taken['id']]);
    assert_contains('appeal.php?type=takedown&amp;related_id=' . (int)$taken['id'], $cs->body, '違規下架應提供申訴入口');

    $bs = make_user();
    $bp = make_product((int)$bs['id']);
    db_exec("UPDATE users SET status = 'blocked' WHERE id = ?", [(int)$bs['id']]);
    $anon->get('listing.php', ['id' => (int)$bp['id']]);
    assert_status(404, $anon, '被封鎖賣家的商品對一般人應 404');
    $ca->get('listing.php', ['id' => (int)$bp['id']]);
    assert_status(200, $ca);
    $anon->get('listing.php', ['id' => 999999]);
    assert_status(404, $anon);
    $anon->get('listing.php', ['id' => 'abc']);
    assert_status(404, $anon);
});

test('AC-LST-08 非賣家不能編輯、下架、重新上架別人的商品（403），未登入導向登入頁', function () {
    $seller = make_user();
    $p = make_product((int)$seller['id'], ['price' => 300]);
    $other = make_user();
    $c = login_as($other);
    $c->get('listing-edit.php', ['id' => (int)$p['id']]);
    assert_status(403, $c);
    $c->post('listing-edit.php?id=' . (int)$p['id'], array_merge(lst_sell_form($p['isbn13'], ['price' => '1']), ['action' => 'save']));
    assert_status(403, $c);
    $c->post('listing-edit.php?id=' . (int)$p['id'], ['action' => 'remove']);
    assert_status(403, $c);
    $row = db_one('SELECT * FROM products WHERE id = ?', [(int)$p['id']]);
    assert_eq(300, (int)$row['price'], '價格不應被改');
    assert_eq('available', $row['status'], '狀態不應被改');

    $anon = new TestClient();
    $anon->get('listing-edit.php', ['id' => (int)$p['id']]);
    assert_contains('login.php', $anon->url);
    $c->get('listing-edit.php', ['id' => 999999]);
    assert_status(404, $c);
});

test('AC-LST-09 賣家可編輯 ISBN 以外的欄位；改書名後來源變手動；交易中／已售出／違規下架不可編輯', function () {
    $seller = make_user();
    $c = login_as($seller);
    $p = make_product((int)$seller['id'], ['data_source' => 'google', 'title' => 'Original Title', 'authors' => 'Someone']);
    $c->get('listing-edit.php', ['id' => (int)$p['id']]);
    assert_status(200, $c);
    assert_contains('value="Original Title"', $c->body);
    $form = lst_sell_form('9780000000002', ['title' => 'Original Title', 'authors' => 'Someone', 'price' => '420', 'edition' => '第 4 版', 'genuine' => null, 'edition_confirmed' => null]);
    $c->post('listing-edit.php?id=' . (int)$p['id'], $form + ['action' => 'save']);
    assert_contains('listing.php?id=' . (int)$p['id'], $c->url, '儲存後應回到商品頁');
    $row = db_one('SELECT * FROM products WHERE id = ?', [(int)$p['id']]);
    assert_eq(420, (int)$row['price']);
    assert_eq('第 4 版', $row['edition']);
    assert_eq($p['isbn13'], $row['isbn13'], 'ISBN 不可被修改');
    assert_eq('google', $row['data_source'], '書名作者沒改時來源不變');

    $c->post('listing-edit.php?id=' . (int)$p['id'], array_merge($form, ['title' => '改過的書名', 'action' => 'save']));
    assert_eq('manual', db_value('SELECT data_source FROM products WHERE id = ?', [(int)$p['id']]));

    $c->post('listing-edit.php?id=' . (int)$p['id'], array_merge($form, ['price' => '-1', 'action' => 'save']));
    assert_contains('售價必須是', $c->body, '編輯時同樣驗證價格');

    foreach (['reserved', 'sold', 'taken_down'] as $st) {
        db_exec('UPDATE products SET status = ?, price = 420 WHERE id = ?', [$st, (int)$p['id']]);
        $c->post('listing-edit.php?id=' . (int)$p['id'], array_merge($form, ['price' => '111', 'action' => 'save']));
        assert_eq(420, (int)db_value('SELECT price FROM products WHERE id = ?', [(int)$p['id']]), "{$st} 不應可編輯");
        $c->get('listing-edit.php', ['id' => (int)$p['id']]);
        assert_contains('不能編輯', $c->body);
        $c->post('listing-edit.php?id=' . (int)$p['id'], ['action' => 'remove']);
        $c->post('listing-edit.php?id=' . (int)$p['id'], ['action' => 'relist']);
        assert_eq($st, db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]), "{$st} 不可自行下架或重新上架");
    }
});

test('AC-LST-10 賣家下架（同時取消待確認訂單並通知買家）與重新上架（觸發願望清單通知）', function () {
    $seller = make_user();
    $buyer = make_user();
    $orderer = make_user();
    $c = login_as($seller);
    $isbn = lst_isbn();
    $p = make_product((int)$seller['id'], ['isbn13' => $isbn, 'title' => '下架測試書']);
    db_insert('INSERT INTO wishlists (user_id, isbn13, title_hint) VALUES (?, ?, ?)', [(int)$buyer['id'], $isbn, '下架測試書']);
    $order = make_order($p, (int)$orderer['id'], 'pending');
    $done = make_order($p, (int)$orderer['id'], 'cancelled');

    $c->post('listing-edit.php?id=' . (int)$p['id'], ['action' => 'remove']);
    assert_eq('removed', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    assert_contains('已下架', $c->body);
    assert_contains('已取消 1 筆待確認的訂單', $c->body);
    $o = db_one('SELECT * FROM orders WHERE id = ?', [(int)$order['id']]);
    assert_eq('cancelled', $o['status'], '下架時應取消待確認訂單');
    assert_eq((int)$seller['id'], (int)$o['cancelled_by']);
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'order_cancelled'", [(int)$orderer['id']]), '應通知買家訂單取消');
    assert_eq('cancelled', db_value('SELECT status FROM orders WHERE id = ?', [(int)$done['id']]));
    $anon = new TestClient();
    $anon->get('search.php', ['q' => $isbn]);
    assert_not_contains(lst_link((int)$p['id']), $anon->body);

    $c->get('my-listings.php');
    assert_contains('已下架', $c->body);
    assert_contains('下架測試書', $c->body);

    $c->post('listing-edit.php?id=' . (int)$p['id'], ['action' => 'relist']);
    assert_eq('available', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    $n = lst_wish_notifications((int)$buyer['id']);
    assert_eq(1, count($n), '重新上架應通知願望清單相符者');
    assert_eq('listing.php?id=' . (int)$p['id'], $n[0]['link']);
    $anon->get('search.php', ['q' => $isbn]);
    assert_contains(lst_link((int)$p['id']), $anon->body);
});

test('AC-LST-11 XSS 字串在商品頁、搜尋、首頁、我的上架都被跳脫', function () {
    $seller = make_user();
    $c = login_as($seller);
    $xss = '<script>alert("x")</script>';
    $img = '<img src=x onerror=alert(1)>';
    $id = lst_sell($c, lst_sell_form(lst_isbn(), [
        'title' => 'XSS' . $xss, 'authors' => $img, 'description' => $img . "\n第二行", 'course_name' => $xss, 'meetup_location' => $img, 'edition' => $img,
    ]));
    foreach (['listing.php?id=' . $id, 'search.php?q=XSS', 'index.php', 'my-listings.php', 'listing-edit.php?id=' . $id] as $page) {
        $c->get($page);
        assert_status(200, $c, $page);
        assert_not_contains($xss, $c->body, "{$page} 不可輸出未跳脫的 script");
        assert_not_contains('<img src=x', $c->body, "{$page} 不可輸出未跳脫的 img");
    }
    $c->get('listing.php?id=' . $id);
    assert_contains('&lt;script&gt;', $c->body);
});

test('AC-LST-12 缺少 CSRF token 的上架被拒絕（419）', function () {
    $seller = make_user();
    $c = login_as($seller);
    $before = (int)db_value('SELECT COUNT(*) FROM products');
    $c->post('sell.php', lst_sell_form(lst_isbn()), true, false);
    assert_status(419, $c);
    $c->post('sell.php', lst_sell_form(lst_isbn()) + ['_csrf' => 'forged']);
    assert_status(419, $c);
    assert_eq($before, (int)db_value('SELECT COUNT(*) FROM products'));
    $anon = new TestClient();
    $anon->get('sell.php');
    assert_contains('login.php', $anon->url, '未登入不能上架');
});

test('AC-LST-13 沒有 JS 時按「查詢書目」由伺服器端帶入並重新顯示表單（不建立商品）', function () {
    $seller = make_user();
    $c = login_as($seller);
    $isbn = lst_isbn();
    $book = lst_cache($isbn, ['title' => '計算機概論（第十版）', 'authors' => '林大同', 'publisher' => '全華圖書', 'source' => 'google']);
    $before = (int)db_value('SELECT COUNT(*) FROM products');
    $c->post('sell.php', ['isbn' => (string)isbn13_to_10($isbn), 'action' => 'lookup', 'title' => '', 'price' => '200']);
    assert_status(200, $c);
    assert_contains('value="計算機概論（第十版）"', $c->body);
    assert_contains('value="全華圖書"', $c->body);
    assert_contains('value="' . $isbn . '"', $c->body, 'ISBN 應正規化為 13 碼');
    assert_contains('value="200"', $c->body, '其他欄位應保留');
    assert_contains('Google Books', $c->body);
    assert_contains(e($book['cover_url']), $c->body, '應顯示封面預覽');
    assert_eq($before, (int)db_value('SELECT COUNT(*) FROM products'));

    $none = lst_isbn();
    lst_cache($none, ['found' => 0, 'title' => '', 'authors' => '', 'publisher' => '', 'published_date' => '', 'cover_url' => null, 'source' => 'none']);
    $c->post('sell.php', ['isbn' => $none, 'action' => 'lookup']);
    assert_contains('查無書目資料，請手動填寫', $c->body);
    $c->post('sell.php', ['isbn' => '978123', 'action' => 'lookup']);
    assert_contains('ISBN 格式錯誤', $c->body);
});

test('AC-LST-14 搜尋篩選：課程、教授、學校、書況、價格區間、交易方式、排序與 LIKE 特殊字元', function () {
    $course = '篩選課' . bin2hex(random_bytes(3));
    $s = make_user();
    $p1 = make_product((int)$s['id'], ['course_name' => $course, 'professor' => '林教授', 'price' => 500, 'condition_grade' => 'like_new', 'school' => '甲大學', 'trade_methods' => 'meetup']);
    $p2 = make_product((int)$s['id'], ['course_name' => $course, 'professor' => '林教授', 'price' => 100, 'condition_grade' => 'good', 'school' => '乙大學', 'trade_methods' => 'shipping']);
    $p3 = make_product((int)$s['id'], ['course_name' => $course, 'professor' => '張教授', 'price' => 300, 'condition_grade' => 'good', 'school' => '甲大學', 'trade_methods' => 'meetup,shipping']);
    $ids = fn(TestClient $c) => array_values(array_filter([(int)$p1['id'], (int)$p2['id'], (int)$p3['id']], fn($id) => str_contains($c->body, lst_link($id))));

    $c = new TestClient();
    $c->get('search.php', ['course' => $course, 'sort' => 'price_asc']);
    $pos = array_map(fn($p) => strpos($c->body, lst_link((int)$p['id'])), [$p2, $p3, $p1]);
    assert_true($pos[0] !== false && $pos[0] < $pos[1] && $pos[1] < $pos[2], '價格低到高排序錯誤');
    $c->get('search.php', ['course' => $course, 'sort' => 'price_desc']);
    assert_true(strpos($c->body, lst_link((int)$p1['id'])) < strpos($c->body, lst_link((int)$p2['id'])), '價格高到低排序錯誤');
    $c->get('search.php', ['course' => $course, 'sort' => 'id; DROP TABLE products']);
    assert_status(200, $c, '非白名單排序應回到預設');

    $c->get('search.php', ['course' => $course, 'professor' => '林']);
    assert_eq([(int)$p1['id'], (int)$p2['id']], $ids($c), '教授篩選');
    $c->get('search.php', ['course' => $course, 'school' => '甲大學']);
    assert_eq([(int)$p1['id'], (int)$p3['id']], $ids($c), '學校篩選');
    $c->get('search.php', ['course' => $course, 'condition' => 'good']);
    assert_eq([(int)$p2['id'], (int)$p3['id']], $ids($c), '書況篩選');
    $c->get('search.php', ['course' => $course, 'min_price' => '200', 'max_price' => '400']);
    assert_eq([(int)$p3['id']], $ids($c), '價格區間篩選');
    $c->get('search.php', ['course' => $course, 'trade' => 'shipping']);
    assert_eq([(int)$p2['id'], (int)$p3['id']], $ids($c), '交易方式篩選');
    $c->get('search.php', ['course' => $course, 'q' => '%']);
    assert_eq([], $ids($c), '% 應被當成一般字元');
    assert_contains('找不到符合條件', $c->body);
    assert_contains('wishlist.php', $c->body, '沒有結果時提示加入願望清單');
});

test('AC-LST-15 商品頁按鈕：訪客看到登入後購買；會員看到下單、檢舉、加入願望清單；賣家看到編輯與下架；顯示賣家平均評價（不含隱藏評價）', function () {
    $seller = make_user(['nickname' => '評價賣家']);
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o1 = make_order($p, (int)$buyer['id'], 'completed');
    $o2 = make_order($p, (int)$buyer['id'], 'cancelled');
    db_insert("INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment) VALUES (?, ?, ?, 'buyer', 4, '不錯')", [(int)$o1['id'], (int)$buyer['id'], (int)$seller['id']]);
    db_insert("INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment, is_hidden) VALUES (?, ?, ?, 'buyer', 1, '報復', 1)", [(int)$o2['id'], (int)$buyer['id'], (int)$seller['id']]);

    $anon = new TestClient();
    $anon->get('listing.php', ['id' => (int)$p['id']]);
    assert_contains('登入後購買', $anon->body);
    assert_not_contains('order-new.php', $anon->body);
    assert_contains('user.php?id=' . (int)$seller['id'], $anon->body, '賣家暱稱應連到公開個人頁');
    assert_contains('4.0 分（1 則評價）', $anon->body, '平均評價不含隱藏評價');

    $cb = login_as($buyer);
    $cb->get('listing.php', ['id' => (int)$p['id']]);
    assert_contains('order-new.php?product_id=' . (int)$p['id'], $cb->body);
    assert_contains('report.php?type=product&amp;id=' . (int)$p['id'], $cb->body);
    assert_contains('加入願望清單', $cb->body);
    assert_not_contains('listing-edit.php', $cb->body);

    $cs = login_as($seller);
    $cs->get('listing.php', ['id' => (int)$p['id']]);
    assert_not_contains('order-new.php', $cs->body, '賣家不能買自己的書');
    assert_contains('listing-edit.php?id=' . (int)$p['id'], $cs->body);
    assert_contains('下架', $cs->body);

    db_exec("UPDATE products SET status = 'reserved' WHERE id = ?", [(int)$p['id']]);
    $cb->get('listing.php', ['id' => (int)$p['id']]);
    assert_status(200, $cb);
    assert_not_contains('order-new.php', $cb->body, '交易中商品不能再下單');
    assert_contains('交易中', $cb->body);
});

test('AC-WSH-01 願望清單以 ISBN 媒合：新上架時產生站內通知（含書名、價格與商品連結）', function () {
    $isbn = lst_isbn();
    $buyer = make_user();
    $cb = login_as($buyer);
    $cb->post('wishlist.php', ['action' => 'add', 'isbn' => $isbn, 'title_hint' => '想買的作業系統']);
    assert_contains('已加入願望清單', $cb->body);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM wishlists WHERE user_id = ? AND isbn13 = ?', [(int)$buyer['id'], $isbn]));

    $seller = make_user();
    $cs = login_as($seller);
    $id = lst_sell($cs, lst_sell_form($isbn, ['title' => '作業系統（第九版）', 'price' => '420']));
    assert_contains('已通知 1 位', $cs->body);
    $n = lst_wish_notifications((int)$buyer['id']);
    assert_eq(1, count($n));
    assert_eq('listing.php?id=' . $id, $n[0]['link']);
    assert_contains('你的願望清單「想買的作業系統」有新上架：作業系統（第九版）（NT$420）', $n[0]['message']);
    $cb->get('notifications.php');
    assert_contains('作業系統（第九版）', $cb->body);
});

test('AC-WSH-02 願望清單以「課程＋教授」媒合；只有課程相同但教授不同不通知', function () {
    $course = '課程媒合' . bin2hex(random_bytes(3));
    $buyer = make_user();
    $cb = login_as($buyer);
    $cb->post('wishlist.php', ['action' => 'add', 'course_name' => $course, 'professor' => '黃教授']);
    assert_contains('已加入願望清單', $cb->body);

    $seller = make_user();
    $cs = login_as($seller);
    lst_sell($cs, lst_sell_form(lst_isbn(), ['course_name' => $course, 'professor' => '李教授']));
    assert_eq(0, count(lst_wish_notifications((int)$buyer['id'])), '教授不同不應通知');
    $id = lst_sell($cs, lst_sell_form(lst_isbn(), ['course_name' => $course, 'professor' => '黃教授', 'title' => '課程指定用書']));
    $n = lst_wish_notifications((int)$buyer['id']);
    assert_eq(1, count($n), '課程與教授相同應通知');
    assert_eq('listing.php?id=' . $id, $n[0]['link']);
    assert_contains($course . '／黃教授', $n[0]['message']);
});

test('AC-WSH-03 超過最高價格不通知、不通知賣家本人與被封鎖者、同一人多筆願望只通知一次', function () {
    $isbn = lst_isbn();
    $course = '去重課' . bin2hex(random_bytes(3));
    $seller = make_user();
    $cheap = make_user();
    $multi = make_user();
    $blocked = make_user(['status' => 'blocked']);
    db_insert('INSERT INTO wishlists (user_id, isbn13, max_price) VALUES (?, ?, ?)', [(int)$cheap['id'], $isbn, 200]);
    db_insert('INSERT INTO wishlists (user_id, isbn13) VALUES (?, ?)', [(int)$multi['id'], $isbn]);
    db_insert('INSERT INTO wishlists (user_id, course_name, professor) VALUES (?, ?, ?)', [(int)$multi['id'], $course, '周教授']);
    db_insert('INSERT INTO wishlists (user_id, isbn13) VALUES (?, ?)', [(int)$seller['id'], $isbn]);
    db_insert('INSERT INTO wishlists (user_id, isbn13) VALUES (?, ?)', [(int)$blocked['id'], $isbn]);

    $cs = login_as($seller);
    lst_sell($cs, lst_sell_form($isbn, ['price' => '300', 'course_name' => $course, 'professor' => '周教授']));
    assert_eq(0, count(lst_wish_notifications((int)$cheap['id'])), '售價 300 超過 max_price 200 不應通知');
    assert_eq(1, count(lst_wish_notifications((int)$multi['id'])), '同一人只通知一次');
    assert_eq(0, count(lst_wish_notifications((int)$seller['id'])), '不通知賣家本人');
    assert_eq(0, count(lst_wish_notifications((int)$blocked['id'])), '不通知被封鎖者');

    lst_sell($cs, lst_sell_form($isbn, ['price' => '200']));
    assert_eq(1, count(lst_wish_notifications((int)$cheap['id'])), '售價等於 max_price 應通知');
});

test('AC-WSH-04 願望清單：ISBN 或課程＋教授至少填一項、格式檢查、新增時列出已上架商品、只能刪除自己的', function () {
    $buyer = make_user();
    $c = login_as($buyer);
    $c->post('wishlist.php', ['action' => 'add']);
    assert_contains('至少一項', $c->body);
    $c->post('wishlist.php', ['action' => 'add', 'course_name' => '只有課程']);
    assert_contains('至少一項', $c->body, '只填課程不填教授應被拒');
    $c->post('wishlist.php', ['action' => 'add', 'isbn' => '9789999999999']);
    assert_contains('ISBN 格式錯誤', $c->body);
    $c->post('wishlist.php', ['action' => 'add', 'isbn' => lst_isbn(), 'max_price' => '-10']);
    assert_contains('最高價格必須是', $c->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM wishlists WHERE user_id = ?', [(int)$buyer['id']]));

    $isbn = lst_isbn();
    $seller = make_user();
    $p = make_product((int)$seller['id'], ['isbn13' => $isbn, 'title' => '已經有人在賣', 'price' => 280]);
    $c->post('wishlist.php', ['action' => 'add', 'isbn' => $isbn]);
    assert_contains('目前已有 1 筆符合', $c->body);
    assert_contains(lst_link((int)$p['id']), $c->body, '新增時直接列出符合的商品');
    $wish = db_one('SELECT * FROM wishlists WHERE user_id = ? AND isbn13 = ?', [(int)$buyer['id'], $isbn]);
    assert_true($wish !== null);
    $c->get('wishlist.php');
    assert_contains('目前 1 筆符合', $c->body);

    // 重複新增不產生第二筆
    $c->post('wishlist.php', ['action' => 'add', 'isbn' => $isbn]);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM wishlists WHERE user_id = ? AND isbn13 = ?', [(int)$buyer['id'], $isbn]));

    $other = make_user();
    $co = login_as($other);
    $co->post('wishlist.php', ['action' => 'delete', 'id' => (string)$wish['id']]);
    assert_status(404, $co);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM wishlists WHERE id = ?', [(int)$wish['id']]), '不能刪別人的願望');
    $co->get('wishlist.php');
    assert_not_contains('wish-' . (int)$wish['id'], $co->body, '看不到別人的願望');

    $c->post('wishlist.php', ['action' => 'delete', 'id' => (string)$wish['id']]);
    assert_contains('已從願望清單移除', $c->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM wishlists WHERE id = ?', [(int)$wish['id']]));

    // 商品頁的「加入願望清單」
    $c->post('wishlist.php', ['action' => 'add', 'isbn' => $isbn, 'title_hint' => '已經有人在賣']);
    $c->get('listing.php', ['id' => (int)$p['id']]);
    assert_contains('已在願望清單', $c->body);
});

test('AC-ISBN-01 api/isbn.php：未登入 401、格式錯誤 400、回傳快取的書目（http 封面轉 https）', function () {
    $anon = new TestClient();
    $r = $anon->json('GET', 'api/isbn.php', ['isbn' => lst_isbn()]);
    assert_status(401, $anon);
    assert_eq(false, $r['ok'] ?? null);

    $u = make_user();
    $c = login_as($u);
    foreach (['abc', '12345', '9789999999999', ''] as $bad) {
        $r = $c->json('GET', 'api/isbn.php', ['isbn' => $bad]);
        assert_status(400, $c, "「{$bad}」應回 400");
        assert_eq(['ok' => false, 'error' => 'ISBN 格式錯誤'], $r);
    }

    $isbn = lst_isbn();
    lst_cache($isbn, ['title' => '經濟學原理', 'authors' => 'N. Gregory Mankiw', 'source' => 'openlibrary', 'cover_url' => 'http://covers.openlibrary.org/b/id/123-M.jpg']);
    $r = $c->json('GET', 'api/isbn.php', ['isbn' => (string)isbn13_to_10($isbn)]);
    assert_status(200, $c);
    assert_eq(true, $r['ok'] ?? null);
    assert_eq($isbn, $r['book']['isbn13']);
    assert_eq('經濟學原理', $r['book']['title']);
    assert_eq('N. Gregory Mankiw', $r['book']['authors']);
    assert_eq('openlibrary', $r['book']['source']);
    assert_eq('https://covers.openlibrary.org/b/id/123-M.jpg', $r['book']['cover_url'], '封面網址應轉為 https');
    foreach (['isbn13', 'title', 'authors', 'publisher', 'published_date', 'cover_url', 'source'] as $k) {
        assert_true(array_key_exists($k, $r['book']), "book 應包含 {$k}");
    }
});

test('AC-ISBN-02 7 天內查無的快取直接回傳「查無書目資料，請手動填寫」，不再打外部 API', function () {
    $u = make_user();
    $c = login_as($u);
    $isbn = lst_isbn();
    lst_cache($isbn, ['found' => 0, 'title' => '', 'authors' => '', 'publisher' => '', 'published_date' => '', 'cover_url' => null, 'source' => 'none']);
    $t0 = microtime(true);
    $r = $c->json('GET', 'api/isbn.php', ['isbn' => $isbn]);
    assert_status(200, $c);
    assert_eq(false, $r['ok']);
    assert_eq('查無書目資料，請手動填寫', $r['error']);
    assert_true(isbn_lookup($isbn) === null);
    assert_true(microtime(true) - $t0 < 4, '應直接使用快取');
});

test('AC-ISBN-03 書目 API 中斷時回傳 null 但不寫入「查無」快取；快取命中直接回傳', function () {
    $isbn = lst_isbn();
    $dead = rtrim((string)getenv('TEST_BASE_URL'), '/') . '/__no_such_api__?isbn={isbn}';
    putenv('ISBN_GOOGLE_URL=' . $dead);
    putenv('ISBN_OPENLIBRARY_URL=' . $dead);
    try {
        $r = isbn_lookup_detail($isbn);
        assert_eq('error', $r['status'], 'API 回應錯誤應視為中斷');
        assert_true($r['book'] === null);
        assert_true(isbn_lookup($isbn) === null);
        assert_eq(0, (int)db_value('SELECT COUNT(*) FROM isbn_cache WHERE isbn13 = ?', [$isbn]), 'API 中斷 ≠ 查無，不應寫入快取');
    } finally {
        putenv('ISBN_GOOGLE_URL');
        putenv('ISBN_OPENLIBRARY_URL');
    }
    // 上架不受書目 API 中斷影響（伺服器端只讀快取）
    $seller = make_user();
    $c = login_as($seller);
    $id = lst_sell($c, lst_sell_form($isbn));
    assert_eq('manual', db_value('SELECT data_source FROM products WHERE id = ?', [$id]));

    $hit = lst_isbn();
    lst_cache($hit, ['title' => 'Cached Book']);
    $b = isbn_lookup($hit);
    assert_eq('Cached Book', $b['title'] ?? null);
    assert_eq('google', $b['source']);
    assert_true(isbn_lookup('not-an-isbn') === null);
    assert_eq('https://books.google.com/x.jpg', isbn_https('http://books.google.com/x.jpg'));
    assert_true(isbn_https('javascript:alert(1)') === null);
    // 中文書但書目資料庫回傳拼音書名 → 提醒賣家修正（A8：書目帶入錯誤）
    assert_true(isbn_title_needs_review('9789571447759', 'Kuai ji xue'));
    assert_false(isbn_title_needs_review('9789571447759', '會計學'));
    assert_false(isbn_title_needs_review('9780133970777', 'Fundamentals of Database Systems'));
});

test('AC-LST-16 首頁顯示最新上架、熱門課程、最新共筆與快速連結；我的上架依狀態分組', function () {
    $course = '熱門課' . bin2hex(random_bytes(3));
    $s = make_user();
    $p = make_product((int)$s['id'], ['course_name' => $course, 'professor' => '吳教授', 'title' => '首頁最新書']);
    make_product((int)$s['id'], ['course_name' => $course, 'professor' => '吳教授', 'status' => 'removed', 'title' => '首頁下架書']);
    $noteTitle = '首頁共筆' . bin2hex(random_bytes(3));
    $nid = db_insert("INSERT INTO notes (user_id, title, course_name, professor, external_url, status) VALUES (?, ?, ?, ?, 'https://example.com/n', 'active')", [(int)$s['id'], $noteTitle, $course, '吳教授']);
    $hiddenNote = db_insert("INSERT INTO notes (user_id, title, external_url, status) VALUES (?, ?, 'https://example.com/h', 'hidden')", [(int)$s['id'], '被檢舉的共筆']);

    $c = new TestClient();
    $c->get('index.php');
    assert_status(200, $c);
    assert_contains(lst_link((int)$p['id']), $c->body);
    assert_contains($course, $c->body, '熱門課程');
    assert_contains('note.php?id=' . $nid, $c->body, '最新共筆');
    assert_not_contains('note.php?id=' . $hiddenNote . '"', $c->body, '隱藏的共筆不顯示');
    foreach (['sell.php', 'search.php', 'wishlist.php', 'notes.php'] as $link) {
        assert_contains($link, $c->body);
    }

    $cs = login_as($s);
    $cs->get('my-listings.php');
    assert_status(200, $cs);
    assert_contains('首頁最新書', $cs->body);
    assert_contains('首頁下架書', $cs->body);
    assert_true(strpos($cs->body, 'status-available') < strpos($cs->body, 'status-removed'), '依狀態分組');
    $other = make_user();
    $co = login_as($other);
    $co->get('my-listings.php');
    assert_not_contains('首頁最新書', $co->body, '不顯示別人的商品');
});
