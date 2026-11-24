<?php
declare(strict_types=1);
// 共筆分享（AC-NOTE）與價格建議 G3（AC-PRC）— notes-price 模組

require_once BASE_PATH . '/src/notes.php';

/** 公開列表上的共筆卡片數（搜尋框會回填關鍵字，所以不能只用關鍵字判斷有沒有結果） */
function np_card_count(string $html): int
{
    return substr_count($html, 'class="note-card"');
}

/** 隨機產生檢查碼正確的 ISBN-13（測試資料互不干擾） */
function np_isbn(): string
{
    $first12 = '978' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    return $first12 . isbn13_check_digit($first12);
}

function np_token(): string
{
    return 'np' . bin2hex(random_bytes(4));
}

/** 直接寫資料庫建立共筆 */
function np_make_note(int $userId, array $overrides = []): array
{
    $d = array_merge([
        'title'        => '測試共筆 ' . np_token(),
        'course_name'  => '資料庫系統',
        'professor'    => '王教授',
        'school'       => '測試大學',
        'description'  => '測試用說明',
        'external_url' => 'https://drive.google.com/file/d/np-test/view',
        'status'       => 'active',
    ], $overrides);
    $id = db_insert(
        'INSERT INTO notes (user_id, title, course_name, professor, school, description, external_url, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$userId, $d['title'], $d['course_name'], $d['professor'], $d['school'], $d['description'], $d['external_url'], $d['status']]
    );
    return db_one('SELECT * FROM notes WHERE id = ?', [$id]);
}

/** 新增／編輯共筆表單的合法輸入 */
function np_note_form(array $overrides = []): array
{
    return array_merge([
        'title'        => '期中考重點整理 ' . np_token(),
        'course_name'  => '微積分',
        'professor'    => '王教授',
        'school'       => '測試大學',
        'description'  => "第一章：極限\n第二章：導數",
        'external_url' => 'https://drive.google.com/file/d/np-demo-abc/view',
        'agree'        => '1',
    ], $overrides);
}

/**
 * 寫入成交紀錄：$prices 依序為較舊到較新，每筆相隔 3 天；
 * $condition 可為字串（全部相同）或陣列（逐筆指定，null = 沒有書況）
 */
function np_add_records(string $isbn, array $prices, string|array|null $condition = 'good', int $newestDaysAgo = 5, string $source = 'simulated'): void
{
    $count = count($prices);
    foreach (array_values($prices) as $i => $price) {
        $cond = is_array($condition) ? $condition[$i] : $condition;
        $daysAgo = $newestDaysAgo + ($count - 1 - $i) * 3;
        db_insert(
            "INSERT INTO price_records (isbn13, price, condition_grade, source, sold_at, note) VALUES (?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), '測試')",
            [$isbn, $price, $cond, $source, $daysAgo]
        );
    }
}

/** 建議區間的共同檢查：low ≤ median ≤ high、在中位數 ±15% 內、取整到 10 元 */
function np_assert_range(array $s, string $context = ''): void
{
    $p = $context !== '' ? "{$context}：" : '';
    assert_true($s['low'] !== null && $s['high'] !== null && $s['median'] !== null, $p . '應有區間');
    assert_true($s['low'] <= $s['median'] && $s['median'] <= $s['high'], $p . "應 low ≤ median ≤ high（{$s['low']} / {$s['median']} / {$s['high']}）");
    assert_true($s['low'] * 100 >= $s['median'] * 85, $p . "下限 {$s['low']} 不可低於中位數 {$s['median']} 的 85%");
    assert_true($s['high'] * 100 <= $s['median'] * 115, $p . "上限 {$s['high']} 不可高於中位數 {$s['median']} 的 115%");
    assert_true($s['low'] % 10 === 0 && $s['high'] % 10 === 0 && $s['median'] % 10 === 0, $p . '金額應取整到 10 元');
    assert_true(price_range_within_limit($s), $p . 'price_range_within_limit 應為 true');
}

/** 以陣列形式執行 CLI（不經過 shell，路徑含中文也沒問題），回傳 [exit code, 輸出] */
function np_run_cli(array $args): array
{
    $proc = proc_open(array_merge([PHP_BINARY], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, getenv());
    if (!is_resource($proc)) {
        fail('無法執行 ' . implode(' ', $args));
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string)$out];
}

// ====================================================================== 共筆

test('AC-NOTE-01 登入者以 https 外部連結分享共筆成功，並出現在公開列表', function () {
    $u = make_user(['school' => '測試大學' . np_token()]);
    $c = login_as($u);
    $c->get('note-new.php');
    assert_status(200, $c);
    assert_contains('V1.0 不開放檔案上傳', $c->body);
    assert_contains('value="' . e($u['school']) . '"', $c->body, '學校欄位應預設帶入使用者學校');
    assert_contains('我有權分享此內容，未侵害他人著作權', $c->body);

    $form = np_note_form();
    $c->post('note-new.php', $form);
    assert_contains('note.php?id=', $c->url, '分享成功應導到共筆頁');
    assert_contains('共筆已分享', $c->body);
    assert_contains(e($form['title']), $c->body);
    $row = db_one('SELECT * FROM notes WHERE title = ?', [$form['title']]);
    assert_true($row !== null, '應寫入資料庫');
    assert_eq('active', $row['status']);
    assert_eq((int)$u['id'], (int)$row['user_id']);
    assert_eq($form['external_url'], $row['external_url']);

    $guest = new TestClient();
    $guest->get('notes.php', ['q' => substr($form['title'], -10)]);
    assert_status(200, $guest);
    assert_contains(e($form['title']), $guest->body, '公開列表應出現新共筆');
    assert_contains('V1.0 不開放檔案上傳，請分享外部連結', $guest->body);
});

test('AC-NOTE-02 javascript:、data:、ftp: 等非 http/https 連結被拒絕', function () {
    $c = login_as(make_user());
    $bad = [
        'javascript:alert(1)',
        'JaVaScRiPt:alert(document.cookie)',
        'javascript://example.com/%0Aalert(1)',
        'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
        'ftp://files.example.com/notes.pdf',
        'drive.google.com/file/d/no-scheme',
        'https://',
        '',
    ];
    foreach ($bad as $url) {
        $form = np_note_form(['external_url' => $url]);
        $c->post('note-new.php', $form);
        assert_status(200, $c, "{$url} 應留在表單頁");
        assert_contains('note-new.php', $c->url, "{$url} 不應導向共筆頁");
        assert_contains('外部連結', $c->body);
        assert_eq(0, (int)db_value('SELECT COUNT(*) FROM notes WHERE title = ?', [$form['title']]), "「{$url}」不應建立共筆");
    }
    assert_false(is_valid_http_url('javascript:alert(1)'));
    assert_true(is_valid_http_url('http://hackmd.io/@demo/notes'));
});

test('AC-NOTE-03 未勾選著作權聲明被拒絕；缺標題、說明超過 2000 字也被拒絕', function () {
    $c = login_as(make_user());
    $form = np_note_form();
    unset($form['agree']);
    $c->post('note-new.php', $form);
    assert_contains('請勾選「我有權分享此內容，未侵害他人著作權」', $c->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM notes WHERE title = ?', [$form['title']]));

    $form = np_note_form(['agree' => '0']);
    $c->post('note-new.php', $form);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM notes WHERE title = ?', [$form['title']]), 'agree 不是 1 也要拒絕');

    $c->post('note-new.php', np_note_form(['title' => '']));
    assert_contains('請填寫標題', $c->body);

    $form = np_note_form(['description' => str_repeat('長', 2001)]);
    $c->post('note-new.php', $form);
    assert_contains('說明不可超過 2000 個字', $c->body);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM notes WHERE title = ?', [$form['title']]));
});

test('AC-NOTE-04 共筆頁的外部連結有 target=_blank 與 rel="noopener noreferrer nofollow ugc"，並提示自行判斷安全性', function () {
    $author = make_user(['nickname' => '共筆作者' . np_token()]);
    $note = np_make_note((int)$author['id'], ['external_url' => 'https://drive.google.com/file/d/np-rel-check/view?usp=sharing&x=1']);
    $c = new TestClient();
    $c->get('note.php', ['id' => $note['id']]);
    assert_status(200, $c);
    assert_true((bool)preg_match('~<a [^>]*href="' . preg_quote(e($note['external_url']), '~') . '"[^>]*target="_blank"[^>]*rel="noopener noreferrer nofollow ugc"~', $c->body),
        '外部連結的 <a> 應同時有 href、target="_blank" 與 rel="noopener noreferrer nofollow ugc"');
    assert_contains('外部連結，請自行判斷安全性', $c->body);
    assert_contains('user.php?id=' . $author['id'], $c->body, '作者暱稱應連到公開個人頁');
    assert_contains(e($author['nickname']), $c->body);
    assert_contains(e('report.php?type=note&id=' . $note['id']), $c->body, '應有檢舉連結');
    assert_not_contains('note-edit.php', $c->body, '非作者不應看到編輯');
});

test('AC-NOTE-05 非作者不能編輯或刪除別人的共筆（403）；未登入導向登入頁', function () {
    $author = make_user();
    $note = np_make_note((int)$author['id']);
    $other = login_as(make_user());
    $other->get('note-edit.php', ['id' => $note['id']]);
    assert_status(403, $other);
    $other->post('note-edit.php?id=' . $note['id'], np_note_form(['action' => 'update', 'title' => '被竄改的標題']));
    assert_status(403, $other);
    $other->post('note-edit.php?id=' . $note['id'], ['action' => 'delete']);
    assert_status(403, $other);
    $row = db_one('SELECT * FROM notes WHERE id = ?', [$note['id']]);
    assert_eq($note['title'], $row['title'], '標題不應被改');
    assert_eq('active', $row['status'], '不應被刪除');

    $other->get('note.php', ['id' => $note['id']]);
    assert_not_contains('note-edit.php', $other->body, '非作者在共筆頁不應看到編輯／刪除');

    $guest = new TestClient();
    $guest->get('note-edit.php', ['id' => $note['id']]);
    assert_contains('login.php', $guest->url);
    $guest->get('note-new.php');
    assert_contains('login.php', $guest->url, '未登入不能分享共筆');
    $guest->get('notes.php', ['tab' => 'mine']);
    assert_contains('login.php', $guest->url, '「我的共筆」需要登入');
});

test('AC-NOTE-06 作者可編輯；刪除（POST）後狀態為 removed，不再出現在列表與共筆頁', function () {
    $author = make_user();
    $c = login_as($author);
    $tok = np_token();
    $note = np_make_note((int)$author['id'], ['title' => '原標題 ' . $tok]);

    $c->get('note-edit.php', ['id' => $note['id']]);
    assert_status(200, $c);
    assert_contains(e('原標題 ' . $tok), $c->body);
    $c->post('note-edit.php?id=' . $note['id'], np_note_form(['action' => 'update', 'title' => '新標題 ' . $tok]));
    assert_contains('note.php?id=' . $note['id'], $c->url);
    assert_contains('共筆已更新', $c->body);
    assert_eq('新標題 ' . $tok, db_value('SELECT title FROM notes WHERE id = ?', [$note['id']]));

    $c->get('note.php', ['id' => $note['id']]);
    assert_contains('note-edit.php?id=' . $note['id'], $c->body, '作者應看到編輯');
    assert_contains('name="action" value="delete"', $c->body, '作者應看到刪除（POST 表單）');

    $c->get('note-edit.php', ['id' => $note['id'], 'action' => 'delete']);
    assert_eq('active', db_value('SELECT status FROM notes WHERE id = ?', [$note['id']]), 'GET 不可刪除');

    $c->post('note-edit.php?id=' . $note['id'], ['action' => 'delete']);
    assert_contains('notes.php', $c->url);
    assert_contains('共筆已刪除', $c->body);
    assert_eq('removed', db_value('SELECT status FROM notes WHERE id = ?', [$note['id']]));
    assert_not_contains($tok, $c->body, '「我的共筆」不應再列出已刪除的共筆');

    $guest = new TestClient();
    $guest->get('notes.php', ['q' => $tok]);
    assert_eq(0, np_card_count($guest->body), '公開列表不應出現已刪除的共筆');
    assert_not_contains(e('新標題 ' . $tok), $guest->body);
    $guest->get('note.php', ['id' => $note['id']]);
    assert_status(404, $guest);
    $c->get('note.php', ['id' => $note['id']]);
    assert_status(404, $c, '作者也看不到已刪除的共筆');
});

test('AC-NOTE-07 檢舉審查中（hidden）與違規下架（taken_down）的共筆：不在列表、一般人 404、作者與管理員可看並顯示狀態', function () {
    $author = make_user();
    $tok = np_token();
    $hidden = np_make_note((int)$author['id'], ['title' => '隱藏中 ' . $tok, 'status' => 'hidden']);
    $taken = np_make_note((int)$author['id'], ['title' => '已下架 ' . $tok, 'status' => 'taken_down']);

    $guest = new TestClient();
    $guest->get('notes.php', ['q' => $tok]);
    assert_eq(0, np_card_count($guest->body), '非公開共筆不應出現在列表');
    assert_not_contains(e('隱藏中 ' . $tok), $guest->body);
    assert_not_contains(e('已下架 ' . $tok), $guest->body);
    foreach ([$hidden, $taken] as $n) {
        $guest->get('note.php', ['id' => $n['id']]);
        assert_status(404, $guest, "訪客看 {$n['status']} 應 404");
    }
    $other = login_as(make_user());
    foreach ([$hidden, $taken] as $n) {
        $other->get('note.php', ['id' => $n['id']]);
        assert_status(404, $other, "其他會員看 {$n['status']} 應 404");
    }

    $c = login_as($author);
    $c->get('note.php', ['id' => $hidden['id']]);
    assert_status(200, $c);
    assert_contains('檢舉審查中', $c->body);
    assert_not_contains('note-edit.php?id=' . $hidden['id'], $c->body, '審查中不顯示編輯');
    $c->get('note.php', ['id' => $taken['id']]);
    assert_status(200, $c);
    assert_contains('違規下架', $c->body);
    assert_contains(e('appeal.php?type=takedown&related_id=' . $taken['id']), $c->body, '被下架者應看到申訴連結');

    $c->get('notes.php', ['tab' => 'mine']);
    assert_status(200, $c);
    assert_contains(e('隱藏中 ' . $tok), $c->body);
    assert_contains(e('已下架 ' . $tok), $c->body);
    assert_contains('檢舉審查中', $c->body);
    assert_contains(e('appeal.php?type=takedown&related_id=' . $taken['id']), $c->body);

    foreach ([$hidden, $taken] as $n) {
        $c->get('note-edit.php', ['id' => $n['id']]);
        assert_status(200, $c);
        assert_contains('無法編輯或刪除', $c->body);
        $c->post('note-edit.php?id=' . $n['id'], np_note_form(['action' => 'update', 'title' => '偷改 ' . $tok]));
        assert_status(403, $c, "{$n['status']} 不能編輯");
        $c->post('note-edit.php?id=' . $n['id'], ['action' => 'delete']);
        assert_status(403, $c, "{$n['status']} 不能刪除");
        assert_eq($n['status'], db_value('SELECT status FROM notes WHERE id = ?', [$n['id']]));
    }

    $admin = login_as(make_admin());
    $admin->get('note.php', ['id' => $taken['id']]);
    assert_status(200, $admin);
    assert_contains('違規下架', $admin->body);
});

test('AC-NOTE-08 被封鎖作者的共筆不出現在列表，詳細頁對一般人 404', function () {
    $author = make_user();
    $tok = np_token();
    $note = np_make_note((int)$author['id'], ['title' => '封鎖者的共筆 ' . $tok]);
    $guest = new TestClient();
    $guest->get('notes.php', ['q' => $tok]);
    assert_eq(1, np_card_count($guest->body), '封鎖前應看得到');
    assert_contains(e($note['title']), $guest->body);

    db_exec("UPDATE users SET status = 'blocked', blocked_reason = '測試' WHERE id = ?", [(int)$author['id']]);
    $guest->get('notes.php', ['q' => $tok]);
    assert_eq(0, np_card_count($guest->body), '封鎖後不應出現在列表');
    assert_not_contains(e($note['title']), $guest->body);
    $guest->get('notes.php');
    assert_not_contains($tok, $guest->body);
    $guest->get('note.php', ['id' => $note['id']]);
    assert_status(404, $guest);

    $admin = login_as(make_admin());
    $admin->get('note.php', ['id' => $note['id']]);
    assert_status(200, $admin, '管理員可檢視');
    assert_contains('作者帳號已被封鎖', $admin->body);
});

test('AC-NOTE-09 共筆標題、說明中的 XSS 字串會被跳脫，說明保留換行', function () {
    $c = login_as(make_user());
    $tok = np_token();
    $form = np_note_form([
        'title'       => '<script>alert("' . $tok . '")</script>',
        'course_name' => '<b>' . $tok . '</b>',
        'description' => "<img src=x onerror=alert('{$tok}')>\n第二行 {$tok}",
    ]);
    $c->post('note-new.php', $form);
    assert_contains('note.php?id=', $c->url);
    assert_not_contains('<script>alert("' . $tok, $c->body);
    assert_not_contains('<img src=x onerror', $c->body);
    assert_not_contains('<b>' . $tok, $c->body);
    assert_contains('&lt;script&gt;', $c->body);
    assert_contains('&lt;img src=x onerror=', $c->body);
    assert_true((bool)preg_match('~&gt;<br>\s*第二行~u', $c->body), '說明的換行應轉成 <br>');

    $guest = new TestClient();
    $guest->get('notes.php', ['q' => $tok]);
    assert_contains('&lt;script&gt;', $guest->body);
    assert_not_contains('<script>alert("' . $tok, $guest->body);
    assert_not_contains('<img src=x onerror', $guest->body);
});

test('AC-NOTE-10 依關鍵字、課程、教授、學校搜尋；萬用字元不會被當成萬用字元；分頁', function () {
    $author = make_user();
    $tok = np_token();
    $a = np_make_note((int)$author['id'], ['title' => '甲 ' . $tok, 'course_name' => '課程' . $tok, 'professor' => '甲教授', 'school' => '甲大學']);
    $b = np_make_note((int)$author['id'], ['title' => '乙 ' . $tok, 'course_name' => '乙課', 'professor' => '教授' . $tok, 'school' => '乙大學']);
    $d = np_make_note((int)$author['id'], ['title' => '丙 ' . $tok, 'course_name' => '丙課', 'professor' => '丙教授', 'school' => '學校' . $tok]);
    $g = new TestClient();

    $g->get('notes.php', ['q' => $tok]);
    foreach ([$a, $b, $d] as $n) {
        assert_contains(e($n['title']), $g->body, '關鍵字應找到 ' . $n['title']);
    }
    $g->get('notes.php', ['course' => '課程' . $tok]);
    assert_contains(e($a['title']), $g->body);
    assert_not_contains(e($b['title']), $g->body);
    $g->get('notes.php', ['professor' => '教授' . $tok]);
    assert_contains(e($b['title']), $g->body);
    assert_not_contains(e($a['title']), $g->body);
    $g->get('notes.php', ['school' => '學校' . $tok]);
    assert_contains(e($d['title']), $g->body);
    assert_not_contains(e($a['title']), $g->body);
    $g->get('notes.php', ['q' => '%' . $tok]);
    assert_not_contains(e($a['title']), $g->body, '「%」應被當成一般字元');
    $g->get('notes.php', ['q' => "' OR 1=1 -- "]);
    assert_status(200, $g, 'SQL 字元不應造成錯誤');

    $course = '分頁課' . $tok;
    for ($i = 1; $i <= NOTES_PER_PAGE + 1; $i++) {
        np_make_note((int)$author['id'], ['title' => "分頁 {$tok} #{$i}", 'course_name' => $course]);
    }
    $g->get('notes.php', ['course' => $course]);
    assert_eq(NOTES_PER_PAGE, substr_count($g->body, 'class="note-card"'), '第 1 頁應顯示 ' . NOTES_PER_PAGE . ' 筆');
    assert_contains('class="pagination"', $g->body);
    $g->get('notes.php', ['course' => $course, 'page' => 2]);
    assert_eq(1, substr_count($g->body, 'class="note-card"'), '第 2 頁應顯示 1 筆');
});

test('AC-NOTE-11 分享共筆的表單缺少 CSRF token 被拒絕（419）', function () {
    $c = login_as(make_user());
    $form = np_note_form();
    $c->post('note-new.php', $form, true, false);
    assert_status(419, $c);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM notes WHERE title = ?', [$form['title']]));
});

// ====================================================================== 價格建議

test('AC-PRC-01 歷史成交 ≥ 5 筆 → history；區間在中位數 ±15% 內、low ≤ median ≤ high、取整到 10 元', function () {
    $isbn = np_isbn();
    np_add_records($isbn, [300, 320, 340, 360, 380, 400, 900]);   // 含一筆極端值
    $s = price_suggest($isbn, 'good', null);
    assert_eq('history', $s['method']);
    assert_eq(7, $s['sample_size']);
    assert_eq(360, $s['median']);
    np_assert_range($s, 'history');
    assert_contains('依 7 筆歷史成交估算', $s['label']);
    assert_not_contains('規則估算', $s['label']);

    // 資料非常分散時，區間仍被夾在 ±15%
    $wide = np_isbn();
    np_add_records($wide, [100, 200, 400, 800, 1600]);
    $w = price_suggest($wide, 'good', 1000);
    assert_eq('history', $w['method'], '有 ≥ 5 筆歷史時即使有原價也用歷史資料');
    np_assert_range($w, '分散資料');
    assert_eq(340, $w['low']);
    assert_eq(460, $w['high']);

    // 資料完全一樣時，區間至少 ±5%
    $same = np_isbn();
    np_add_records($same, [500, 500, 500, 500, 500]);
    $t = price_suggest($same, 'good', null);
    np_assert_range($t, '集中資料');
    assert_true($t['low'] < 500 && $t['high'] > 500, '區間不應縮成一個點');

    // 隨機資料的性質檢查
    for ($k = 0; $k < 200; $k++) {
        $records = [];
        $count = random_int(5, 20);
        for ($i = 0; $i < $count; $i++) {
            $records[] = ['price' => random_int(20, 3000), 'condition_grade' => array_rand(PRICE_CONDITION_FACTORS)];
        }
        $cond = array_rand(PRICE_CONDITION_FACTORS);
        $r = price_suggest_from_records($records, $cond, null);
        assert_eq('history', $r['method']);
        np_assert_range($r, "隨機資料 #{$k}");
    }
});

test('AC-PRC-02 依書況係數換算成目標書況；超過 2 年的紀錄不採用；沒有書況的紀錄不換算', function () {
    $isbn = np_isbn();
    np_add_records($isbn, [400, 400, 400, 400, 400], 'new');
    np_add_records($isbn, [9990, 9990, 9990], 'good', 800);       // 2 年以前的紀錄，應忽略
    $new = price_suggest($isbn, 'new', null);
    assert_eq(5, $new['sample_size'], '只採用近 2 年的紀錄');
    assert_eq(400, $new['median']);
    $poor = price_suggest($isbn, 'poor', null);
    assert_eq(180, $poor['median'], '全新 400 換算成堪用應約 400 × 0.35 ÷ 0.8 ≈ 175 → 180');
    np_assert_range($poor, '換算後');

    $mixed = price_suggest_from_records([
        ['price' => 600, 'condition_grade' => 'new'],      // → good：450
        ['price' => 450, 'condition_grade' => 'good'],     // 450
        ['price' => 315, 'condition_grade' => 'poor'],     // → good：540
        ['price' => 500, 'condition_grade' => null],       // 不換算：500
        ['price' => 450, 'condition_grade' => 'fair'],     // → good：600
    ], 'good');
    assert_eq(500, $mixed['median']);
    np_assert_range($mixed, '混合書況');
});

test('AC-PRC-03 歷史資料不足 5 筆 → rule，label 含「規則估算」', function () {
    $isbn = np_isbn();
    np_add_records($isbn, [300, 330, 360]);
    $s = price_suggest($isbn, 'good', null);
    assert_eq('rule', $s['method']);
    assert_eq(3, $s['sample_size']);
    assert_eq(330, $s['median'], '沒有原價時以 1–4 筆紀錄的中位數為基準');
    assert_contains('規則估算', $s['label']);
    np_assert_range($s, '少量紀錄');

    $s = price_suggest($isbn, 'good', 1000);
    assert_eq('rule', $s['method']);
    assert_eq(600, $s['median'], '有原價時 = 原價 × 書況係數（良好 0.6）');
    assert_contains('規則估算', $s['label']);
    assert_eq(510, $s['low']);
    assert_eq(690, $s['high']);

    $s = price_suggest(np_isbn(), 'like_new', 800);
    assert_eq('rule', $s['method']);
    assert_eq(0, $s['sample_size']);
    assert_eq(560, $s['median']);
    assert_contains('規則估算', $s['label']);
    np_assert_range($s, '無紀錄有原價');

    $isbn4 = np_isbn();
    np_add_records($isbn4, [200, 210, 220, 230]);
    assert_eq('rule', price_suggest($isbn4, 'good')['method'], '4 筆仍是規則估算');
    np_add_records($isbn4, [240], 'good', 1);
    assert_eq('history', price_suggest($isbn4, 'good')['method'], '第 5 筆起改用歷史資料');
});

test('AC-PRC-04 完全沒有資料又沒有原價 → none，區間為 null 並提示輸入原價', function () {
    $s = price_suggest(np_isbn(), 'good', null);
    assert_eq('none', $s['method']);
    assert_eq(0, $s['sample_size']);
    assert_true($s['low'] === null && $s['high'] === null && $s['median'] === null);
    assert_contains('原價', $s['label']);
    assert_eq(['low', 'high', 'median', 'method', 'sample_size', 'label'], array_keys($s), '回傳欄位符合跨模組介面');
});

test('AC-PRC-05 api/price.php：回傳 JSON；ISBN／書況／原價格式錯誤 400；未登入 401', function () {
    $isbn = np_isbn();
    np_add_records($isbn, [500, 520, 540, 560, 580, 600]);

    $guest = new TestClient();
    $j = $guest->json('GET', 'api/price.php', ['isbn' => $isbn, 'condition' => 'good']);
    assert_status(401, $guest);
    assert_true($j !== null && $j['ok'] === false, '未登入應回 JSON 錯誤');

    $c = login_as(make_user());
    $j = $c->json('GET', 'api/price.php', ['isbn' => $isbn, 'condition' => 'good', 'original_price' => '900']);
    assert_status(200, $c);
    assert_contains('application/json', $c->headers['content-type'] ?? '');
    assert_true($j !== null && $j['ok'] === true, '應回 ok:true');
    assert_eq('history', $j['suggestion']['method']);
    assert_eq(6, $j['suggestion']['sample_size']);
    np_assert_range($j['suggestion'], 'API');
    assert_eq(price_suggest($isbn, 'good', 900), $j['suggestion'], 'API 結果應與 price_suggest 相同');

    $isbn10 = isbn13_to_10($isbn);
    $j = $c->json('GET', 'api/price.php', ['isbn' => $isbn10, 'condition' => 'good']);
    assert_status(200, $c, 'ISBN-10 應可轉換');
    assert_eq($isbn, $j['isbn13']);

    $j = $c->json('GET', 'api/price.php', ['isbn' => np_isbn(), 'condition' => 'fair']);
    assert_status(200, $c);
    assert_eq('none', $j['suggestion']['method']);

    $wrongCheck = substr($isbn, 0, 12) . (((int)$isbn[12] + 1) % 10);
    foreach (['123', 'abcdefghijklm', $wrongCheck, ''] as $bad) {
        $j = $c->json('GET', 'api/price.php', ['isbn' => $bad, 'condition' => 'good']);
        assert_status(400, $c, "ISBN「{$bad}」應回 400");
        assert_true($j !== null && $j['ok'] === false);
    }
    foreach (['mint', '', 'GOOD'] as $bad) {
        $c->json('GET', 'api/price.php', ['isbn' => $isbn, 'condition' => $bad]);
        assert_status(400, $c, "書況「{$bad}」應回 400");
    }
    foreach (['abc', '-5', '0', '12.5'] as $bad) {
        $c->json('GET', 'api/price.php', ['isbn' => $isbn, 'condition' => 'good', 'original_price' => $bad]);
        assert_status(400, $c, "原價「{$bad}」應回 400");
    }
});

test('AC-PRC-06 seed 可在空資料庫執行，產生示範帳號與 G3 模擬成交紀錄；回測達 20 筆中 ≥ 12 筆門檻', function () {
    $seedDb = 'tx_notes_seed';
    [$code, $out] = np_run_cli(['scripts/reset_db.php', '--db=' . $seedDb, '--seed']);
    assert_eq(0, $code, "reset_db --seed 應成功：{$out}");
    assert_contains('admin@demo.edu.tw', $out, '應印出示範帳號清單');
    assert_contains('Demo1234', $out);

    $pdo = new PDO('mysql:host=' . env('DB_HOST', '127.0.0.1') . ';port=' . env('DB_PORT', '3306') . ';dbname=' . $seedDb . ';charset=utf8mb4',
        env('DB_USER', 'root'), env('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $v = fn(string $sql) => $pdo->query($sql)->fetchColumn();
    assert_true((int)$v('SELECT COUNT(*) FROM users') >= 10, '至少 10 位會員');
    assert_eq(0, (int)$v("SELECT COUNT(*) FROM users WHERE email NOT LIKE '%@demo.edu.tw' OR email_verified_at IS NULL"), '信箱一律 @demo.edu.tw 且已驗證');
    assert_eq('admin', $v("SELECT role FROM users WHERE email = 'admin@demo.edu.tw'"));
    $hash = (string)$v("SELECT password_hash FROM users WHERE email = 'seller1@demo.edu.tw'");
    assert_true(password_verify('Demo1234', $hash), '示範密碼為 Demo1234');
    assert_true((int)$v('SELECT COUNT(*) FROM isbn_cache WHERE found = 1') >= 25, '至少 25 本書目');
    assert_true((int)$v('SELECT COUNT(*) FROM products') >= 35, '至少 35 筆商品');
    assert_eq(5, (int)$v('SELECT COUNT(DISTINCT status) FROM products'), '商品涵蓋 5 種狀態');
    assert_eq(4, (int)$v('SELECT COUNT(DISTINCT status) FROM orders'), '訂單涵蓋 4 種狀態');
    assert_eq(4, (int)$v('SELECT COUNT(DISTINCT status) FROM notes'), '共筆涵蓋 4 種狀態');
    assert_true((int)$v("SELECT COUNT(*) FROM products WHERE suggested_low IS NOT NULL AND suggested_high IS NOT NULL") >= 30, '商品應有上架當下的建議區間');
    foreach (['order_messages', 'reviews', 'wishlists', 'reports', 'appeals', 'notifications', 'admin_logs'] as $table) {
        assert_true((int)$v('SELECT COUNT(*) FROM ' . $table) > 0, "{$table} 應有資料");
    }
    assert_eq(0, (int)$v("SELECT COUNT(*) FROM price_records WHERE source = 'simulated' AND note <> '模擬資料'"), "模擬紀錄的 note 應為「模擬資料」");
    $perIsbn = $pdo->query("SELECT isbn13, COUNT(*) AS c, MIN(sold_at) AS first FROM price_records WHERE source = 'simulated' GROUP BY isbn13")->fetchAll();
    $enough = array_filter($perIsbn, fn($r) => $r['c'] >= 5 && $r['c'] <= 15);
    $few = array_filter($perIsbn, fn($r) => $r['c'] >= 1 && $r['c'] <= 4);
    assert_true(count($enough) >= 20, '至少 20 個 ISBN 各有 5–15 筆模擬成交紀錄');
    assert_true(count($few) >= 1, '應有只有 1–4 筆紀錄的 ISBN（展示規則估算）');
    assert_eq(0, (int)$v("SELECT COUNT(*) FROM price_records WHERE source = 'simulated' AND (sold_at < DATE_SUB(NOW(), INTERVAL 730 DAY) OR sold_at > NOW())"), '模擬紀錄應分布在過去 2 年內');

    [$code, $out] = np_run_cli(['scripts/price_backtest.php', '--db=' . $seedDb, '--n=20']);
    assert_eq(0, $code, "回測應通過 20/12 門檻：{$out}");
    assert_contains('以模擬資料驗證（price_records.source = simulated）', $out);
    assert_contains('門檻 B（20/12）通過', $out);
    assert_true(is_file(BASE_PATH . '/storage/logs/price_backtest_' . date('Y-m-d') . '.md'), '應產生 Markdown 報告');
    assert_true(is_file(BASE_PATH . '/storage/logs/price_backtest_' . date('Y-m-d') . '.csv'), '應產生 CSV 報告');
});
