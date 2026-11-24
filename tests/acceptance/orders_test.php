<?php
declare(strict_types=1);
// 訂單（下單 → 確認 → 完成／取消、訂單留言）、雙向評價、公開個人頁
// G1 完整流程的「下單（面交／物流）→ 雙向評價」；B6 異常：重複下單、未完成訂單嘗試評價；A8 評價規則；A9 權限／CSRF／XSS

require_once BASE_PATH . '/src/orders.php';
require_once BASE_PATH . '/src/reviews.php';

/** 以買家身分送出下單表單 */
function ordt_place(TestClient $c, array $product, array $data = []): TestClient
{
    return $c->post('order-new.php?product_id=' . (int)$product['id'], array_merge([
        'trade_method'   => 'meetup',
        'payment_method' => 'cash',
        'payment_note'   => '',
        'trade_note'     => '週三中午 12:10 圖書館門口',
        'message'        => '',
    ], $data));
}

/** 下單成功後從導向網址取出訂單 id */
function ordt_order_id_from(TestClient $c): int
{
    if (!preg_match('~order\.php\?id=(\d+)~', $c->url, $m)) {
        fail('下單後應導向 order.php，實際停在 ' . $c->url . snippet($c->body));
    }
    return (int)$m[1];
}

/** 在訂單頁執行動作（confirm / cancel / complete / message） */
function ordt_act(TestClient $c, int $orderId, string $action, array $extra = []): TestClient
{
    return $c->post('order.php?id=' . $orderId, array_merge(['action' => $action], $extra));
}

function ordt_order(int $id): array
{
    return db_one('SELECT * FROM orders WHERE id = ?', [$id]);
}

function ordt_product_status(int $productId): string
{
    return (string)db_value('SELECT status FROM products WHERE id = ?', [$productId]);
}

function ordt_notes(int $userId, string $type): int
{
    return (int)db_value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = ?', [$userId, $type]);
}

function ordt_order_count(int $productId, ?int $buyerId = null): int
{
    return $buyerId === null
        ? (int)db_value('SELECT COUNT(*) FROM orders WHERE product_id = ?', [$productId])
        : (int)db_value('SELECT COUNT(*) FROM orders WHERE product_id = ? AND buyer_id = ?', [$productId, $buyerId]);
}

function ordt_review(int $orderId, int $userId, int $rating, string $comment = ''): TestClient
{
    $c = $GLOBALS['__ordt_clients'][$userId] ?? null;
    if (!$c instanceof TestClient) {
        fail('ordt_review 需要先 login');
    }
    return $c->post('review.php', ['order_id' => $orderId, 'rating' => (string)$rating, 'comment' => $comment]);
}

/** 登入並記下 client（給 ordt_review 用） */
function ordt_login(array $user): TestClient
{
    $c = login_as($user);
    $GLOBALS['__ordt_clients'][(int)$user['id']] = $c;
    return $c;
}

/** 直接寫入一則評價（準備公開頁測試資料） */
function ordt_insert_review(array $order, string $reviewerRole, int $rating, string $comment = '', int $hidden = 0): int
{
    $reviewer = $reviewerRole === 'buyer' ? (int)$order['buyer_id'] : (int)$order['seller_id'];
    $reviewee = $reviewerRole === 'buyer' ? (int)$order['seller_id'] : (int)$order['buyer_id'];
    return db_insert(
        'INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment, is_hidden) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [(int)$order['id'], $reviewer, $reviewee, $reviewerRole, $rating, $comment, $hidden]
    );
}

// ---------------------------------------------------------------- 下單

test('AC-ORD-01 買家以面交下單成功（價格快照、第一則留言），賣家收到通知', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['price' => 350, 'trade_methods' => 'meetup,shipping']);
    $c = login_as($buyer);

    $c->get('order-new.php', ['product_id' => $p['id']]);
    assert_status(200, $c);
    assert_contains('平台不經手金流', $c->body);
    assert_contains('value="meetup"', $c->body);
    assert_contains('value="shipping"', $c->body);
    assert_contains('請勿填寫完整地址', $c->body);

    ordt_place($c, $p, ['message' => '請問可以週三中午面交嗎？']);
    $id = ordt_order_id_from($c);
    assert_contains('已送出訂單', $c->body);
    assert_contains('待確認', $c->body);
    assert_contains('平台不經手金流', $c->body);
    assert_contains('請問可以週三中午面交嗎？', $c->body);

    $o = ordt_order($id);
    assert_eq('pending', $o['status']);
    assert_eq((int)$buyer['id'], (int)$o['buyer_id']);
    assert_eq((int)$seller['id'], (int)$o['seller_id']);
    assert_eq(350, (int)$o['price']);
    assert_eq('meetup', $o['trade_method']);
    assert_eq('cash', $o['payment_method']);
    assert_eq('週三中午 12:10 圖書館門口', $o['trade_note']);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM order_messages WHERE order_id = ? AND sender_id = ?', [$id, (int)$buyer['id']]), '第一則留言應寫入');

    assert_eq(1, ordt_notes((int)$seller['id'], 'order_new'), '賣家應收到 order_new 通知');
    assert_eq('order.php?id=' . $id, db_value("SELECT link FROM notifications WHERE user_id = ? AND type = 'order_new'", [(int)$seller['id']]));

    // 價格為下單當下的快照
    db_exec('UPDATE products SET price = 999 WHERE id = ?', [(int)$p['id']]);
    assert_eq(350, (int)ordt_order($id)['price']);
});

test('AC-ORD-02 買家以物流下單成功，賣家收到通知', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['trade_methods' => 'shipping', 'price' => 280]);
    $c = login_as($buyer);
    $c->get('order-new.php', ['product_id' => $p['id']]);
    assert_not_contains('value="meetup"', $c->body, '只接受物流的商品不應出現面交選項');

    ordt_place($c, $p, ['trade_method' => 'shipping', 'payment_method' => 'cod', 'trade_note' => '7-11 店到店', 'payment_note' => '取貨時付款']);
    $id = ordt_order_id_from($c);
    $o = ordt_order($id);
    assert_eq('shipping', $o['trade_method']);
    assert_eq('cod', $o['payment_method']);
    assert_eq('取貨時付款', $o['payment_note']);
    assert_eq(280, (int)$o['price']);
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_new'));
    assert_contains('物流', $c->body);
    assert_contains('貨到付款', $c->body);
});

test('AC-ORD-03 賣家不能購買自己的商品', function () {
    $seller = make_user();
    $p = make_product((int)$seller['id']);
    $c = login_as($seller);
    $c->get('order-new.php', ['product_id' => $p['id']]);
    assert_status(403, $c);
    assert_contains('不能購買自己上架的商品', $c->body);
    ordt_place($c, $p);
    assert_status(403, $c);
    assert_eq(0, ordt_order_count((int)$p['id']));
});

test('AC-ORD-04 重複下單被拒（待確認／已確認），訂單結束後才能再下單', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $c = login_as($buyer);
    ordt_place($c, $p);
    $id = ordt_order_id_from($c);

    ordt_place($c, $p);
    assert_status(409, $c);
    assert_contains('請勿重複下單', $c->body);
    assert_eq(1, ordt_order_count((int)$p['id'], (int)$buyer['id']));
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_new'), '重複下單不應再通知賣家');

    // 買家取消後可以重新下單
    ordt_act($c, $id, 'cancel', ['reason' => '想再考慮一下']);
    assert_eq('cancelled', ordt_order($id)['status']);
    ordt_place($c, $p);
    $id2 = ordt_order_id_from($c);
    assert_true($id2 !== $id);
    assert_eq(2, ordt_order_count((int)$p['id'], (int)$buyer['id']));

    // 已確認的訂單也算未結束（商品此時是交易中，同樣不能下單）
    db_exec("UPDATE orders SET status = 'confirmed', confirmed_at = NOW() WHERE id = ?", [$id2]);
    ordt_place($c, $p);
    assert_contains('請勿重複下單', $c->body);
    assert_eq(2, ordt_order_count((int)$p['id'], (int)$buyer['id']));
});

test('AC-ORD-05 非上架中商品、停權賣家的商品不能下單', function () {
    $seller = make_user();
    $buyer = make_user();
    $c = login_as($buyer);
    foreach (['reserved' => '交易中', 'sold' => '已售出', 'removed' => '已下架', 'taken_down' => '違規下架'] as $status => $text) {
        $p = make_product((int)$seller['id'], ['status' => $status]);
        $c->get('order-new.php', ['product_id' => $p['id']]);
        assert_contains('無法下單', $c->body, "{$status} 商品");
        assert_not_contains('name="trade_method"', $c->body, "{$status} 商品不應顯示下單表單");
        ordt_place($c, $p);
        assert_status(409, $c);
        assert_contains($text, $c->body);
        assert_eq(0, ordt_order_count((int)$p['id']), "{$status} 商品不應建立訂單");
    }
    $blockedSeller = make_user(['status' => 'blocked']);
    $p = make_product((int)$blockedSeller['id']);
    ordt_place($c, $p);
    assert_contains('賣家帳號已停權', $c->body);
    assert_eq(0, ordt_order_count((int)$p['id']));

    $c->get('order-new.php', ['product_id' => 99999999]);
    assert_status(404, $c);
    // 未登入會被導到登入頁
    $anon = new TestClient();
    $anon->get('order-new.php', ['product_id' => $p['id']]);
    assert_contains('login.php', $anon->url);
});

test('AC-ORD-06 選商品不允許的交易方式、不合法的付款方式被拒', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['trade_methods' => 'meetup']);
    $c = login_as($buyer);
    $c->get('order-new.php', ['product_id' => $p['id']]);
    assert_not_contains('value="shipping"', $c->body);

    ordt_place($c, $p, ['trade_method' => 'shipping', 'payment_method' => 'transfer']);
    assert_contains('請選擇賣家接受的交易方式', $c->body);
    ordt_place($c, $p, ['trade_method' => 'teleport']);
    assert_contains('請選擇賣家接受的交易方式', $c->body);
    ordt_place($c, $p, ['payment_method' => 'bitcoin']);
    assert_contains('請選擇付款方式', $c->body);
    ordt_place($c, $p, ['payment_method' => 'cod']);
    assert_contains('只適用於物流', $c->body);
    ordt_place($c, $p, ['payment_method' => 'other', 'payment_note' => '']);
    assert_contains('請在付款備註說明', $c->body);
    ordt_place($c, $p, ['trade_note' => str_repeat('長', 256)]);
    assert_contains('交易備註不可超過 255 個字', $c->body);
    assert_eq(0, ordt_order_count((int)$p['id']), '驗證失敗不應建立訂單');

    ordt_place($c, $p, ['payment_method' => 'other', 'payment_note' => '面交時以悠遊卡轉帳']);
    $id = ordt_order_id_from($c);
    assert_eq('other', ordt_order($id)['payment_method']);
});

// ---------------------------------------------------------------- 狀態流程

test('AC-ORD-07 賣家確認 → 商品交易中、同商品其他待確認訂單自動取消並通知', function () {
    $seller = make_user();
    $b1 = make_user();
    $b2 = make_user();
    $b3 = make_user();
    $p = make_product((int)$seller['id']);
    $o1 = make_order($p, (int)$b1['id']);
    $o2 = make_order($p, (int)$b2['id']);
    $o3 = make_order($p, (int)$b3['id']);
    $other = make_product((int)$seller['id'], ['title' => '另一本書']);
    $oOther = make_order($other, (int)$b2['id']);

    $cs = login_as($seller);
    $cs->get('order.php', ['id' => $o1['id']]);
    assert_status(200, $cs);
    assert_contains('value="confirm"', $cs->body);
    ordt_act($cs, (int)$o1['id'], 'confirm');
    assert_contains('已確認訂單', $cs->body);
    assert_contains('2 筆其他買家', $cs->body);

    $r1 = ordt_order((int)$o1['id']);
    assert_eq('confirmed', $r1['status']);
    assert_true($r1['confirmed_at'] !== null, '應記錄確認時間');
    assert_eq('reserved', ordt_product_status((int)$p['id']));
    foreach ([$o2, $o3] as $o) {
        $r = ordt_order((int)$o['id']);
        assert_eq('cancelled', $r['status'], "訂單 {$o['id']} 應自動取消");
        assert_eq('賣家已與其他買家成交', $r['cancel_reason']);
        assert_true($r['cancelled_at'] !== null);
    }
    assert_eq('pending', ordt_order((int)$oOther['id'])['status'], '其他商品的訂單不受影響');
    assert_eq(1, ordt_notes((int)$b1['id'], 'order_confirmed'));
    assert_eq(1, ordt_notes((int)$b2['id'], 'order_cancelled'));
    assert_eq(1, ordt_notes((int)$b3['id'], 'order_cancelled'));
    assert_eq(0, ordt_notes((int)$b1['id'], 'order_cancelled'));

    // 已被自動取消的訂單不能再確認（條件式 UPDATE）
    ordt_act($cs, (int)$o2['id'], 'confirm');
    assert_contains('只有「待確認」的訂單可以確認', $cs->body);
    assert_eq('cancelled', ordt_order((int)$o2['id'])['status']);
    // 重複確認同一筆也被拒
    ordt_act($cs, (int)$o1['id'], 'confirm');
    assert_contains('只有「待確認」的訂單可以確認', $cs->body);

    // 交易中的商品不能再被下單
    $b4 = make_user();
    $c4 = login_as($b4);
    ordt_place($c4, $p);
    assert_contains('交易中', $c4->body);
    assert_eq(0, ordt_order_count((int)$p['id'], (int)$b4['id']));
});

test('AC-ORD-08 完成交易 → 商品已售出，成交價寫入 price_records', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['isbn13' => '9789864345106', 'condition_grade' => 'like_new', 'price' => 420]);
    $cb = login_as($buyer);
    $cs = login_as($seller);
    ordt_place($cb, $p, ['trade_method' => 'shipping', 'payment_method' => 'transfer']);
    $id = ordt_order_id_from($cb);

    // 待確認的訂單不能直接完成
    ordt_act($cb, $id, 'complete');
    assert_contains('只有「已確認」的訂單可以完成交易', $cb->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM price_records WHERE order_id = ?', [$id]));

    ordt_act($cs, $id, 'confirm');
    $cb->get('order.php', ['id' => $id]);
    assert_contains('value="complete"', $cb->body);
    ordt_act($cb, $id, 'complete');
    assert_contains('交易已完成', $cb->body);

    $o = ordt_order($id);
    assert_eq('completed', $o['status']);
    assert_true($o['completed_at'] !== null);
    assert_eq('sold', ordt_product_status((int)$p['id']));
    $rec = db_one('SELECT * FROM price_records WHERE order_id = ?', [$id]);
    assert_true($rec !== null, '應寫入成交價紀錄');
    assert_eq('9789864345106', $rec['isbn13']);
    assert_eq(420, (int)$rec['price']);
    assert_eq('like_new', $rec['condition_grade']);
    assert_eq('order', $rec['source']);
    assert_true($rec['sold_at'] !== null);
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_completed'));

    // 不能重複完成、也不能取消已完成的訂單
    ordt_act($cs, $id, 'complete');
    assert_contains('只有「已確認」的訂單可以完成交易', $cs->body);
    ordt_act($cs, $id, 'cancel', ['reason' => '反悔']);
    assert_contains('無法取消', $cs->body);
    assert_eq('completed', ordt_order($id)['status']);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM price_records WHERE order_id = ?', [$id]));
});

test('AC-ORD-09 已確認後取消（需原因）→ 商品回到上架中、通知對方、不寫成交價', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $cb = login_as($buyer);
    $cs = login_as($seller);
    ordt_place($cb, $p);
    $id = ordt_order_id_from($cb);
    ordt_act($cs, $id, 'confirm');
    assert_eq('reserved', ordt_product_status((int)$p['id']));

    ordt_act($cb, $id, 'cancel', ['reason' => '']);
    assert_contains('請填寫取消原因', $cb->body);
    assert_eq('confirmed', ordt_order($id)['status']);

    ordt_act($cb, $id, 'cancel', ['reason' => '臨時有事無法面交']);
    $o = ordt_order($id);
    assert_eq('cancelled', $o['status']);
    assert_eq((int)$buyer['id'], (int)$o['cancelled_by']);
    assert_eq('臨時有事無法面交', $o['cancel_reason']);
    assert_eq('available', ordt_product_status((int)$p['id']));
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_cancelled'));
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM price_records WHERE order_id = ?', [$id]));
    $cb->get('order.php', ['id' => $id]);
    assert_contains('臨時有事無法面交', $cb->body);

    // 商品重新上架後其他買家可以下單
    $b2 = make_user();
    $c2 = login_as($b2);
    ordt_place($c2, $p);
    ordt_order_id_from($c2);
});

test('AC-ORD-10 待確認訂單：賣家婉拒、買家取消（需原因並通知對方）', function () {
    $seller = make_user();
    $b1 = make_user();
    $b2 = make_user();
    $p = make_product((int)$seller['id']);
    $o1 = make_order($p, (int)$b1['id']);
    $o2 = make_order($p, (int)$b2['id']);
    $cs = login_as($seller);
    ordt_act($cs, (int)$o1['id'], 'cancel', ['reason' => '面交時間無法配合']);
    assert_contains('已婉拒', $cs->body);
    $r1 = ordt_order((int)$o1['id']);
    assert_eq('cancelled', $r1['status']);
    assert_eq((int)$seller['id'], (int)$r1['cancelled_by']);
    assert_eq(1, ordt_notes((int)$b1['id'], 'order_cancelled'));
    assert_contains('婉拒', (string)db_value("SELECT message FROM notifications WHERE user_id = ? AND type = 'order_cancelled'", [(int)$b1['id']]));

    $c2 = login_as($b2);
    ordt_act($c2, (int)$o2['id'], 'cancel', ['reason' => '已在別處買到']);
    assert_eq('cancelled', ordt_order((int)$o2['id'])['status']);
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_cancelled'));
    assert_eq('available', ordt_product_status((int)$p['id']), '待確認訂單取消不影響商品狀態');
});

test('AC-ORD-11 買家不能執行「確認訂單」，不合法的狀態轉換回錯誤訊息', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id']);
    $cb = login_as($buyer);
    $cb->get('order.php', ['id' => $o['id']]);
    assert_not_contains('value="confirm"', $cb->body, '買家頁面不應有確認按鈕');

    ordt_act($cb, (int)$o['id'], 'confirm');
    assert_contains('只有賣家可以確認訂單', $cb->body);
    assert_eq('pending', ordt_order((int)$o['id'])['status']);
    assert_eq('available', ordt_product_status((int)$p['id']));
    assert_eq(0, ordt_notes((int)$buyer['id'], 'order_confirmed'));

    ordt_act($cb, (int)$o['id'], 'complete');
    assert_contains('只有「已確認」的訂單可以完成交易', $cb->body);
    ordt_act($cb, (int)$o['id'], 'hack');
    assert_contains('不支援的操作', $cb->body);
    assert_eq('pending', ordt_order((int)$o['id'])['status']);
});

test('AC-ORD-12 第三人看訂單 403；管理員唯讀；未登入導向登入頁', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id']);
    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$o['id'], (int)$buyer['id'], '秘密的面交時間']);

    $stranger = make_user();
    $cx = login_as($stranger);
    $cx->get('order.php', ['id' => $o['id']]);
    assert_status(403, $cx);
    assert_not_contains('秘密的面交時間', $cx->body);
    ordt_act($cx, (int)$o['id'], 'message', ['body' => '我也想買']);
    assert_status(403, $cx);
    ordt_act($cx, (int)$o['id'], 'cancel', ['reason' => '惡作劇']);
    assert_status(403, $cx);
    assert_eq('pending', ordt_order((int)$o['id'])['status']);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM order_messages WHERE order_id = ?', [(int)$o['id']]));
    $cx->get('order.php', ['id' => 99999999]);
    assert_status(404, $cx);

    $anon = new TestClient();
    $anon->get('order.php', ['id' => $o['id']]);
    assert_contains('login.php', $anon->url);

    $admin = make_admin();
    $ca = login_as($admin);
    $ca->get('order.php', ['id' => $o['id']]);
    assert_status(200, $ca);
    assert_contains('管理員唯讀檢視', $ca->body);
    assert_contains('秘密的面交時間', $ca->body);
    assert_not_contains('name="action"', $ca->body, '管理員檢視不應有操作表單');
    ordt_act($ca, (int)$o['id'], 'confirm');
    assert_status(403, $ca);
    assert_eq('pending', ordt_order((int)$o['id'])['status']);
});

test('AC-ORD-13 買賣雙方留言（含時間戳記）並互相收到通知', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id']);
    $id = (int)$o['id'];
    $cb = login_as($buyer);
    $cs = login_as($seller);

    ordt_act($cb, $id, 'message', ['body' => "請問週三中午可以嗎？\n地點：圖書館門口"]);
    assert_contains('已送出留言', $cb->body);
    assert_eq(1, ordt_notes((int)$seller['id'], 'order_message'));
    ordt_act($cs, $id, 'message', ['body' => '可以，到時候見！']);
    assert_eq(1, ordt_notes((int)$buyer['id'], 'order_message'));
    assert_eq(0, ordt_notes((int)$seller['id'], 'order_new'), 'make_order 不經過下單頁，不會有 order_new');

    $cb->get('order.php', ['id' => $id]);
    assert_contains('請問週三中午可以嗎？', $cb->body);
    assert_contains('可以，到時候見！', $cb->body);
    assert_true((bool)preg_match('~\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}~', $cb->body), '留言應顯示時間戳記');
    $rows = db_all('SELECT sender_id FROM order_messages WHERE order_id = ? ORDER BY id', [$id]);
    assert_eq([(int)$buyer['id'], (int)$seller['id']], array_map(fn($r) => (int)$r['sender_id'], $rows));

    ordt_act($cb, $id, 'message', ['body' => '   ']);
    assert_contains('請填寫留言', $cb->body);
    ordt_act($cb, $id, 'message', ['body' => str_repeat('字', 1001)]);
    assert_contains('留言不可超過 1000 個字', $cb->body);
    ordt_act($cb, $id, 'message', ['body' => str_repeat('字', 1000)]);
    assert_eq(3, (int)db_value('SELECT COUNT(*) FROM order_messages WHERE order_id = ?', [$id]));

    // 訂單結束後留言仍完整保存（放鳥佐證）
    db_exec("UPDATE orders SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = '買家未到' WHERE id = ?", [$id]);
    $cs->get('order.php', ['id' => $id]);
    assert_contains('請問週三中午可以嗎？', $cs->body);
});

test('AC-ORD-14 缺少 CSRF token 的訂單動作被拒（419）', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id']);
    $cs = login_as($seller);
    $cs->post('order.php?id=' . $o['id'], ['action' => 'confirm'], true, false);
    assert_status(419, $cs);
    $cs->post('order.php?id=' . $o['id'], ['action' => 'confirm', '_csrf' => 'forged-token']);
    assert_status(419, $cs);
    $cs->post('order.php?id=' . $o['id'], ['action' => 'message', 'body' => 'hi'], true, false);
    assert_status(419, $cs);
    assert_eq('pending', ordt_order((int)$o['id'])['status']);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM order_messages WHERE order_id = ?', [(int)$o['id']]));

    $p2 = make_product((int)$seller['id']);
    $cb = login_as($buyer);
    $cb->post('order-new.php?product_id=' . $p2['id'], ['trade_method' => 'meetup', 'payment_method' => 'cash'], true, false);
    assert_status(419, $cb);
    assert_eq(0, ordt_order_count((int)$p2['id']));

    $done = make_order($p2, (int)$buyer['id'], 'completed');
    $cb->post('review.php', ['order_id' => $done['id'], 'rating' => '5'], true, false);
    assert_status(419, $cb);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ?', [(int)$done['id']]));
});

test('AC-ORD-15 我的訂單：我買的／我賣的分頁與狀態篩選', function () {
    $seller = make_user(['nickname' => '賣書的阿明']);
    $buyer = make_user(['nickname' => '買書的小華']);
    $pA = make_product((int)$seller['id'], ['title' => '線性代數第二版']);
    $pB = make_product((int)$seller['id'], ['title' => '統計學導論']);
    make_order($pA, (int)$buyer['id'], 'pending');
    make_order($pB, (int)$buyer['id'], 'completed');

    $cb = login_as($buyer);
    $cb->get('orders.php');
    assert_status(200, $cb);
    assert_contains('線性代數第二版', $cb->body);
    assert_contains('統計學導論', $cb->body);
    assert_contains('賣書的阿明', $cb->body);
    assert_contains('待確認', $cb->body);
    assert_contains('已完成', $cb->body);

    $cb->get('orders.php', ['status' => 'completed']);
    assert_contains('統計學導論', $cb->body);
    assert_not_contains('線性代數第二版', $cb->body);
    $cb->get('orders.php', ['tab' => 'sell']);
    assert_contains('還沒有人向您下單', $cb->body);
    $cb->get('orders.php', ['status' => "x' OR 1=1 --"]);
    assert_status(200, $cb);
    assert_contains('線性代數第二版', $cb->body, '不合法的狀態參數應被忽略');

    $cs = login_as($seller);
    $cs->get('orders.php', ['tab' => 'sell']);
    assert_contains('買書的小華', $cs->body);
    assert_contains('線性代數第二版', $cs->body);
    assert_contains('待確認的訂單', $cs->body);
    $cs->get('orders.php', ['tab' => 'sell', 'status' => 'pending']);
    assert_not_contains('統計學導論', $cs->body);
});

test('AC-ORD-16 留言、交易備註、暱稱中的 XSS 字串被跳脫', function () {
    $seller = make_user(['nickname' => '<b onmouseover=alert(1)>賣家</b>']);
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['title' => '<script>alert("title")</script>']);
    $cb = login_as($buyer);
    $xssNote = '<img src=x onerror=alert("note")>';
    ordt_place($cb, $p, ['trade_note' => $xssNote, 'message' => '<script>alert("first")</script>']);
    $id = ordt_order_id_from($cb);
    $xss = '<script>alert("msg")</script>';
    ordt_act($cb, $id, 'message', ['body' => $xss]);

    $cb->get('order.php', ['id' => $id]);
    foreach ([$xss, $xssNote, '<script>alert("first")</script>', '<script>alert("title")</script>', '<b onmouseover=alert(1)>'] as $raw) {
        assert_not_contains($raw, $cb->body, '應被跳脫');
    }
    assert_contains('&lt;script&gt;alert(&quot;msg&quot;)&lt;/script&gt;', $cb->body);
    assert_contains('&lt;img src=x onerror=alert(&quot;note&quot;)&gt;', $cb->body);
    $cb->get('orders.php');
    assert_not_contains('<script>alert("title")</script>', $cb->body);
    $cs = login_as($seller);
    $cs->get('order.php', ['id' => $id]);
    assert_not_contains($xss, $cs->body);
});

test('AC-ORD-17 商品下架時取消未結束的訂單並通知買家（跨模組函式）', function () {
    $seller = make_user();
    $b1 = make_user();
    $b2 = make_user();
    $b3 = make_user();
    $p = make_product((int)$seller['id'], ['status' => 'reserved']);
    $confirmed = make_order($p, (int)$b1['id'], 'confirmed');
    $pending = make_order($p, (int)$b2['id'], 'pending');
    $done = make_order($p, (int)$b3['id'], 'completed');
    $n = order_cancel_open_for_product((int)$p['id'], '商品經檢舉確認違規，已下架');
    assert_eq(2, $n);
    assert_eq('cancelled', ordt_order((int)$confirmed['id'])['status']);
    assert_eq('cancelled', ordt_order((int)$pending['id'])['status']);
    assert_eq('completed', ordt_order((int)$done['id'])['status'], '已完成的訂單不受影響');
    assert_eq('商品經檢舉確認違規，已下架', ordt_order((int)$pending['id'])['cancel_reason']);
    assert_eq(1, ordt_notes((int)$b1['id'], 'order_cancelled'));
    assert_eq(1, ordt_notes((int)$b2['id'], 'order_cancelled'));
    assert_eq(0, ordt_notes((int)$b3['id'], 'order_cancelled'));
    assert_eq('reserved', ordt_product_status((int)$p['id']), '商品狀態由呼叫端負責');
    // 在呼叫端的交易中使用
    $p2 = make_product((int)$seller['id']);
    make_order($p2, (int)$b1['id']);
    $n2 = db_transaction(function () use ($p2) {
        db_exec("UPDATE products SET status = 'removed' WHERE id = ?", [(int)$p2['id']]);
        return order_cancel_open_for_product((int)$p2['id'], '');
    });
    assert_eq(1, $n2);
    assert_eq('商品已下架', db_value('SELECT cancel_reason FROM orders WHERE product_id = ?', [(int)$p2['id']]));
});

// ---------------------------------------------------------------- 評價

test('AC-REV-01 待確認／已確認的訂單不能評價', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'pending');
    $cb = ordt_login($buyer);
    $cb->get('order.php', ['id' => $o['id']]);
    assert_not_contains('name="rating"', $cb->body, '未結束的訂單不應顯示評價表單');

    ordt_review((int)$o['id'], (int)$buyer['id'], 5, '很好');
    assert_contains('只有已完成或已取消的訂單可以評價', $cb->body);
    db_exec("UPDATE orders SET status = 'confirmed', confirmed_at = NOW() WHERE id = ?", [(int)$o['id']]);
    ordt_review((int)$o['id'], (int)$buyer['id'], 5, '很好');
    assert_contains('只有已完成或已取消的訂單可以評價', $cb->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ?', [(int)$o['id']]));
    assert_eq(0, ordt_notes((int)$seller['id'], 'review_received'));
});

test('AC-REV-02 已完成訂單：買賣雙方各評一次，第二次被拒', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'completed');
    $id = (int)$o['id'];
    $cb = ordt_login($buyer);
    $cs = ordt_login($seller);

    $cb->get('order.php', ['id' => $id]);
    assert_contains('name="rating"', $cb->body);
    ordt_review($id, (int)$buyer['id'], 5, '準時面交，書況與描述相符');
    assert_contains('已送出評價', $cb->body);
    assert_not_contains('name="rating"', $cb->body, '評價後不應再顯示評價表單');
    assert_contains('準時面交，書況與描述相符', $cb->body);
    $r = db_one('SELECT * FROM reviews WHERE order_id = ? AND reviewer_id = ?', [$id, (int)$buyer['id']]);
    assert_eq((int)$seller['id'], (int)$r['reviewee_id']);
    assert_eq('buyer', $r['reviewer_role']);
    assert_eq(5, (int)$r['rating']);
    assert_eq(1, ordt_notes((int)$seller['id'], 'review_received'));

    ordt_review($id, (int)$buyer['id'], 1, '改給一星');
    assert_contains('已經評價過', $cb->body);
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ? AND reviewer_id = ?', [$id, (int)$buyer['id']]));
    assert_eq(5, (int)db_value('SELECT rating FROM reviews WHERE order_id = ? AND reviewer_id = ?', [$id, (int)$buyer['id']]));

    ordt_review($id, (int)$seller['id'], 4, '溝通順利');
    $r2 = db_one('SELECT * FROM reviews WHERE order_id = ? AND reviewer_id = ?', [$id, (int)$seller['id']]);
    assert_eq((int)$buyer['id'], (int)$r2['reviewee_id']);
    assert_eq('seller', $r2['reviewer_role']);
    assert_eq(1, ordt_notes((int)$buyer['id'], 'review_received'));
    ordt_review($id, (int)$seller['id'], 3);
    assert_contains('已經評價過', $cs->body);
    assert_eq(2, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ?', [$id]));
});

test('AC-REV-03 已取消的訂單也可以評價（例如放鳥）', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'cancelled');
    $cs = ordt_login($seller);
    $cs->get('order.php', ['id' => $o['id']]);
    assert_contains('name="rating"', $cs->body);
    ordt_review((int)$o['id'], (int)$seller['id'], 1, '約好面交卻沒出現');
    assert_contains('已送出評價', $cs->body);
    $r = db_one('SELECT * FROM reviews WHERE order_id = ?', [(int)$o['id']]);
    assert_eq((int)$buyer['id'], (int)$r['reviewee_id']);
    assert_eq('seller', $r['reviewer_role']);
    assert_eq(1, (int)$r['rating']);
});

test('AC-REV-04 星等超出 1–5、非整數、評語超過 500 字被拒', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'completed');
    $cb = login_as($buyer);
    foreach (['0', '6', '-1', '3.5', 'abc', '', '10', '05'] as $bad) {
        $cb->post('review.php', ['order_id' => $o['id'], 'rating' => $bad, 'comment' => 'x']);
        assert_contains('請選擇 1 到 5 顆星', $cb->body, "rating={$bad}");
    }
    $cb->post('review.php', ['order_id' => $o['id'], 'rating' => '4', 'comment' => str_repeat('評', 501)]);
    assert_contains('評語不可超過 500 個字', $cb->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ?', [(int)$o['id']]));

    $cb->post('review.php', ['order_id' => $o['id'], 'rating' => '1', 'comment' => str_repeat('評', 500)]);
    assert_contains('已送出評價', $cb->body);
    assert_eq(1, (int)db_value('SELECT rating FROM reviews WHERE order_id = ?', [(int)$o['id']]));
});

test('AC-REV-05 非訂單當事人不能評價；review.php 只接受 POST', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'completed');
    $cx = login_as(make_user());
    $cx->post('review.php', ['order_id' => $o['id'], 'rating' => '1', 'comment' => '亂評']);
    assert_status(403, $cx);
    $cx->post('review.php', ['order_id' => 99999999, 'rating' => '1']);
    assert_status(404, $cx);
    $cx->get('review.php', ['order_id' => $o['id'], 'rating' => '1']);
    assert_status(405, $cx);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM reviews WHERE order_id = ?', [(int)$o['id']]));
});

test('AC-REV-06 評價中的 XSS 字串被跳脫；被隱藏的評價顯示提示', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $o = make_order($p, (int)$buyer['id'], 'completed');
    $cb = ordt_login($buyer);
    $xss = '<script>alert("review")</script>';
    ordt_review((int)$o['id'], (int)$buyer['id'], 2, $xss);
    assert_not_contains($xss, $cb->body);
    assert_contains('&lt;script&gt;alert(&quot;review&quot;)&lt;/script&gt;', $cb->body);
    $anon = new TestClient();
    $anon->get('user.php', ['id' => $seller['id']]);
    assert_not_contains($xss, $anon->body);
    assert_contains('&lt;script&gt;', $anon->body);

    // 管理員隱藏後，訂單頁只顯示提示文字
    db_exec('UPDATE reviews SET is_hidden = 1 WHERE order_id = ?', [(int)$o['id']]);
    $cb->get('order.php', ['id' => $o['id']]);
    assert_contains('此評價已被管理員隱藏', $cb->body);
    assert_not_contains('&lt;script&gt;alert(&quot;review&quot;)', $cb->body);
});

// ---------------------------------------------------------------- 公開個人頁

test('AC-PRF-01 公開個人頁：平均評價正確、排除隱藏評價、不顯示 Email', function () {
    $seller = make_user(['nickname' => '誠實賣家', 'school' => '輔英科技大學', 'department' => '醫務管理系']);
    $b1 = make_user(['nickname' => '買家甲']);
    $b2 = make_user(['nickname' => '買家乙']);
    $b3 = make_user(['nickname' => '買家丙']);
    $p = make_product((int)$seller['id']);
    $o1 = make_order($p, (int)$b1['id'], 'completed');
    $o2 = make_order($p, (int)$b2['id'], 'completed');
    $o3 = make_order($p, (int)$b3['id'], 'cancelled');
    ordt_insert_review($o1, 'buyer', 5, '非常準時');
    ordt_insert_review($o2, 'buyer', 4, '書況不錯');
    ordt_insert_review($o3, 'buyer', 1, '報復性的惡意評價', 1);
    ordt_insert_review($o1, 'seller', 3, '賣家給買家的評價');   // 給 b1 的，不算賣家的

    assert_eq(['avg' => 4.5, 'count' => 2], user_rating_summary((int)$seller['id']));
    assert_eq(['buyer' => 0, 'seller' => 2], orders_completed_counts((int)$seller['id']));
    assert_eq(['buyer' => 1, 'seller' => 0], orders_completed_counts((int)$b1['id']));

    $anon = new TestClient();
    $anon->get('user.php', ['id' => $seller['id']]);
    assert_status(200, $anon);
    assert_contains('誠實賣家', $anon->body);
    assert_contains('輔英科技大學', $anon->body);
    assert_contains('醫務管理系', $anon->body);
    assert_contains('4.5', $anon->body);
    assert_contains('2 則評價', $anon->body);
    assert_contains('非常準時', $anon->body);
    assert_contains('買家甲', $anon->body);
    assert_not_contains('報復性的惡意評價', $anon->body);
    assert_not_contains('賣家給買家的評價', $anon->body);
    assert_not_contains($seller['email'], $anon->body, '公開頁不可顯示 Email');
    assert_not_contains('@test.edu.tw', $anon->body, '公開頁不可顯示任何 Email');
    assert_contains('report.php?type=user&amp;id=' . $seller['id'], $anon->body);

    // 本人登入看自己的頁面也不顯示 Email
    $cs = login_as($seller);
    $cs->get('user.php', ['id' => $seller['id']]);
    assert_not_contains($seller['email'], $cs->body);
});

test('AC-PRF-02 被封鎖的帳號顯示「此帳號已停權」且不列商品', function () {
    $u = make_user(['nickname' => '違規者']);
    make_product((int)$u['id'], ['title' => '停權者上架的書']);
    db_exec("UPDATE users SET status = 'blocked', blocked_reason = '多次放鳥' WHERE id = ?", [(int)$u['id']]);
    $anon = new TestClient();
    $anon->get('user.php', ['id' => $u['id']]);
    assert_status(200, $anon);
    assert_contains('此帳號已停權', $anon->body);
    assert_not_contains('停權者上架的書', $anon->body);
    assert_not_contains('多次放鳥', $anon->body, '不公開封鎖原因');
});

test('AC-PRF-03 公開個人頁只列上架中商品；不存在或未驗證的帳號 404', function () {
    $u = make_user();
    $on = make_product((int)$u['id'], ['title' => '上架中的微積分', 'price' => 260]);
    make_product((int)$u['id'], ['title' => '已售出的普通物理', 'status' => 'sold']);
    make_product((int)$u['id'], ['title' => '已下架的有機化學', 'status' => 'removed']);
    $anon = new TestClient();
    $anon->get('user.php', ['id' => $u['id']]);
    assert_contains('上架中的微積分', $anon->body);
    assert_contains('listing.php?id=' . $on['id'], $anon->body);
    assert_contains('NT$ 260', $anon->body);
    assert_not_contains('已售出的普通物理', $anon->body);
    assert_not_contains('已下架的有機化學', $anon->body);

    $anon->get('user.php', ['id' => 99999999]);
    assert_status(404, $anon);
    $anon->get('user.php', ['id' => 'abc']);
    assert_status(404, $anon);
    $unverified = make_user();
    db_exec('UPDATE users SET email_verified_at = NULL WHERE id = ?', [(int)$unverified['id']]);
    $anon->get('user.php', ['id' => $unverified['id']]);
    assert_status(404, $anon);
});
