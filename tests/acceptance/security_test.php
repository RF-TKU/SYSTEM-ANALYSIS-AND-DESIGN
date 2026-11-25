<?php
declare(strict_types=1);
// 資安檢測（A9、B1）：SQL Injection、XSS、CSRF、越權存取（IDOR）、開放式重新導向、Session、暴力破解、安全標頭、敏感檔案。
// AC-SEC-01～04 在 auth_test.php；本檔從 AC-SEC-10 開始。報告見 docs/資安檢測報告.md。

/** SQL Injection 測試字串（含布林、UNION、堆疊查詢、時間盲注、跳脫字元） */
const SEC_T_SQLI = [
    "' OR '1'='1",
    "1' OR 1=1 -- ",
    "1; DROP TABLE users; --",
    "\" OR \"\"=\"",
    "') UNION SELECT email, password_hash FROM users -- ",
    "%' AND SLEEP(3) AND '%'='",
    "\\' OR 1=1 #",
    "1 AND (SELECT 1 FROM (SELECT SLEEP(3)) x)",
];

/** XSS 測試字串（各自長度 ≤ 30，可放進暱稱等短欄位） */
const SEC_T_X1 = '"><script>alert(1)</script>';
const SEC_T_X2 = "'><img src=x onerror=alert(2)>";
const SEC_T_X3 = '<svg/onload=alert(3)>';

/** 只有 tests 會用到的資料表清單（isbn_cache 是快取，GET 也可能寫入，不列入） */
const SEC_T_TABLES = ['users', 'email_codes', 'login_attempts', 'products', 'notes', 'wishlists', 'orders',
                      'order_messages', 'reviews', 'reports', 'appeals', 'notifications', 'price_records', 'admin_logs'];

/** 回應不可出現 SQL／PHP 錯誤，也不可是 5xx */
function sec_t_no_error(TestClient $c, string $ctx): void
{
    assert_true($c->status < 500, "{$ctx}：HTTP {$c->status}（不應 5xx）" . snippet($c->body));
    foreach (['SQLSTATE', 'PDOException', 'You have an error in your SQL', 'TypeError', 'Fatal error', 'Uncaught', 'Warning:', 'Notice:', 'Deprecated:'] as $bad) {
        assert_not_contains($bad, $c->body, "{$ctx} 出現錯誤訊息");
    }
}

/** 所有資料表仍存在、使用者數量沒變 */
function sec_t_db_intact(int $usersBefore, string $ctx): void
{
    $tables = array_map(fn($r) => (string)array_values($r)[0], db()->query('SHOW TABLES')->fetchAll());
    foreach (array_merge(SEC_T_TABLES, ['isbn_cache']) as $t) {
        assert_true(in_array($t, $tables, true), "{$ctx}：資料表 {$t} 不見了");
    }
    assert_eq($usersBefore, (int)db_value('SELECT COUNT(*) FROM users'), "{$ctx}：users 筆數不應改變");
}

/** 資料庫內容指紋（CHECKSUM TABLE）：用來確認被拒絕的請求沒有改到任何資料 */
function sec_t_fingerprint(): string
{
    return md5(json_encode(db()->query('CHECKSUM TABLE ' . implode(', ', SEC_T_TABLES))->fetchAll()));
}

/** 解析頁面中的 POST 表單：[['action' => '/x.php?id=1', 'hidden' => [name => value], 'has_csrf' => bool], …] */
function sec_t_post_forms(string $html): array
{
    $forms = [];
    preg_match_all('~<form\b([^>]*)>(.*?)</form>~is', $html, $m, PREG_SET_ORDER);
    foreach ($m as [, $attrs, $inner]) {
        if (!preg_match('~\bmethod="post"~i', $attrs)) {
            continue;
        }
        $action = preg_match('~\baction="([^"]*)"~i', $attrs, $am) ? html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5) : '';
        $action = explode('#', $action, 2)[0];
        $hidden = [];
        preg_match_all('~<input\b[^>]*>~i', $inner, $im);
        foreach ($im[0] as $tag) {
            if (preg_match('~\btype="hidden"~i', $tag) && preg_match('~\bname="([^"]+)"~', $tag, $nm)) {
                $hidden[html_entity_decode($nm[1])] = preg_match('~\bvalue="([^"]*)"~', $tag, $vm) ? html_entity_decode($vm[1], ENT_QUOTES | ENT_HTML5) : '';
            }
        }
        $forms[] = ['action' => $action, 'hidden' => $hidden, 'has_csrf' => isset($hidden['_csrf']) && $hidden['_csrf'] !== ''];
    }
    return $forms;
}

/** 從 TestClient 的 cookie 檔讀出 Session ID */
function sec_t_session_id(TestClient $c): ?string
{
    foreach (file($c->cookieFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $parts = explode("\t", $line);
        if (count($parts) >= 7 && $parts[5] === 'TXSESSID') {
            return $parts[6];
        }
    }
    return null;
}

/** 不經 TestClient 的原始請求（自訂 Cookie、取得所有回應標頭） */
function sec_t_raw(string $path, array $headers = []): array
{
    $ch = curl_init(rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8100', '/') . '/' . ltrim($path, '/'));
    $lines = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_PATH_AS_IS     => true,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$lines) {
            $lines[] = trim($line);
            return strlen($line);
        },
    ]);
    $body = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => $lines, 'body' => $body];
}

function sec_t_note(int $userId, array $o = []): array
{
    $id = db_insert(
        'INSERT INTO notes (user_id, title, course_name, professor, school, description, external_url, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$userId, $o['title'] ?? '資安測試共筆', '資訊安全', '林教授', '測試大學', '說明', 'https://drive.example.com/s/' . bin2hex(random_bytes(3)), $o['status'] ?? 'active']
    );
    return db_one('SELECT * FROM notes WHERE id = ?', [$id]);
}

function sec_t_review(array $order, int $reviewerId, string $comment = '不錯', int $hidden = 0): array
{
    $isBuyer = $reviewerId === (int)$order['buyer_id'];
    $id = db_insert(
        'INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment, is_hidden) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [(int)$order['id'], $reviewerId, $isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'], $isBuyer ? 'buyer' : 'seller', 4, $comment, $hidden]
    );
    return db_one('SELECT * FROM reviews WHERE id = ?', [$id]);
}

// ---------------------------------------------------------------- SQL Injection

test('AC-SEC-10 SQL Injection：搜尋關鍵字與篩選條件（找書、共筆、後台搜尋）', function () {
    $seller = make_user();
    $tag = 'SQ' . strtoupper(bin2hex(random_bytes(3)));
    make_product((int)$seller['id'], ['title' => "資安測試用書{$tag}"]);
    sec_t_note((int)$seller['id']);
    $c = new TestClient();
    $admin = login_as(make_admin());
    $users = (int)db_value('SELECT COUNT(*) FROM users');
    foreach (SEC_T_SQLI as $s) {
        $t0 = microtime(true);
        foreach (['q', 'course', 'professor', 'school', 'condition', 'trade', 'sort', 'min_price', 'max_price', 'page'] as $param) {
            $c->get('search.php', [$param => $s]);
            sec_t_no_error($c, "search.php?{$param}={$s}");
        }
        $c->get('search.php', ['q' => $s]);
        assert_contains('找不到符合條件的上架商品', $c->body, "q={$s} 不應因注入而列出所有商品");
        foreach (['q', 'course', 'professor', 'school', 'tab', 'page'] as $param) {
            $c->get('notes.php', [$param => $s]);
            sec_t_no_error($c, "notes.php?{$param}={$s}");
        }
        foreach (['admin/users.php' => ['q', 'status', 'role', 'sort', 'flag'], 'admin/listings.php' => ['q', 'status', 'seller_id', 'id'],
                  'admin/notes.php' => ['q', 'status', 'id'], 'admin/reports.php' => ['status', 'reason', 'type'],
                  'admin/appeals.php' => ['status', 'type', 'id'], 'admin/reviews.php' => ['id', 'reviewee_id', 'hidden', 'low'],
                  'admin/logs.php' => ['action', 'target_type', 'admin_id']] as $page => $params) {
            foreach ($params as $param) {
                $admin->get($page, [$param => $s]);
                sec_t_no_error($admin, "{$page}?{$param}={$s}");
            }
        }
        assert_true(microtime(true) - $t0 < 20, "含 SLEEP() 的字串不應被執行（{$s}）");
    }
    // LIKE 萬用字元會被跳脫，不會變成「全部符合」：%、_ 若被當成萬用字元就會比對到這本書
    $c->get('search.php', ['q' => "測試用書{$tag}"]);
    assert_contains('共 1 筆', $c->body, '對照組：一般關鍵字應找到這本書');
    foreach (["資安%{$tag}", "資安測試用_{$tag}", "%{$tag}", "_{$tag}", "\\{$tag}"] as $wild) {
        $c->get('search.php', ['q' => $wild]);
        assert_contains('找不到符合條件的上架商品', $c->body, "q={$wild} 的萬用字元應被當成一般字元");
        $c->get('notes.php', ['q' => $wild]);
        sec_t_no_error($c, "notes.php?q={$wild}");
    }
    sec_t_db_intact($users, 'AC-SEC-10');
});

test('AC-SEC-11 SQL Injection：網址的 id／分頁／排序參數（含陣列與超大數字）', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $order = make_order($p, (int)$buyer['id']);
    $bc = login_as($buyer);
    $ac = login_as(make_admin());
    $users = (int)db_value('SELECT COUNT(*) FROM users');
    $ids = array_merge(SEC_T_SQLI, [(string)$p['id'] . "' OR '1'='1", '-1', '0', '99999999999999999999', '1e3', '0x1F']);
    foreach ($ids as $s) {
        foreach (['listing.php?id=', 'note.php?id=', 'user.php?id=', 'order.php?id=', 'order-new.php?product_id=', 'listing-edit.php?id=', 'note-edit.php?id=',
                  'report.php?type=product&id=', 'appeal.php?type=takedown&related_id=', 'wishlist.php?added='] as $u) {
            $bc->get($u . rawurlencode($s));
            sec_t_no_error($bc, $u . $s);
        }
        foreach (['admin/user.php?id=', 'admin/report.php?id=', 'admin/listings.php?seller_id=', 'admin/reviews.php?reviewer_id='] as $u) {
            $ac->get($u . rawurlencode($s));
            sec_t_no_error($ac, $u . $s);
        }
        foreach (['orders.php?tab=', 'orders.php?status=', 'notifications.php?page=', 'orders.php?page='] as $u) {
            $bc->get($u . rawurlencode($s));
            sec_t_no_error($bc, $u . $s);
        }
    }
    // 分頁參數超出整數範圍（9223372036854775807、20 位數）不可造成 500
    foreach (['search.php', 'notes.php', 'orders.php', 'notifications.php', 'admin/users.php', 'admin/logs.php', 'admin/reports.php', 'admin/listings.php'] as $page) {
        foreach (['9223372036854775807', '99999999999999999999', '-5'] as $n) {
            $cl = str_starts_with($page, 'admin/') ? $ac : $bc;
            $cl->get($page, ['page' => $n]);
            assert_status(200, $cl, "{$page}?page={$n}");
            sec_t_no_error($cl, "{$page}?page={$n}");
        }
    }
    // 陣列型參數（PHP 型別混淆）
    foreach (['search.php?q[]=1&page[]=2&min_price[]=1', 'notes.php?q[]=1', 'listing.php?id[]=1', 'user.php?id[]=1',
              'report.php?type[]=user&id[]=1', 'orders.php?status[]=x&tab[]=sell', 'wishlist.php?isbn[]=1'] as $u) {
        $bc->get($u);
        sec_t_no_error($bc, $u);
    }
    assert_eq('pending', db_value('SELECT status FROM orders WHERE id = ?', [(int)$order['id']]));
    sec_t_db_intact($users, 'AC-SEC-11');
});

test('AC-SEC-12 SQL Injection：寫入表單（上架、共筆、留言、評價、檢舉說明、願望清單）原樣存入、不被執行', function () {
    $seller = make_user();
    $buyer = make_user();
    $users = (int)db_value('SELECT COUNT(*) FROM users');
    $sc = login_as($seller);
    $bc = login_as($buyer);
    $s = "x'); DROP TABLE products; -- \" OR 1=1 #";

    $sc->post('sell.php', [
        'action' => 'submit', 'isbn' => '9789863120001', 'title' => 'SQLI 書名 ' . $s, 'authors' => $s, 'publisher' => $s,
        'edition' => '第 1 版', 'course_name' => $s, 'professor' => "教授' OR '1'='1", 'condition_grade' => 'good', 'price' => '250',
        'trade_methods' => ['meetup'], 'meetup_location' => $s, 'description' => $s, 'edition_confirmed' => '1', 'genuine' => '1',
    ]);
    sec_t_no_error($sc, 'sell.php');
    $p = db_one('SELECT * FROM products WHERE seller_id = ? ORDER BY id DESC LIMIT 1', [(int)$seller['id']]);
    assert_true($p !== null, '上架應成功');
    assert_eq('SQLI 書名 ' . $s, $p['title'], '書名應原樣存入');
    assert_eq($s, $p['description']);
    assert_eq($s, $p['course_name']);

    $sc->post('note-new.php', ['title' => $s, 'course_name' => $s, 'professor' => '王', 'school' => $s, 'description' => $s,
                               'external_url' => 'https://drive.example.com/sqli', 'agree' => '1']);
    sec_t_no_error($sc, 'note-new.php');
    assert_eq($s, db_value('SELECT title FROM notes WHERE user_id = ? ORDER BY id DESC LIMIT 1', [(int)$seller['id']]));

    $bc->post('order-new.php?product_id=' . $p['id'], ['trade_method' => 'meetup', 'payment_method' => 'other', 'payment_note' => mb_substr($s, 0, 40),
                                                       'trade_note' => $s, 'message' => $s]);
    sec_t_no_error($bc, 'order-new.php');
    $order = db_one('SELECT * FROM orders WHERE product_id = ? AND buyer_id = ?', [(int)$p['id'], (int)$buyer['id']]);
    assert_true($order !== null, '下單應成功');
    assert_eq($s, $order['trade_note']);
    $bc->post('order.php?id=' . $order['id'], ['action' => 'message', 'body' => $s]);
    sec_t_no_error($bc, 'order.php message');
    assert_eq(2, (int)db_value('SELECT COUNT(*) FROM order_messages WHERE order_id = ? AND body = ?', [(int)$order['id'], $s]));
    $sc->post('order.php?id=' . $order['id'], ['action' => 'cancel', 'reason' => mb_substr($s, 0, 100)]);
    $bc->post('review.php', ['order_id' => (string)$order['id'], 'rating' => '3', 'comment' => $s]);
    sec_t_no_error($bc, 'review.php');
    assert_eq($s, db_value('SELECT comment FROM reviews WHERE order_id = ? AND reviewer_id = ?', [(int)$order['id'], (int)$buyer['id']]));

    $bc->post('report.php?type=user&id=' . $seller['id'], ['reason' => 'other', 'detail' => '檢舉說明：' . $s]);
    sec_t_no_error($bc, 'report.php');
    assert_eq('檢舉說明：' . $s, db_value("SELECT detail FROM reports WHERE reporter_id = ? AND target_type = 'user'", [(int)$buyer['id']]));

    $bc->post('wishlist.php', ['action' => 'add', 'isbn' => '', 'title_hint' => $s, 'course_name' => "資料庫' OR 1=1 -- ", 'professor' => "王' OR 'a'='a", 'max_price' => '']);
    sec_t_no_error($bc, 'wishlist.php');
    assert_eq($s, db_value('SELECT title_hint FROM wishlists WHERE user_id = ? ORDER BY id DESC LIMIT 1', [(int)$buyer['id']]));

    $bc->post('profile.php', ['action' => 'update', 'nickname' => "n' OR '1'='1", 'school' => $s, 'department' => '']);
    assert_eq("n' OR '1'='1", db_value('SELECT nickname FROM users WHERE id = ?', [(int)$buyer['id']]));
    assert_eq(1, (int)db_value('SELECT COUNT(*) FROM users WHERE nickname = ?', ["n' OR '1'='1"]), '只應更新自己這一筆');

    // 登入欄位
    $c = new TestClient();
    $c->post('login.php', ['email' => "admin@x.edu.tw' OR '1'='1", 'password' => "' OR '1'='1"]);
    sec_t_no_error($c, 'login.php');
    assert_contains('信箱或密碼錯誤', $c->body);
    db_exec('DELETE FROM login_attempts WHERE email = ?', [normalize_email("admin@x.edu.tw' OR '1'='1")]);
    sec_t_db_intact($users, 'AC-SEC-12');
});

// ---------------------------------------------------------------- XSS

test('AC-SEC-13 儲存型 XSS：上架、共筆、訂單留言、評價、檢舉說明、願望清單、暱稱都被跳脫', function () {
    $seller = make_user(['nickname' => SEC_T_X3]);
    $buyer = make_user();
    $sc = login_as($seller);
    $bc = login_as($buyer);
    $ac = login_as(make_admin());

    $sc->post('sell.php', [
        'action' => 'submit', 'isbn' => '9789863120001', 'title' => SEC_T_X1, 'authors' => SEC_T_X2, 'publisher' => SEC_T_X3,
        'edition' => SEC_T_X2, 'course_name' => SEC_T_X1, 'professor' => SEC_T_X2, 'condition_grade' => 'good', 'price' => '120',
        'trade_methods' => ['meetup'], 'meetup_location' => SEC_T_X1, 'description' => SEC_T_X1 . "\n" . SEC_T_X2,
        'edition_confirmed' => '1', 'genuine' => '1',
    ]);
    $p = db_one('SELECT * FROM products WHERE seller_id = ? ORDER BY id DESC LIMIT 1', [(int)$seller['id']]);
    assert_eq(SEC_T_X1, $p['title']);
    $sc->post('note-new.php', ['title' => SEC_T_X1, 'course_name' => SEC_T_X2, 'professor' => SEC_T_X3, 'school' => SEC_T_X1,
                               'description' => SEC_T_X2, 'external_url' => 'https://drive.example.com/x?a=1&b=2', 'agree' => '1']);
    $noteId = (int)db_value('SELECT id FROM notes WHERE user_id = ? ORDER BY id DESC LIMIT 1', [(int)$seller['id']]);
    assert_true($noteId > 0, '共筆應建立');
    $bc->post('order-new.php?product_id=' . $p['id'], ['trade_method' => 'meetup', 'payment_method' => 'other', 'payment_note' => SEC_T_X2,
                                                       'trade_note' => SEC_T_X1, 'message' => SEC_T_X3]);
    $orderId = (int)db_value('SELECT id FROM orders WHERE product_id = ? AND buyer_id = ?', [(int)$p['id'], (int)$buyer['id']]);
    assert_true($orderId > 0, '下單應成功');
    $bc->post('order.php?id=' . $orderId, ['action' => 'message', 'body' => SEC_T_X2]);
    $sc->post('order.php?id=' . $orderId, ['action' => 'cancel', 'reason' => SEC_T_X1]);
    $bc->post('review.php', ['order_id' => (string)$orderId, 'rating' => '1', 'comment' => SEC_T_X1]);
    $sc->post('review.php', ['order_id' => (string)$orderId, 'rating' => '1', 'comment' => SEC_T_X2]);
    $bc->post('report.php?type=product&id=' . $p['id'], ['reason' => 'other', 'detail' => SEC_T_X1 . ' 測試檢舉說明']);
    $bc->post('wishlist.php', ['action' => 'add', 'isbn' => '9789863120001', 'title_hint' => SEC_T_X2, 'course_name' => '', 'professor' => '', 'max_price' => '']);
    $bc->post('profile.php', ['action' => 'update', 'nickname' => SEC_T_X2, 'school' => SEC_T_X1, 'department' => SEC_T_X3]);
    $reportId = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'product'", [(int)$buyer['id']]);
    assert_true($reportId > 0, '檢舉應建立');

    $pages = [
        [$bc, 'listing.php?id=' . $p['id']], [$bc, 'search.php?q=' . rawurlencode('script')], [$bc, 'index.php'], [$sc, 'my-listings.php'],
        [$bc, 'note.php?id=' . $noteId], [$bc, 'notes.php'], [$sc, 'notes.php?tab=mine'], [$sc, 'note-edit.php?id=' . $noteId],
        [$bc, 'order.php?id=' . $orderId], [$sc, 'order.php?id=' . $orderId], [$bc, 'orders.php'], [$sc, 'orders.php?tab=sell'],
        [$bc, 'user.php?id=' . $seller['id']], [$sc, 'user.php?id=' . $buyer['id']], [$bc, 'wishlist.php'], [$bc, 'profile.php'],
        [$sc, 'notifications.php'], [$bc, 'notifications.php'], [$sc, 'listing-edit.php?id=' . $p['id']],
        [$ac, 'admin/report.php?id=' . $reportId], [$ac, 'admin/reports.php?status=all'], [$ac, 'admin/listings.php'], [$ac, 'admin/notes.php'],
        [$ac, 'admin/reviews.php'], [$ac, 'admin/users.php'], [$ac, 'admin/user.php?id=' . $seller['id']], [$ac, 'admin/user.php?id=' . $buyer['id']],
        [$ac, 'order.php?id=' . $orderId],
    ];
    foreach ($pages as [$cl, $page]) {
        $cl->get($page);
        assert_status(200, $cl, $page);
        foreach (['<script>alert(1)</script>', '<img src=x onerror=alert(2)>', '<svg/onload=alert(3)>'] as $raw) {
            assert_not_contains($raw, $cl->body, "{$page} 未跳脫");
        }
    }
    $bc->get('listing.php?id=' . $p['id']);
    assert_contains('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $bc->body, '書名應以實體字元顯示');
    $bc->get('note.php?id=' . $noteId);
    assert_contains('href="https://drive.example.com/x?a=1&amp;b=2"', $bc->body, 'href 屬性值應跳脫');
});

test('AC-SEC-14 反射型 XSS 與外部連結：網址參數回填被跳脫；共筆連結只接受 http/https', function () {
    $u = make_user();
    $c = login_as($u);
    $ac = login_as(make_admin());
    $anon = new TestClient();
    $x = SEC_T_X1 . SEC_T_X2;
    foreach ([[$anon, 'search.php', ['q' => $x, 'course' => $x, 'professor' => $x, 'school' => $x]], [$anon, 'notes.php', ['q' => $x, 'course' => $x]],
              [$anon, 'login.php', ['next' => $x]], [$c, 'wishlist.php', ['isbn' => $x, 'title_hint' => $x, 'course_name' => $x, 'professor' => $x]],
              [$c, 'sell.php', ['isbn' => $x]], [$c, 'appeal.php', ['type' => $x, 'related_id' => $x]], [$c, 'report.php', ['type' => $x, 'id' => '1']],
              [$c, 'orders.php', ['tab' => $x, 'status' => $x]], [$ac, 'admin/users.php', ['q' => $x, 'status' => $x, 'sort' => $x]],
              [$ac, 'admin/listings.php', ['q' => $x]], [$ac, 'admin/notes.php', ['q' => $x]], [$ac, 'admin/logs.php', ['action' => $x]],
              [$anon, 'listing.php', ['id' => $x]], [$anon, 'api/price.php', ['isbn' => $x]]] as [$cl, $page, $q]) {
        $cl->get($page, $q);
        sec_t_no_error($cl, $page);
        assert_not_contains('<script>alert(1)</script>', $cl->body, "{$page} 反射型 XSS");
        assert_not_contains('<img src=x onerror=alert(2)>', $cl->body, "{$page} 反射型 XSS");
    }
    $anon->get('search.php', ['q' => $x]);
    assert_contains('value="&quot;&gt;&lt;script&gt;', $anon->body, '搜尋框回填值應跳脫');

    // JSON 端點：Content-Type 為 JSON 且 nosniff，瀏覽器不會當成 HTML 解析
    $c->get('api/isbn.php', ['isbn' => $x]);
    assert_status(400, $c);
    assert_contains('application/json', $c->headers['content-type'] ?? '');
    assert_eq('nosniff', $c->headers['x-content-type-options'] ?? '');

    // 共筆外部連結：非 http/https、或含引號／空白等可跳出屬性的字元一律拒絕
    $bad = ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', "java\tscript:alert(1)", 'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)', '//evil.example/x', 'https://x.example/"onmouseover="alert(1)', "https://x.example/'><svg onload=alert(1)>",
            'https://x.example/ a', 'file:///etc/passwd', 'ftp://x.example/a', 'http://'];
    $before = (int)db_value('SELECT COUNT(*) FROM notes WHERE user_id = ?', [(int)$u['id']]);
    foreach ($bad as $url) {
        $c->post('note-new.php', ['title' => '連結測試', 'course_name' => '資安', 'professor' => '', 'school' => '', 'description' => '',
                                  'external_url' => $url, 'agree' => '1']);
        assert_contains('開頭的完整網址（不接受 javascript:', $c->body, "應拒絕：{$url}");
    }
    assert_eq($before, (int)db_value('SELECT COUNT(*) FROM notes WHERE user_id = ?', [(int)$u['id']]), '不合法的連結不可寫入');
    // 資料庫中若已存在不合法的連結（例如舊資料），詳細頁也不輸出 href
    $n = sec_t_note((int)$u['id']);
    db_exec('UPDATE notes SET external_url = ? WHERE id = ?', ['javascript:alert(1)', (int)$n['id']]);
    $c->get('note.php?id=' . $n['id']);
    assert_not_contains('href="javascript:', $c->body);
    assert_contains('此連結格式不正確', $c->body);
});

// ---------------------------------------------------------------- CSRF

test('AC-SEC-15 CSRF 自動巡檢：所有頁面（含後台）的 POST 表單都有 token，不帶 token 送出一律 419 且資料不變', function () {
    $seller = make_user();
    $buyer = make_user();
    $admin = make_admin();
    $blocked = make_user(['status' => 'blocked']);
    $p = make_product((int)$seller['id']);
    $pRemoved = make_product((int)$seller['id'], ['status' => 'removed']);
    $pOther = make_product((int)$seller['id']);
    $order = make_order($p, (int)$buyer['id'], 'pending');
    $done = make_order(make_product((int)$seller['id'], ['status' => 'sold']), (int)$buyer['id'], 'completed');
    $confirmedP = make_product((int)$seller['id'], ['status' => 'reserved']);
    $confirmed = make_order($confirmedP, (int)$buyer['id'], 'confirmed');
    $note = sec_t_note((int)$seller['id']);
    db_insert('INSERT INTO wishlists (user_id, isbn13, title_hint) VALUES (?, ?, ?)', [(int)$buyer['id'], '9789863120001', '想買的書']);
    notify((int)$buyer['id'], 'account', '資安測試通知', 'index.php');
    $review = sec_t_review($done, (int)$seller['id']);
    $reportId = db_insert("INSERT INTO reports (reporter_id, target_type, target_id, reported_user_id, reason, detail) VALUES (?, 'product', ?, ?, 'infringement', '資安測試檢舉內容')",
                          [(int)$buyer['id'], (int)$p['id'], (int)$seller['id']]);
    db_insert("INSERT INTO appeals (user_id, appeal_type, related_id, content) VALUES (?, 'report', ?, '資安測試申訴內容')", [(int)$seller['id'], $reportId]);

    $sc = login_as($seller);
    $bc = login_as($buyer);
    $ac = login_as($admin);
    $anon = new TestClient();
    $pendingLogin = new TestClient();
    $pendingLogin->post('login.php', ['email' => $buyer['email'], 'password' => $buyer['password']]);
    $verify = new TestClient();
    $verify->post('register.php', ['email' => 'sec_' . bin2hex(random_bytes(3)) . '@mail.test.edu.tw', 'password' => 'Abcd1234', 'password_confirm' => 'Abcd1234',
                                   'nickname' => '資安', 'school' => '測試大學', 'agree' => '1']);
    $reset = new TestClient();
    $reset->post('forgot-password.php', ['email' => 'nobody_' . bin2hex(random_bytes(3)) . '@test.edu.tw']);
    $blockedClient = new TestClient();
    $blockedClient->post('login.php', ['email' => $blocked['email'], 'password' => $blocked['password']]);

    $crawl = [
        [$anon, ['login.php', 'register.php', 'forgot-password.php', 'admin-setup.php', 'index.php']],
        [$pendingLogin, ['login-otp.php']],
        [$verify, ['verify-email.php']],
        [$reset, ['reset-password.php']],
        [$blockedClient, ['appeal.php']],
        [$sc, ['index.php', 'profile.php', 'notifications.php', 'sell.php', 'my-listings.php', 'listing.php?id=' . $p['id'], 'listing.php?id=' . $pRemoved['id'],
               'listing-edit.php?id=' . $p['id'], 'listing-edit.php?id=' . $pRemoved['id'], 'note-new.php', 'note.php?id=' . $note['id'],
               'note-edit.php?id=' . $note['id'], 'order.php?id=' . $order['id'], 'order.php?id=' . $done['id'], 'order.php?id=' . $confirmed['id'],
               'appeal.php', 'report.php?type=user&id=' . $buyer['id'], 'wishlist.php']],
        [$bc, ['listing.php?id=' . $pOther['id'], 'order-new.php?product_id=' . $pOther['id'], 'order.php?id=' . $order['id'], 'order.php?id=' . $done['id'],
               'notifications.php', 'wishlist.php', 'report.php?type=product&id=' . $p['id'], 'report.php?type=order&id=' . $order['id'],
               'report.php?type=review&id=' . $review['id'], 'report.php?type=note&id=' . $note['id']]],
        [$ac, ['admin/index.php', 'admin/users.php', 'admin/user.php?id=' . $buyer['id'], 'admin/user.php?id=' . $blocked['id'], 'admin/listings.php',
               'admin/notes.php', 'admin/reviews.php', 'admin/reports.php?status=all', 'admin/report.php?id=' . $reportId, 'admin/appeals.php', 'admin/logs.php']],
    ];
    $tested = [];
    $scripts = [];
    foreach ($crawl as [$cl, $pages]) {
        foreach ($pages as $page) {
            $cl->get($page);
            assert_true($cl->status < 500, "{$page} 載入失敗（{$cl->status}）");
            foreach (sec_t_post_forms($cl->body) as $form) {
                assert_true($form['has_csrf'], "{$page} 的表單（action={$form['action']}）缺少 csrf_field()");
                $hidden = $form['hidden'];
                unset($hidden['_csrf']);
                // 同一個身分、同一支程式、同一種 action 只測一次（後台列表每列都有相同的表單）
                $names = array_keys($hidden);
                sort($names);
                $key = spl_object_id($cl) . '|' . parse_url($form['action'], PHP_URL_PATH) . '|' . ($hidden['action'] ?? '') . '|' . implode(',', $names);
                if (isset($tested[$key])) {
                    continue;
                }
                $tested[$key] = true;
                $before = sec_t_fingerprint();
                $cl->post($form['action'], $hidden, false, false);
                assert_status(419, $cl, "不帶 CSRF token 送出 {$page} 的表單（action={$form['action']}）");
                $cl->post($form['action'], $hidden + ['_csrf' => str_repeat('0', 64)], false, false);
                assert_status(419, $cl, "偽造 CSRF token 送出 {$form['action']}");
                assert_eq($before, sec_t_fingerprint(), "被拒絕的請求不應改變資料（{$form['action']}）");
                $scripts[ltrim((string)parse_url($form['action'], PHP_URL_PATH), '/')] = true;
            }
        }
    }
    $expected = ['logout.php', 'login.php', 'register.php', 'forgot-password.php', 'login-otp.php', 'verify-email.php', 'reset-password.php', 'appeal.php',
                 'profile.php', 'notifications.php', 'sell.php', 'listing-edit.php', 'wishlist.php', 'note-new.php', 'note-edit.php', 'order-new.php',
                 'order.php', 'review.php', 'report.php', 'admin/user.php', 'admin/listings.php', 'admin/notes.php', 'admin/reviews.php',
                 'admin/report.php', 'admin/appeals.php'];
    foreach ($expected as $s) {
        assert_true(isset($scripts[$s]), "巡檢應涵蓋 {$s} 的 POST 表單（實際涵蓋：" . implode(', ', array_keys($scripts)) . '）');
    }
    assert_true(count($tested) >= 30, '巡檢的表單數過少：' . count($tested));
    file_put_contents(BASE_PATH . '/storage/logs/security_csrf_forms.txt', implode(PHP_EOL, array_map(fn($k) => preg_replace('~^\d+\|~', '', $k), array_keys($tested))) . PHP_EOL);

    // AJAX 用的 X-CSRF-Token 標頭偽造也被拒絕
    $before = sec_t_fingerprint();
    $bc->csrf = str_repeat('a', 64);
    $res = $bc->json('POST', 'wishlist.php', ['action' => 'add', 'isbn' => '9789863479406']);
    assert_status(419, $bc);
    assert_eq(false, $res['ok'] ?? null);
    assert_eq($before, sec_t_fingerprint());
});

test('AC-SEC-16 會改資料的動作不接受 GET；原始碼中每個 POST 表單都有 csrf_field()、沒有 SKIP_CSRF 繞過', function () {
    $seller = make_user();
    $buyer = make_user();
    $p = make_product((int)$seller['id']);
    $order = make_order($p, (int)$buyer['id'], 'completed');
    $note = sec_t_note((int)$seller['id']);
    $wid = db_insert('INSERT INTO wishlists (user_id, isbn13, title_hint) VALUES (?, ?, ?)', [(int)$buyer['id'], '9789863120001', 'x']);
    notify((int)$buyer['id'], 'account', 'GET 測試通知', 'index.php');
    $nid = (int)db_value('SELECT MAX(id) FROM notifications WHERE user_id = ?', [(int)$buyer['id']]);
    $sc = login_as($seller);
    $bc = login_as($buyer);
    $before = sec_t_fingerprint();
    $sc->get('listing-edit.php', ['id' => $p['id'], 'action' => 'remove']);
    $sc->get('note-edit.php', ['id' => $note['id'], 'action' => 'delete']);
    $bc->get('wishlist.php', ['action' => 'delete', 'id' => $wid]);
    $bc->get('notifications.php', ['action' => 'read_all']);
    $bc->get('notifications.php', ['action' => 'open', 'id' => $nid]);
    $bc->get('review.php', ['order_id' => $order['id'], 'rating' => '5', 'comment' => 'GET']);
    assert_status(405, $bc, 'review.php 只接受 POST');
    $bc->get('order.php', ['id' => $order['id'], 'action' => 'message', 'body' => 'GET 留言']);
    $bc->get('logout.php');
    assert_status(405, $bc);
    assert_eq($before, sec_t_fingerprint(), 'GET 請求不應改變任何資料');

    // 原始碼靜態檢查
    $files = array_merge(glob(BASE_PATH . '/public/*.php') ?: [], glob(BASE_PATH . '/public/admin/*.php') ?: [], glob(BASE_PATH . '/src/*.php') ?: []);
    foreach ($files as $f) {
        $src = (string)file_get_contents($f);
        $name = str_replace(BASE_PATH . '/', '', str_replace('\\', '/', $f));
        assert_false(preg_match('~define\s*\(\s*[\'"]SKIP_CSRF~', $src), "{$name} 不可定義 SKIP_CSRF");
        $forms = preg_match_all('~<form\b[^>]*method="post"~i', $src);
        $csrf = preg_match_all('~csrf_field\(\)~', $src);
        // layout.php 的登出表單與 csrf.php 的定義不算
        if ($forms > 0) {
            assert_true($csrf >= $forms, "{$name}：POST 表單 {$forms} 個，但 csrf_field() 只有 {$csrf} 個");
        }
        assert_false((bool)preg_match('~<form\b[^>]*method="(?!post|get)~i', $src), "{$name} 有非 GET/POST 的表單");
    }
});

// ---------------------------------------------------------------- 授權／IDOR

test('AC-SEC-17 越權存取：別人的訂單、商品編輯、共筆編輯、願望清單、通知、評價、檢舉、後台一律被拒且資料不變', function () {
    $seller = make_user();
    $buyer = make_user();
    $mallory = make_user();
    $p = make_product((int)$seller['id']);
    $order = make_order($p, (int)$buyer['id'], 'pending');
    $done = make_order(make_product((int)$seller['id'], ['status' => 'sold']), (int)$buyer['id'], 'completed');
    $note = sec_t_note((int)$seller['id']);
    $takenDown = make_product((int)$seller['id'], ['status' => 'taken_down']);
    $wid = db_insert('INSERT INTO wishlists (user_id, isbn13, title_hint) VALUES (?, ?, ?)', [(int)$buyer['id'], '9789863120001', 'x']);
    notify((int)$buyer['id'], 'account', 'IDOR 測試通知', 'index.php');
    $nid = (int)db_value('SELECT MAX(id) FROM notifications WHERE user_id = ?', [(int)$buyer['id']]);
    $mc = login_as($mallory);
    $before = sec_t_fingerprint();

    $mc->get('order.php', ['id' => $order['id']]);
    assert_status(403, $mc, '第三人看訂單');
    assert_not_contains('週三中午圖書館門口', $mc->body, '403 頁不可洩漏訂單內容');
    foreach (['confirm', 'cancel', 'complete', 'message'] as $act) {
        $mc->post('order.php?id=' . $order['id'], ['action' => $act, 'reason' => '越權取消', 'body' => '越權留言'], false);
        assert_status(403, $mc, "第三人 {$act} 訂單");
    }
    $mc->get('listing-edit.php', ['id' => $p['id']]);
    assert_status(403, $mc);
    foreach (['remove', 'relist', 'save'] as $act) {
        $mc->post('listing-edit.php?id=' . $p['id'], ['action' => $act, 'title' => '被改掉', 'edition' => '1', 'condition_grade' => 'good', 'price' => '1', 'trade_methods' => ['meetup']], false);
        assert_status(403, $mc, "越權 {$act} 商品");
    }
    $mc->get('note-edit.php', ['id' => $note['id']]);
    assert_status(403, $mc);
    $mc->post('note-edit.php?id=' . $note['id'], ['action' => 'delete'], false);
    assert_status(403, $mc);
    $mc->post('wishlist.php', ['action' => 'delete', 'id' => (string)$wid], false);
    assert_status(404, $mc, '刪除別人的願望');
    $mc->post('notifications.php', ['action' => 'open', 'id' => (string)$nid], false);
    assert_contains('notifications.php', $mc->headers['location'] ?? '', '開啟別人的通知只會回到自己的通知頁');
    $mc->post('review.php', ['order_id' => (string)$done['id'], 'rating' => '1', 'comment' => '越權評價'], false);
    assert_status(403, $mc, '非當事人評價');
    $mc->get('report.php', ['type' => 'order', 'id' => $order['id']]);
    assert_status(403, $mc, '非當事人檢舉訂單');
    $mc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => (string)$takenDown['id'], 'content' => '這不是我的商品但我想申訴看看']);
    assert_contains('找不到您被下架的商品或共筆', $mc->body, '不能對別人的下架內容申訴');
    $mc->get('order-new.php', ['product_id' => $takenDown['id']]);
    assert_not_contains('<form method="post"', preg_replace('~<form method="post" action="[^"]*logout\.php".*?</form>~s', '', $mc->body), '違規下架商品不能下單');

    // 一般會員進後台（GET 與 POST）
    foreach (['admin/index.php', 'admin/users.php', 'admin/user.php?id=' . $buyer['id'], 'admin/listings.php', 'admin/notes.php', 'admin/reviews.php',
              'admin/reports.php', 'admin/report.php?id=1', 'admin/appeals.php', 'admin/logs.php'] as $page) {
        $mc->get($page);
        assert_status(403, $mc, $page);
    }
    $mc->post('admin/user.php?id=' . $buyer['id'], ['action' => 'block', 'reason' => '越權封鎖'], false);
    assert_status(403, $mc);
    $mc->post('admin/listings.php', ['action' => 'takedown', 'product_id' => (string)$p['id'], 'reason' => '越權下架'], false);
    assert_status(403, $mc);
    assert_eq($before, sec_t_fingerprint(), '所有越權請求都不應改變資料');

    // 未登入
    $anon = new TestClient();
    foreach (['order.php?id=' . $order['id'], 'listing-edit.php?id=' . $p['id'], 'admin/index.php', 'profile.php', 'wishlist.php'] as $page) {
        $anon->get($page, [], false);
        assert_eq(302, $anon->status, $page);
        assert_contains('login.php', $anon->headers['location'] ?? '', $page);
    }
    foreach (['api/isbn.php?isbn=9789863120001', 'api/price.php?isbn=9789863120001&condition=good'] as $api) {
        $anon->get($api);
        assert_status(401, $anon, $api);
    }
});

test('AC-SEC-18 越權存取：檢舉頁不可洩漏一般人看不到的內容（已下架商品、違規下架共筆、隱藏評價、未驗證帳號）', function () {
    $owner = make_user();
    $viewer = make_user();
    $buyer = make_user();
    $removed = make_product((int)$owner['id'], ['status' => 'removed', 'title' => '秘密下架書名-' . bin2hex(random_bytes(2))]);
    $takenDown = make_product((int)$owner['id'], ['status' => 'taken_down', 'title' => '秘密違規書名-' . bin2hex(random_bytes(2))]);
    $hiddenNote = sec_t_note((int)$owner['id'], ['status' => 'hidden', 'title' => '審查中共筆-' . bin2hex(random_bytes(2))]);
    $removedNote = sec_t_note((int)$owner['id'], ['status' => 'removed', 'title' => '秘密刪除共筆-' . bin2hex(random_bytes(2))]);
    $tdNote = sec_t_note((int)$owner['id'], ['status' => 'taken_down', 'title' => '秘密下架共筆-' . bin2hex(random_bytes(2))]);
    $order = make_order(make_product((int)$owner['id'], ['status' => 'sold']), (int)$buyer['id'], 'completed');
    $hiddenReview = sec_t_review($order, (int)$owner['id'], '被管理員隱藏的辱罵評語', 1);
    $unverified = make_user(['nickname' => '未驗證帳號-' . bin2hex(random_bytes(2))]);
    db_exec('UPDATE users SET email_verified_at = NULL WHERE id = ?', [(int)$unverified['id']]);
    $blockedSeller = make_user(['status' => 'blocked']);
    $blockedProduct = make_product((int)$blockedSeller['id'], ['title' => '停權賣家書名-' . bin2hex(random_bytes(2))]);

    $vc = login_as($viewer);
    $cases = [
        ['product', $removed['id'], $removed['title']], ['product', $takenDown['id'], $takenDown['title']],
        ['product', $blockedProduct['id'], $blockedProduct['title']],
        ['note', $removedNote['id'], $removedNote['title']], ['note', $tdNote['id'], $tdNote['title']],
        ['review', $hiddenReview['id'], '被管理員隱藏的辱罵評語'], ['user', $unverified['id'], $unverified['nickname']],
    ];
    foreach ($cases as [$type, $id, $secret]) {
        $vc->get('report.php', ['type' => $type, 'id' => $id]);
        assert_status(404, $vc, "report.php?type={$type}&id={$id}");
        assert_not_contains($secret, $vc->body, "report.php 洩漏了 {$type} 的內容");
    }
    // 對照：一般頁面本來就看不到
    $vc->get('listing.php', ['id' => $removed['id']]);
    assert_status(404, $vc);
    $vc->get('note.php', ['id' => $hiddenNote['id']]);
    assert_status(404, $vc);
    $vc->get('user.php', ['id' => $unverified['id']]);
    assert_status(404, $vc);
    // 公開內容仍可正常檢舉
    $pub = make_product((int)$owner['id']);
    $vc->get('report.php', ['type' => 'product', 'id' => $pub['id']]);
    assert_status(200, $vc);
    assert_contains('送出檢舉', $vc->body);
    $vc->get('report.php', ['type' => 'user', 'id' => $blockedSeller['id']]);
    assert_status(200, $vc, '被封鎖的使用者公開頁本來就看得到，可以檢舉');
    // 檢舉審查中（hidden）的共筆：其他人仍可補充檢舉（AC-ADM-07 的流程），但頁面不顯示外部連結與說明
    $vc->get('report.php', ['type' => 'note', 'id' => $hiddenNote['id']]);
    assert_status(200, $vc);
    assert_not_contains((string)$hiddenNote['external_url'], $vc->body);
    // 管理員仍可檢視
    $ac = login_as(make_admin());
    $ac->get('report.php', ['type' => 'product', 'id' => $takenDown['id']]);
    assert_status(200, $ac);
    assert_contains('不需要再檢舉', $ac->body);
});

// ---------------------------------------------------------------- 重新導向、Session、暴力破解

test('AC-SEC-19 開放式重新導向：登入後的 next 參數無法導向外部網站（含反斜線、Tab 等瀏覽器正規化繞過）', function () {
    $payloads = ['https://evil.example/', '//evil.example', '/\\evil.example', "/\t/evil.example", "/\n/evil.example", '\\\\evil.example',
                 '\\/evil.example', '/\\/evil.example', "\t//evil.example", 'javascript:alert(1)', ' //evil.example', "/%09/evil.example", '///evil.example'];
    $isLocal = fn(string $loc): bool => (bool)preg_match('~^/(?![/\\\\])[^\x00-\x20\x7F\\\\]*$~', $loc);
    foreach ($payloads as $n) {
        $loc = url(safe_next($n));
        assert_true($isLocal($loc), 'safe_next 應拒絕 ' . json_encode($n) . '，實際 ' . json_encode($loc));
    }
    assert_eq('/orders.php?tab=sell', url(safe_next('/orders.php?tab=sell')), '站內路徑應保留');
    assert_eq('/order.php?id=3#messages', url(safe_next('order.php?id=3#messages')));

    $u = make_user();
    foreach (['/\\evil.example', "/\t/evil.example", 'https://evil.example/'] as $n) {
        $c = new TestClient();
        $c->get('login.php', ['next' => $n]);
        $c->post('login.php', ['email' => $u['email'], 'password' => $u['password'], 'next' => $n]);
        assert_contains('login-otp.php', $c->url);
        $c->post('login-otp.php', ['code' => mail_code_for($u['email'])], false);
        assert_eq(302, $c->status);
        $loc = $c->headers['location'] ?? '';
        assert_true($isLocal($loc), '登入後導向 ' . json_encode($n) . ' → Location ' . json_encode($loc) . ' 不是站內路徑');
    }
    // 後台表單的 return 參數
    $ac = login_as(make_admin());
    $ac->post('admin/reviews.php', ['review_id' => '999999', 'action' => 'hide', 'return' => '/\\evil.example'], false);
    assert_true($isLocal($ac->headers['location'] ?? ''), 'admin return 參數');
});

test('AC-SEC-20 Session：Cookie 為 HttpOnly＋SameSite=Lax；不接受外部指定的 Session ID；登入換新 ID；登出後舊 ID 失效', function () {
    $r = sec_t_raw('login.php', ['Cookie: TXSESSID=attackerchosensessionid0123456789']);
    $cookies = array_values(array_filter($r['headers'], fn($h) => stripos($h, 'Set-Cookie: TXSESSID=') === 0));
    assert_true($cookies !== [], '應發新的 Session Cookie（use_strict_mode）');
    assert_not_contains('attackerchosensessionid', $cookies[0], '不可沿用攻擊者指定的 Session ID');
    assert_contains('HttpOnly', $cookies[0]);
    assert_contains('SameSite=Lax', $cookies[0]);

    $u = make_user();
    $c = new TestClient();
    $c->get('login.php');
    $before = sec_t_session_id($c);
    login_as($u, $c);
    $after = sec_t_session_id($c);
    assert_true($before !== null && $after !== null && $before !== $after, '登入後應換新的 Session ID（防 Session fixation）');
    $c->get('notifications.php');
    assert_status(200, $c);
    $c->post('logout.php');
    $old = sec_t_raw('notifications.php', ['Cookie: TXSESSID=' . $after]);
    assert_eq(302, $old['status'], '登出後舊 Session ID 不可再使用');
    assert_true((bool)array_filter($old['headers'], fn($h) => stripos($h, 'Location:') === 0 && str_contains($h, 'login.php')));
});

test('AC-SEC-21 暴力破解：同一信箱 15 分鐘內失敗 10 次即暫停登入（正確密碼也不放行、不寄驗證碼）', function () {
    $u = make_user();
    $c = new TestClient();
    for ($i = 1; $i <= 10; $i++) {
        $c->post('login.php', ['email' => $u['email'], 'password' => 'Wrong' . $i . 'pass']);
        assert_contains('信箱或密碼錯誤', $c->body, "第 {$i} 次");
    }
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('登入失敗次數過多', $c->body);
    assert_true(last_mail_to($u['email']) === null, '暫停期間不應寄出登入驗證碼');
    // 修改密碼頁的「目前密碼」也共用同一個限制（已登入者不能藉此猜密碼）
    db_exec('DELETE FROM login_attempts WHERE email = ?', [$u['email']]);
    $lc = login_as($u);
    for ($i = 1; $i <= 10; $i++) {
        $lc->post('profile.php', ['action' => 'password', 'current_password' => 'Wrong' . $i . 'pass', 'new_password' => 'Newpass123', 'new_password_confirm' => 'Newpass123']);
    }
    $lc->post('profile.php', ['action' => 'password', 'current_password' => $u['password'], 'new_password' => 'Newpass123', 'new_password_confirm' => 'Newpass123']);
    assert_contains('密碼錯誤次數過多', $lc->body);
    assert_true(password_verify($u['password'], (string)db_value('SELECT password_hash FROM users WHERE id = ?', [(int)$u['id']])), '密碼不應被改掉');
    db_exec('DELETE FROM login_attempts WHERE email = ?', [$u['email']]);   // 避免影響同一 IP 的其他測試
});

test('AC-SEC-22 驗證碼並行猜測：最後一次機會已被同時進行的請求用掉時，正確的驗證碼也不能通過（原子化計次）', function () {
    $u = make_user();
    $c = new TestClient();
    $c->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('login-otp.php', $c->url);
    $code = (string)mail_code_for($u['email']);
    $codeId = (int)db_value("SELECT id FROM email_codes WHERE user_id = ? AND purpose = 'login' AND consumed_at IS NULL ORDER BY id DESC LIMIT 1", [(int)$u['id']]);
    db_exec('UPDATE email_codes SET attempts = 4 WHERE id = ?', [$codeId]);   // 已輸錯 4 次，只剩最後 1 次

    // 模擬「另一個同時送出的猜測請求」正在使用第 5 次機會：在測試端交易中把 attempts 改為 5 並持有列鎖
    $pdo = db();
    $pdo->beginTransaction();
    db_exec('UPDATE email_codes SET attempts = 5 WHERE id = ?', [$codeId]);
    $ch = curl_init(rtrim((string)getenv('TEST_BASE_URL'), '/') . '/login-otp.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIEFILE => $c->cookieFile, CURLOPT_COOKIEJAR => $c->cookieFile,
        CURLOPT_POSTFIELDS => http_build_query(['code' => $code, '_csrf' => $c->csrf]),
    ]);
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $t0 = microtime(true);
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running && microtime(true) - $t0 < 1.5);
    $pdo->commit();   // 另一個請求的第 5 次猜測（錯誤）完成
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $body = (string)curl_multi_getcontent($ch);
    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);
    unset($ch);

    assert_true($status !== 302, '已用完 5 次機會，正確驗證碼也不應登入成功（HTTP ' . $status . '）');
    assert_contains('驗證碼已失效', $body);
    $c->get('notifications.php');
    assert_contains('login.php', $c->url, '不應處於登入狀態');

    // 一般情況（無並行）行為不變：輸錯 2 次後輸入正確驗證碼可登入，且 attempts 只記錄錯誤次數
    $u2 = make_user();
    $c2 = new TestClient();
    $c2->post('login.php', ['email' => $u2['email'], 'password' => $u2['password']]);
    $code2 = (string)mail_code_for($u2['email']);
    $wrong = $code2 === '000000' ? '111111' : '000000';
    $c2->post('login-otp.php', ['code' => $wrong]);
    assert_contains('剩餘 4 次', $c2->body);
    $c2->post('login-otp.php', ['code' => $wrong]);
    assert_contains('剩餘 3 次', $c2->body);
    $c2->post('login-otp.php', ['code' => $code2]);
    assert_contains('登入成功', $c2->body);
    assert_eq(2, (int)db_value("SELECT attempts FROM email_codes WHERE user_id = ? AND purpose = 'login' ORDER BY id DESC LIMIT 1", [(int)$u2['id']]));
    // 用過的驗證碼不能在下一次登入重複使用
    $c3 = new TestClient();
    $c3->post('login.php', ['email' => $u2['email'], 'password' => $u2['password']]);
    if (mail_code_for($u2['email']) !== $code2) {
        $c3->post('login-otp.php', ['code' => $code2]);
        assert_contains('驗證碼錯誤', $c3->body);
        $c3->get('notifications.php');
        assert_contains('login.php', $c3->url);
    }
});

// ---------------------------------------------------------------- 標頭、敏感檔案、錯誤訊息、SQL 靜態檢查

test('AC-SEC-23 安全標頭：一般頁、錯誤頁、JSON 都有 CSP、X-Frame-Options、nosniff；不顯示 PHP 版本；頁面沒有 inline script', function () {
    $u = make_user();
    $c = login_as($u);
    $anon = new TestClient();
    $checks = [
        [$anon, 'GET', 'index.php', 200], [$anon, 'GET', 'login.php', 200], [$anon, 'GET', 'listing.php?id=99999999', 404],
        [$anon, 'GET', 'api/price.php?isbn=9789863120001&condition=good', 401], [$anon, 'POST', 'login.php', 419],
        [$c, 'GET', 'notifications.php', 200], [$c, 'GET', 'admin/index.php', 403], [$c, 'GET', 'api/price.php?isbn=bad&condition=good', 400],
        [$c, 'GET', 'search.php?q=test', 200], [$c, 'GET', 'notes.php', 200], [$c, 'GET', 'sell.php', 200], [$c, 'GET', 'profile.php', 200],
    ];
    foreach ($checks as [$cl, $method, $page, $status]) {
        $method === 'POST' ? $cl->post($page, [], false, false) : $cl->get($page);
        assert_status($status, $cl, $page);
        $csp = $cl->headers['content-security-policy'] ?? '';
        foreach (["default-src 'self'", "script-src 'self'", "frame-ancestors 'none'", "object-src 'none'", "base-uri 'self'", "form-action 'self'"] as $d) {
            assert_contains($d, $csp, "{$page} 的 CSP");
        }
        assert_false((bool)preg_match("~script-src[^;]*'unsafe-(inline|eval)'~", $csp), "{$page} 的 script-src 不可允許 unsafe-inline/eval");
        assert_eq('DENY', $cl->headers['x-frame-options'] ?? '', "{$page} X-Frame-Options");
        assert_eq('nosniff', $cl->headers['x-content-type-options'] ?? '', "{$page} X-Content-Type-Options");
        assert_eq('same-origin', $cl->headers['referrer-policy'] ?? '', "{$page} Referrer-Policy");
        assert_false(isset($cl->headers['x-powered-by']), "{$page} 不應送出 X-Powered-By（洩漏 PHP 版本）");
        if (str_contains($cl->headers['content-type'] ?? '', 'text/html')) {
            assert_false((bool)preg_match('~<script\b(?![^>]*\bsrc=)~i', $cl->body), "{$page} 有 inline script（違反 CSP）");
            assert_false((bool)preg_match('~<[a-z][^>]*\son[a-z]+\s*=~i', $cl->body), "{$page} 有 on* 事件屬性（違反 CSP）");
        }
    }
    // 原始碼中沒有 inline script／事件屬性
    foreach (array_merge(glob(BASE_PATH . '/public/*.php') ?: [], glob(BASE_PATH . '/public/admin/*.php') ?: [], glob(BASE_PATH . '/src/*.php') ?: []) as $f) {
        $src = (string)file_get_contents($f);
        assert_false((bool)preg_match('~<script\b(?![^>]*\bsrc=)~i', $src), basename($f) . ' 有 inline script');
        assert_false((bool)preg_match('~<[a-z][^>]*\son(click|load|error|submit|change|mouseover)\s*=~i', $src), basename($f) . ' 有 on* 屬性');
    }
});

test('AC-SEC-24 敏感檔案：.env、src、storage、database 等無法從網址讀取；.htaccess 擋下對應目錄', function () {
    foreach (['.env', '../.env', '%2e%2e/.env', '..%2f.env', 'src/config.php', '../src/config.php', 'storage/logs/app.log', '../storage/logs/app.log',
              'database/schema.sql', '../database/schema.sql', 'tests/run.php', '../composer.json', 'assets/../../.env', 'admin/../../.env'] as $path) {
        $r = sec_t_raw($path);
        // PHP 內建伺服器對不存在的路徑會改執行 public/index.php（回首頁）；檔案內容本身絕不能被送出
        assert_true(in_array($r['status'], [403, 404], true) || ($r['status'] === 200 && str_contains($r['body'], '二手教科書與共筆智慧媒合')),
            "{$path} 應為 403/404 或回到首頁，實際 {$r['status']}");
        foreach (['DB_PASS', 'APP_KEY', 'CREATE TABLE', 'function env(', 'RewriteEngine'] as $secret) {
            assert_not_contains($secret, $r['body'], "{$path} 洩漏內容");
        }
    }
    $r = sec_t_raw('assets/');
    assert_true($r['status'] !== 200 || !str_contains($r['body'], 'Index of'), '不可列出目錄');

    // Apache 部署（XAMPP）：靠 .htaccess 擋下（PHP 內建伺服器只開放 public/）
    $root = (string)file_get_contents(BASE_PATH . '/.htaccess');
    assert_contains('RewriteRule ^(src|database|scripts|tests|storage|docs|vendor)(/|$) - [F,L]', $root);
    assert_contains('<FilesMatch "^\.|\.(sql|log|md|json|lock|ps1|sh|ini)$">', $root);
    foreach (['src', 'storage', 'database', 'scripts', 'tests', 'docs'] as $dir) {
        assert_contains('Require all denied', (string)@file_get_contents(BASE_PATH . "/{$dir}/.htaccess"), "{$dir}/.htaccess");
    }
    $pub = (string)file_get_contents(BASE_PATH . '/public/.htaccess');
    assert_contains('Options -Indexes', $pub);
    assert_contains('<FilesMatch "^\.">', $pub);
    foreach (scandir(BASE_PATH . '/public') ?: [] as $f) {
        assert_false((bool)preg_match('~(^\.env|\.(sql|log|bak|env|zip|ini)$)~i', $f), "public/ 不可放敏感檔案：{$f}");
    }
    assert_contains("\n.env\n", "\n" . str_replace("\r", '', (string)file_get_contents(BASE_PATH . '/.gitignore')), '.env 必須列在 .gitignore');
});

test('AC-SEC-25 SQL 靜態檢查：SQL 字串中串接的變數只有白名單（WHERE 片段／排序／欄位名稱），使用者輸入一律走預處理參數', function () {
    // 這些變數都已人工審查：內容只來自程式內固定字串（例如 ['p.status = ?', …] 的 implode、match 白名單），不含使用者輸入
    $allowed = ['whereSql', 'orderBy', 'col', 'column', 'mine', 'other', 'where', 'from', 'order', 'sql', 'name', 'host', 'port'];
    $found = [];
    $files = array_merge(glob(BASE_PATH . '/public/*.php') ?: [], glob(BASE_PATH . '/public/*/*.php') ?: [], glob(BASE_PATH . '/src/*.php') ?: []);
    foreach ($files as $f) {
        $name = str_replace('\\', '/', substr($f, strlen(BASE_PATH) + 1));
        foreach (file($f) ?: [] as $no => $line) {
            if (!preg_match('~\b(SELECT|UPDATE|INSERT INTO|DELETE FROM|WHERE|ORDER BY|DROP DATABASE|CREATE DATABASE|USE)\b~', $line)) {
                continue;
            }
            assert_false((bool)preg_match('~\$_(GET|POST|REQUEST|COOKIE|SERVER)|\binput(_int)?\(~', $line), "{$name}:" . ($no + 1) . ' 的 SQL 直接使用輸入值');
            preg_match_all('~\{\$(\w+)\}|[\'"]\s*\.\s*\$(\w+)|\$(\w+)\s*\.\s*[\'"]~', $line, $m, PREG_SET_ORDER);
            foreach ($m as $mm) {
                $var = $mm[1] ?: ($mm[2] ?? '') ?: ($mm[3] ?? '');
                if ($var !== '' && preg_match('~(SELECT|UPDATE|INSERT|DELETE|WHERE|ORDER|DATABASE|USE)~', $line)) {
                    $found[] = $var;
                    assert_true(in_array($var, $allowed, true), "{$name}:" . ($no + 1) . " SQL 中串接了未審查的變數 \${$var}");
                }
            }
        }
    }
    assert_true(count($found) > 0, '應找到白名單變數（確認掃描有作用）');
    // PDO 設定：真正的預處理（不模擬）、錯誤丟例外
    assert_eq(false, db()->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    assert_eq(PDO::ERRMODE_EXCEPTION, db()->getAttribute(PDO::ATTR_ERRMODE));
});
