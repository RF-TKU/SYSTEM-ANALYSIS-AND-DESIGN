<?php
declare(strict_types=1);
// 檢舉（RPT）、管理員後台與黑名單（ADM）、申訴（APL）— D4、G1、A8、部署決策 #5 #6 #7

require_once BASE_PATH . '/src/admin.php';

/** 建立共筆（notes 頁面由其他模組製作，這裡直接寫資料庫） */
function adm_t_note(int $userId, array $o = []): array
{
    $id = db_insert(
        'INSERT INTO notes (user_id, title, course_name, professor, school, description, external_url, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$userId, $o['title'] ?? '資料庫系統期中共筆', '資料庫系統', '王教授', '測試大學', '第 1–6 章重點整理', 'https://drive.example.com/n/' . bin2hex(random_bytes(3)), $o['status'] ?? 'active']
    );
    return db_one('SELECT * FROM notes WHERE id = ?', [$id]);
}

function adm_t_review(array $order, int $reviewerId, int $rating, string $comment = '', ?string $createdAt = null): array
{
    $isBuyer = $reviewerId === (int)$order['buyer_id'];
    $id = db_insert(
        'INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [(int)$order['id'], $reviewerId, $isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'], $isBuyer ? 'buyer' : 'seller', $rating, $comment, $createdAt ?? now()]
    );
    return db_one('SELECT * FROM reviews WHERE id = ?', [$id]);
}

function adm_t_report_count(int $reporterId, string $type, int $targetId): int
{
    return (int)db_value('SELECT COUNT(*) FROM reports WHERE reporter_id = ? AND target_type = ? AND target_id = ?', [$reporterId, $type, $targetId]);
}

function adm_t_notif_count(int $userId, string $type): int
{
    return (int)db_value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = ?', [$userId, $type]);
}

function adm_t_log_count(string $action, string $targetType, int $targetId): int
{
    return (int)db_value('SELECT COUNT(*) FROM admin_logs WHERE action = ? AND target_type = ? AND target_id = ?', [$action, $targetType, $targetId]);
}

/** 暫時把所有管理員降為一般會員（admin-setup 只在沒有管理員時可用），結束後還原 */
function adm_t_without_admins(callable $fn): void
{
    $ids = array_map(fn($r) => (int)$r['id'], db_all("SELECT id FROM users WHERE role = 'admin'"));
    db_exec("UPDATE users SET role = 'user' WHERE role = 'admin'");
    try {
        $fn();
    } finally {
        foreach ($ids as $id) {
            db_exec("UPDATE users SET role = 'admin' WHERE id = ?", [$id]);
        }
    }
}

const ADM_T_DETAIL = '賣家上架的是整本影印的盜版書，照片可以看到裝訂是影印店的膠裝。';

// ---------------------------------------------------------------- 檢舉

test('AC-RPT-01 檢舉商品侵權成功：被檢舉人由伺服器算出、導回商品頁', function () {
    $seller = make_user();
    $reporter = make_user();
    $p = make_product((int)$seller['id']);
    $c = login_as($reporter);
    $c->get('report.php', ['type' => 'product', 'id' => $p['id']]);
    assert_status(200, $c);
    assert_contains('盜版／侵權', $c->body);
    assert_not_contains('value="no_show"', $c->body, '商品檢舉不應出現放鳥選項');
    $c->post('report.php?type=product&id=' . $p['id'], ['reason' => 'infringement', 'detail' => ADM_T_DETAIL, 'reported_user_id' => (string)$reporter['id']], false);
    assert_eq(302, $c->status, '成功後應重新導向');
    assert_contains('listing.php?id=' . $p['id'], $c->headers['location'] ?? '');
    $r = db_one("SELECT * FROM reports WHERE reporter_id = ? AND target_type = 'product' AND target_id = ?", [(int)$reporter['id'], (int)$p['id']]);
    assert_true($r !== null, '應建立檢舉');
    assert_eq('open', $r['status']);
    assert_eq('infringement', $r['reason']);
    assert_eq((int)$seller['id'], (int)$r['reported_user_id'], 'reported_user_id 應為賣家（不可由表單指定）');
    assert_eq('available', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]), '商品檢舉不會自動下架');
});

test('AC-RPT-02 檢舉共筆後 notes.status 立即變 hidden，並通知作者', function () {
    $author = make_user();
    $reporter = make_user();
    $note = adm_t_note((int)$author['id']);
    $c = login_as($reporter);
    $c->get('report.php', ['type' => 'note', 'id' => $note['id']]);
    assert_contains('立即暫時下架', $c->body);
    $c->post('report.php?type=note&id=' . $note['id'], ['reason' => 'infringement', 'detail' => '這份共筆是直接掃描教科書全文，侵害著作權。'], false);
    assert_eq(302, $c->status);
    assert_eq('hidden', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]), '共筆應立即隱藏');
    assert_eq(1, adm_t_notif_count((int)$author['id'], 'content_takedown'), '應通知作者');
    $link = db_value("SELECT link FROM notifications WHERE user_id = ? AND type = 'content_takedown'", [(int)$author['id']]);
    assert_contains('appeal.php?type=takedown&related_id=' . $note['id'], (string)$link, '通知應附申訴入口');
});

test('AC-RPT-03 非訂單當事人不能檢舉該訂單', function () {
    $seller = make_user();
    $buyer = make_user();
    $stranger = make_user();
    $order = make_order(make_product((int)$seller['id']), (int)$buyer['id'], 'confirmed');
    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], (int)$buyer['id'], '週三中午見']);
    $c = login_as($stranger);
    $c->get('report.php', ['type' => 'order', 'id' => $order['id']]);
    assert_status(403, $c);
    assert_not_contains('週三中午見', $c->body, '非當事人不能看到訂單留言');
    $c->post('report.php?type=order&id=' . $order['id'], ['reason' => 'dispute', 'detail' => '我想檢舉這筆不是我的訂單看看。'], false);
    assert_status(403, $c);
    assert_eq(0, adm_t_report_count((int)$stranger['id'], 'order', (int)$order['id']));
});

test('AC-RPT-04 放鳥檢舉：沒有訂單留言被拒、有留言時成功並附上留言串', function () {
    $seller = make_user();
    $buyer = make_user();
    $order = make_order(make_product((int)$seller['id']), (int)$buyer['id'], 'confirmed');
    $c = login_as($buyer);
    $c->get('report.php', ['type' => 'order', 'id' => $order['id']]);
    assert_status(200, $c);
    assert_contains('無法以「放鳥」檢舉', $c->body);
    $detail = '約好週三中午在圖書館門口面交，等了 40 分鐘賣家都沒出現也沒回訊息。';
    $c->post('report.php?type=order&id=' . $order['id'], ['reason' => 'no_show', 'detail' => $detail], false);
    assert_status(200, $c);
    assert_contains('訂單留言紀錄', $c->body);
    assert_eq(0, adm_t_report_count((int)$buyer['id'], 'order', (int)$order['id']), '沒有留言時不應建立放鳥檢舉');

    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], (int)$buyer['id'], '那就週三 12:10 圖書館門口見']);
    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], (int)$seller['id'], '好的，不見不散']);
    $c->get('report.php', ['type' => 'order', 'id' => $order['id']]);
    assert_contains('不見不散', $c->body, '頁面應顯示將附上的留言串');
    $c->post('report.php?type=order&id=' . $order['id'], ['reason' => 'no_show', 'detail' => $detail], false);
    assert_eq(302, $c->status);
    assert_contains('order.php?id=' . $order['id'], $c->headers['location'] ?? '');
    $r = db_one("SELECT * FROM reports WHERE reporter_id = ? AND target_type = 'order'", [(int)$buyer['id']]);
    assert_eq('no_show', $r['reason']);
    assert_eq((int)$seller['id'], (int)$r['reported_user_id'], '被檢舉人應為訂單另一方');
    assert_eq((int)$order['id'], (int)$r['order_id'], '應記錄訂單編號');
});

test('AC-RPT-05 不能檢舉自己或自己的內容', function () {
    $u = make_user();
    $p = make_product((int)$u['id']);
    $note = adm_t_note((int)$u['id']);
    $c = login_as($u);
    foreach ([['user', (int)$u['id']], ['product', (int)$p['id']], ['note', (int)$note['id']]] as [$type, $id]) {
        $c->get('report.php', ['type' => $type, 'id' => $id]);
        assert_status(403, $c, "檢舉自己的 {$type}");
        $c->post("report.php?type={$type}&id={$id}", ['reason' => 'other', 'detail' => '測試檢舉自己的內容是否被拒絕。'], false);
        assert_status(403, $c);
    }
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM reports WHERE reporter_id = ?', [(int)$u['id']]));
    assert_eq('active', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));
});

test('AC-RPT-06 同一人對同一對象重複檢舉被拒', function () {
    $target = make_user();
    $reporter = make_user();
    $c = login_as($reporter);
    $data = ['reason' => 'harassment', 'detail' => '在訂單留言中多次用不雅字眼辱罵我。'];
    $c->post('report.php?type=user&id=' . $target['id'], $data, false);
    assert_eq(302, $c->status);
    $c->post('report.php?type=user&id=' . $target['id'], $data, false);
    assert_status(200, $c);
    assert_contains('已經檢舉過', $c->body);
    assert_eq(1, adm_t_report_count((int)$reporter['id'], 'user', (int)$target['id']));
    $c->get('report.php', ['type' => 'user', 'id' => $target['id']]);
    assert_contains('已經檢舉過', $c->body);
    assert_not_contains('送出檢舉', $c->body, '已有待處理檢舉時不顯示表單');
});

test('AC-RPT-07 說明太短、理由不符類型、對象不存在都被拒', function () {
    $seller = make_user();
    $reporter = make_user();
    $p = make_product((int)$seller['id']);
    $c = login_as($reporter);
    $c->post('report.php?type=product&id=' . $p['id'], ['reason' => 'infringement', 'detail' => '盜版'], false);
    assert_status(200, $c);
    assert_contains('檢舉說明至少需要 10 個字', $c->body);
    $c->post('report.php?type=product&id=' . $p['id'], ['reason' => 'no_show', 'detail' => ADM_T_DETAIL], false);
    assert_contains('請選擇檢舉理由', $c->body, '商品不能用放鳥理由');
    $c->post('report.php?type=product&id=' . $p['id'], ['reason' => 'infringement', 'detail' => str_repeat('長', 1001)], false);
    assert_contains('不可超過 1000 個字', $c->body);
    assert_eq(0, adm_t_report_count((int)$reporter['id'], 'product', (int)$p['id']));
    $c->get('report.php', ['type' => 'product', 'id' => 999999]);
    assert_status(404, $c);
    $c->get('report.php', ['type' => 'bogus', 'id' => $p['id']]);
    assert_status(404, $c);
    $c2 = new TestClient();
    $c2->get('report.php', ['type' => 'product', 'id' => $p['id']], false);
    assert_contains('login.php', $c2->headers['location'] ?? '', '未登入應導向登入頁');
});

// ---------------------------------------------------------------- 後台權限與黑名單

test('AC-ADM-01 一般會員進 admin/ 任何頁面 403；未登入導向登入頁', function () {
    $pages = ['admin/index.php', 'admin/users.php', 'admin/user.php?id=1', 'admin/reports.php', 'admin/report.php?id=1',
              'admin/appeals.php', 'admin/listings.php', 'admin/notes.php', 'admin/reviews.php', 'admin/logs.php'];
    $member = login_as(make_user());
    foreach ($pages as $page) {
        $member->get($page);
        assert_status(403, $member, "一般會員開 {$page}");
    }
    $member->post('admin/user.php?id=1', ['action' => 'block', 'reason' => '測試']);
    assert_status(403, $member, '一般會員 POST 後台動作');
    $guest = new TestClient();
    foreach ($pages as $page) {
        $guest->get($page, [], false);
        assert_eq(302, $guest->status, "未登入開 {$page}");
        assert_contains('login.php', $guest->headers['location'] ?? '');
    }
    $admin = login_as(make_admin());
    foreach ($pages as $page) {
        if (str_contains($page, 'id=1')) {
            continue;
        }
        $admin->get($page);
        assert_status(200, $admin, "管理員開 {$page}");
    }
});

test('AC-ADM-02 管理員封鎖使用者 → 該使用者無法登入、收到封鎖通知信、寫入操作紀錄', function () {
    $admin = make_admin();
    $u = make_user();
    $c = login_as($admin);
    $c->get('admin/user.php', ['id' => $u['id']]);
    assert_contains('封鎖使用者', $c->body);
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '']);
    assert_contains('請填寫封鎖原因', $c->body, '原因必填');
    assert_eq('active', db_value('SELECT status FROM users WHERE id = ?', [(int)$u['id']]));

    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '多次放鳥經檢舉成立']);
    assert_contains('已封鎖', $c->body);
    $row = db_one('SELECT status, blocked_reason, blocked_at FROM users WHERE id = ?', [(int)$u['id']]);
    assert_eq('blocked', $row['status']);
    assert_eq('多次放鳥經檢舉成立', $row['blocked_reason']);
    assert_true($row['blocked_at'] !== null);
    $mail = last_mail_to($u['email']);
    assert_true($mail !== null, '應寄出封鎖通知信');
    assert_contains('封鎖', $mail['subject']);
    assert_contains('多次放鳥經檢舉成立', $mail['body']);
    assert_contains('appeal.php', $mail['body'], '信中應附申訴入口');
    assert_eq(1, adm_t_notif_count((int)$u['id'], 'account'), '也要站內通知');
    assert_eq(1, adm_t_log_count('block_user', 'user', (int)$u['id']), '應寫入 admin_logs');

    $login = new TestClient();
    $login->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('已被管理員封鎖', $login->body);
    assert_not_contains('login-otp.php', $login->url);

    $c->get('admin/logs.php');
    assert_contains('封鎖使用者', $c->body);
    assert_contains('多次放鳥經檢舉成立', $c->body);
});

test('AC-ADM-03 解除封鎖後可登入，並寄出解除封鎖通知信', function () {
    $admin = make_admin();
    $u = make_user();
    $c = login_as($admin);
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '交易糾紛查證中']);
    assert_eq('blocked', db_value('SELECT status FROM users WHERE id = ?', [(int)$u['id']]));
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'unblock', 'note' => '查證後誤會一場']);
    assert_contains('已解除封鎖', $c->body);
    $row = db_one('SELECT status, blocked_reason, blocked_at FROM users WHERE id = ?', [(int)$u['id']]);
    assert_eq('active', $row['status']);
    assert_true($row['blocked_reason'] === null && $row['blocked_at'] === null, '應清除封鎖原因與時間');
    $mail = last_mail_to($u['email']);
    assert_contains('解除封鎖', $mail['subject']);
    assert_eq(1, adm_t_log_count('unblock_user', 'user', (int)$u['id']));
    $uc = login_as($u);
    $uc->get('notifications.php');
    assert_status(200, $uc);
    assert_contains('已解除封鎖', $uc->body);
});

test('AC-ADM-04 不能封鎖管理員或自己；站內警告', function () {
    $admin = make_admin();
    $other = make_admin();
    $c = login_as($admin);
    foreach ([$admin, $other] as $target) {
        $c->post('admin/user.php?id=' . $target['id'], ['action' => 'block', 'reason' => '測試封鎖管理員']);
        assert_contains('不能封鎖管理員或自己', $c->body);
        assert_eq('active', db_value('SELECT status FROM users WHERE id = ?', [(int)$target['id']]));
    }
    try {
        admin_block_user($admin, (int)$other['id'], '直接呼叫函式');
        fail('函式層也應拒絕封鎖管理員');
    } catch (AdminActionError) {
    }
    $u = make_user();
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'warn', 'message' => '請依約定時間面交']);
    assert_contains('已發送站內警告', $c->body);
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND message LIKE '管理員警告：%'", [(int)$u['id']]));
    assert_eq(1, adm_t_log_count('warn_user', 'user', (int)$u['id']));
});

test('AC-ADM-05 檢舉成立＋下架 → 商品 taken_down，通知雙方並寫入紀錄', function () {
    $seller = make_user();
    $reporter = make_user();
    $p = make_product((int)$seller['id']);
    $rc = login_as($reporter);
    $rc->post('report.php?type=product&id=' . $p['id'], ['reason' => 'infringement', 'detail' => ADM_T_DETAIL], false);
    $rid = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'product' AND target_id = ?", [(int)$reporter['id'], (int)$p['id']]);
    assert_true($rid > 0);

    $c = login_as(make_admin());
    $c->get('admin/reports.php');
    assert_contains('#' . $rid, $c->body);
    $c->get('admin/report.php', ['id' => $rid]);
    assert_status(200, $c);
    assert_contains('處理檢舉', $c->body);
    assert_contains('累計被檢舉', $c->body);
    $c->post('admin/report.php?id=' . $rid, ['decision' => 'resolved', 'action' => 'takedown', 'admin_note' => '確認為整本影印的盜版書']);
    assert_contains('已處理', $c->body);
    assert_eq('taken_down', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    $r = db_one('SELECT * FROM reports WHERE id = ?', [$rid]);
    assert_eq('resolved', $r['status']);
    assert_eq('takedown', $r['resolution']);
    assert_eq('確認為整本影印的盜版書', $r['admin_note']);
    assert_true($r['handled_by'] !== null && $r['handled_at'] !== null);
    assert_eq(1, adm_t_notif_count((int)$reporter['id'], 'report_result'), '通知檢舉人');
    assert_eq(1, adm_t_notif_count((int)$seller['id'], 'report_result'), '通知被檢舉人');
    assert_eq(1, adm_t_notif_count((int)$seller['id'], 'content_takedown'), '通知商品被下架');
    assert_eq(1, adm_t_log_count('resolve_report', 'report', $rid));
    assert_eq(1, adm_t_log_count('takedown_product', 'product', (int)$p['id']));
    // 已處理的檢舉不能再處理
    $c->post('admin/report.php?id=' . $rid, ['decision' => 'dismissed', 'admin_note' => '重複送出']);
    assert_contains('已經處理過', $c->body);
    assert_eq('resolved', db_value('SELECT status FROM reports WHERE id = ?', [$rid]));
});

test('AC-ADM-06 交易糾紛檢舉成立＋封鎖 → 被檢舉人被封鎖並收到信', function () {
    $seller = make_user();
    $buyer = make_user();
    $order = make_order(make_product((int)$seller['id']), (int)$buyer['id'], 'cancelled');
    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], (int)$seller['id'], '書已經寄出了，你不付錢我就公開你的資料']);
    $bc = login_as($buyer);
    $bc->post('report.php?type=order&id=' . $order['id'], ['reason' => 'dispute', 'detail' => '賣家在留言中威脅要公開我的個人資料。'], false);
    $rid = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'order'", [(int)$buyer['id']]);
    $c = login_as(make_admin());
    $c->get('admin/report.php', ['id' => $rid]);
    assert_contains('你不付錢我就公開你的資料', $c->body, '交易糾紛應顯示完整訂單留言串');
    $c->post('admin/report.php?id=' . $rid, ['decision' => 'resolved', 'action' => 'block_user', 'block_reason' => '威脅公開他人個資', 'admin_note' => '留言紀錄可證實']);
    assert_eq('blocked', db_value('SELECT status FROM users WHERE id = ?', [(int)$seller['id']]));
    assert_eq('威脅公開他人個資', db_value('SELECT blocked_reason FROM users WHERE id = ?', [(int)$seller['id']]));
    assert_contains('封鎖', last_mail_to($seller['email'])['subject'] ?? '');
    assert_eq('block_user', db_value('SELECT resolution FROM reports WHERE id = ?', [$rid]));
    assert_eq(1, adm_t_log_count('block_user', 'user', (int)$seller['id']));
});

test('AC-ADM-07 檢舉不成立 → hidden 共筆回 active（仍有其他待處理檢舉時維持隱藏）', function () {
    $author = make_user();
    $r1 = make_user();
    $r2 = make_user();
    $note = adm_t_note((int)$author['id']);
    foreach ([$r1, $r2] as $r) {
        $rc = login_as($r);
        $rc->post('report.php?type=note&id=' . $note['id'], ['reason' => 'fake_info', 'detail' => '共筆內容與課程完全無關，標題誤導。'], false);
    }
    assert_eq('hidden', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));
    [$id1, $id2] = array_map(fn($x) => (int)$x['id'], db_all("SELECT id FROM reports WHERE target_type = 'note' AND target_id = ? ORDER BY id", [(int)$note['id']]));
    $c = login_as(make_admin());
    $c->get('admin/index.php');
    assert_contains('待審共筆', $c->body);
    $c->get('admin/notes.php', ['status' => 'hidden']);
    assert_contains($note['title'], $c->body);
    $c->post('admin/report.php?id=' . $id1, ['decision' => 'dismissed', 'admin_note' => '內容與課程相符']);
    assert_eq('hidden', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]), '還有另一筆待處理檢舉，應維持隱藏');
    $c->post('admin/report.php?id=' . $id2, ['decision' => 'dismissed', 'admin_note' => '內容與課程相符']);
    assert_eq('active', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]), '全部不成立後應恢復公開');
    assert_eq('restore', db_value('SELECT resolution FROM reports WHERE id = ?', [$id2]));
    assert_eq('dismissed', db_value('SELECT status FROM reports WHERE id = ?', [$id1]));
    assert_eq(1, adm_t_log_count('restore_note', 'note', (int)$note['id']));
    assert_eq(2, (int)db_value("SELECT COUNT(*) FROM admin_logs WHERE action = 'dismiss_report' AND target_id IN (?, ?)", [$id1, $id2]));
});

test('AC-ADM-08 報復性評價：檢舉成立 hide_review；評價管理可取消隱藏／再隱藏', function () {
    $seller = make_user();
    $buyer = make_user();
    $order = make_order(make_product((int)$seller['id']), (int)$buyer['id'], 'cancelled');
    $review = adm_t_review($order, (int)$seller['id'], 1, '這個買家爛透了');
    $bc = login_as($buyer);
    $bc->get('report.php', ['type' => 'review', 'id' => $review['id']]);
    assert_contains('報復性或不當評價', $bc->body);
    $bc->post('report.php?type=review&id=' . $review['id'], ['reason' => 'harassment', 'detail' => '我只是取消訂單，賣家就給一星還罵人。'], false);
    $rid = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'review'", [(int)$buyer['id']]);
    assert_eq((int)$seller['id'], (int)db_value('SELECT reported_user_id FROM reports WHERE id = ?', [$rid]), '被檢舉人為評價者');
    $c = login_as(make_admin());
    $c->post('admin/report.php?id=' . $rid, ['decision' => 'resolved', 'action' => 'hide_review', 'admin_note' => '屬於報復性評價']);
    assert_eq(1, (int)db_value('SELECT is_hidden FROM reviews WHERE id = ?', [(int)$review['id']]));
    assert_eq('hide_review', db_value('SELECT resolution FROM reports WHERE id = ?', [$rid]));
    assert_eq(1, adm_t_log_count('hide_review', 'review', (int)$review['id']));

    $c->post('admin/reviews.php', ['review_id' => (string)$review['id'], 'action' => 'unhide', 'return' => 'admin/reviews.php?id=' . $review['id']]);
    assert_contains('admin/reviews.php?id=' . $review['id'], $c->url);
    assert_eq(0, (int)db_value('SELECT is_hidden FROM reviews WHERE id = ?', [(int)$review['id']]));
    $c->post('admin/reviews.php', ['review_id' => (string)$review['id'], 'action' => 'hide', 'note' => '再次確認', 'return' => 'https://evil.example/']);
    assert_eq(1, (int)db_value('SELECT is_hidden FROM reviews WHERE id = ?', [(int)$review['id']]));
    assert_contains('/admin/reviews.php', $c->url, 'return 參數只接受後台路徑');
    assert_eq(1, adm_t_log_count('unhide_review', 'review', (int)$review['id']));
});

test('AC-ADM-09 缺少或偽造 CSRF token 的封鎖動作被拒（419）', function () {
    $u = make_user();
    $c = login_as(make_admin());
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '沒有 CSRF'], true, false);
    assert_status(419, $c);
    $c->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '偽造 CSRF', '_csrf' => 'forged']);
    assert_status(419, $c);
    assert_eq('active', db_value('SELECT status FROM users WHERE id = ?', [(int)$u['id']]));
    assert_eq(0, adm_t_log_count('block_user', 'user', (int)$u['id']));
});

test('AC-ADM-10 儀表板：逾 2 個工作日（排除週末）、待審查使用者門檻、評價異常', function () {
    // 工作日計算：週五 10:00 檢舉 → 期限下週二 10:00
    assert_eq('2026-11-24 10:00', report_deadline('2026-11-20 10:00:00')->format('Y-m-d H:i'));
    assert_false(report_is_overdue('2026-11-20 10:00:00', new DateTimeImmutable('2026-11-23 18:00:00')), '週一還沒逾期');
    assert_true(report_is_overdue('2026-11-20 10:00:00', new DateTimeImmutable('2026-11-24 10:01:00')), '週二 10:01 已逾期');
    assert_eq('2026-11-25 09:00', report_deadline('2026-11-23 09:00:00')->format('Y-m-d H:i'), '週一 → 週三');

    $target = make_user(['nickname' => '待審查對象' . bin2hex(random_bytes(2))]);
    $old = null;
    foreach ([1, 2, 3] as $i) {
        $rep = make_user();
        $id = db_insert(
            "INSERT INTO reports (reporter_id, target_type, target_id, reported_user_id, reason, detail, status, created_at) VALUES (?, 'user', ?, ?, 'harassment', ?, ?, ?)",
            [(int)$rep['id'], (int)$target['id'], (int)$target['id'], '測試用的檢舉內容第 ' . $i . ' 筆', $i === 3 ? 'resolved' : 'open', $i === 1 ? '2026-10-05 09:00:00' : now()]
        );
        $old ??= $id;
    }
    assert_true(in_array($old, overdue_report_ids(), true), '一個多月前的檢舉應逾期');
    assert_true(in_array((int)$target['id'], array_map(fn($r) => (int)$r['id'], admin_flagged_users()), true), '成立＋未處理達 3 件應列為待審查');

    // 7 天內收到 3 則 ≤2 星評價
    $victim = make_user(['nickname' => '低評價對象' . bin2hex(random_bytes(2))]);
    for ($i = 0; $i < 3; $i++) {
        $buyer = make_user();
        $order = make_order(make_product((int)$victim['id']), (int)$buyer['id'], 'completed');
        adm_t_review($order, (int)$buyer['id'], $i === 0 ? 2 : 1, '很差');
    }
    $anom = review_anomalies();
    assert_true(in_array((int)$victim['id'], array_map(fn($r) => (int)$r['id'], $anom['received']), true), '應偵測到集中收到低分評價');

    $c = login_as(make_admin());
    $c->get('admin/index.php');
    assert_status(200, $c);
    assert_contains('逾 2 個工作日未處理', $c->body);
    assert_contains($target['nickname'], $c->body, '儀表板列出待審查使用者');
    $c->get('admin/users.php', ['flag' => '1']);
    assert_contains($target['nickname'], $c->body);
    $c->get('admin/reports.php', ['status' => 'open', 'overdue' => '1']);
    assert_contains('#' . $old, $c->body);
    assert_contains('逾期', $c->body);
    $c->get('admin/reviews.php');
    assert_contains($victim['nickname'], $c->body);
    $c->get('admin/users.php', ['q' => $target['email']]);
    assert_contains($target['nickname'], $c->body, '可用信箱搜尋');
});

test('AC-ADM-11 商品／共筆違規下架與恢復（後台列表），並寫入紀錄', function () {
    $seller = make_user();
    $p = make_product((int)$seller['id'], ['title' => '後台下架測試書']);
    $note = adm_t_note((int)$seller['id'], ['title' => '後台下架測試共筆']);
    $c = login_as(make_admin());
    $c->get('admin/listings.php', ['q' => '後台下架測試書']);
    assert_contains('後台下架測試書', $c->body);
    $c->post('admin/listings.php', ['action' => 'takedown', 'product_id' => (string)$p['id'], 'reason' => '']);
    assert_contains('請填寫下架原因', $c->body);
    $c->post('admin/listings.php', ['action' => 'takedown', 'product_id' => (string)$p['id'], 'reason' => '影印書']);
    assert_eq('taken_down', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    $c->post('admin/listings.php', ['action' => 'restore', 'product_id' => (string)$p['id']]);
    assert_eq('available', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    $c->post('admin/notes.php', ['action' => 'takedown', 'note_id' => (string)$note['id'], 'reason' => '侵權']);
    assert_eq('taken_down', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));
    $c->post('admin/notes.php', ['action' => 'restore', 'note_id' => (string)$note['id']]);
    assert_eq('active', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));
    foreach ([['takedown_product', 'product', $p['id']], ['restore_product', 'product', $p['id']], ['takedown_note', 'note', $note['id']], ['restore_note', 'note', $note['id']]] as [$a, $t, $id]) {
        assert_eq(1, adm_t_log_count($a, $t, (int)$id), "admin_logs 應有 {$a}");
    }
});

// ---------------------------------------------------------------- 申訴

test('AC-APL-01 被封鎖者（密碼正確）提出封鎖申訴 → 管理員核准 → 解除封鎖並寄信 → 可登入', function () {
    $admin = make_admin();
    $u = make_user();
    $ac = login_as($admin);
    $ac->post('admin/user.php?id=' . $u['id'], ['action' => 'block', 'reason' => '多次放鳥']);

    $bc = new TestClient();
    $bc->post('login.php', ['email' => $u['email'], 'password' => $u['password']]);
    assert_contains('已被管理員封鎖', $bc->body);
    $bc->get('appeal.php');
    assert_status(200, $bc);
    assert_contains('帳號封鎖申訴', $bc->body);
    assert_contains('多次放鳥', $bc->body, '應顯示封鎖原因');
    assert_not_contains('value="takedown"', $bc->body, '被封鎖者只能提封鎖申訴');
    $bc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => '1', 'content' => '我想申訴別的東西看看會不會過。']);
    assert_contains('只能提出封鎖申訴', $bc->body);
    $bc->post('appeal.php', ['appeal_type' => 'block', 'content' => '短']);
    assert_contains('申訴內容至少需要 10 個字', $bc->body);
    $bc->post('appeal.php', ['appeal_type' => 'block', 'content' => '那天是因為臨時發燒住院，已經有私訊跟對方說明，附上就診證明。']);
    assert_contains('已收到您的申訴', $bc->body);
    $appeal = db_one("SELECT * FROM appeals WHERE user_id = ? AND appeal_type = 'block'", [(int)$u['id']]);
    assert_true($appeal !== null && $appeal['status'] === 'pending');
    $bc->post('appeal.php', ['appeal_type' => 'block', 'content' => '再送一次同樣的申訴，應該被拒絕才對。']);
    assert_contains('已經對同一事項提出申訴', $bc->body);
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM appeals WHERE user_id = ? AND appeal_type = 'block'", [(int)$u['id']]));

    $ac->get('admin/appeals.php');
    assert_contains('發燒住院', $ac->body);
    $ac->post('admin/appeals.php', ['appeal_id' => (string)$appeal['id'], 'decision' => 'approved', 'reply' => '']);
    assert_contains('請填寫回覆內容', $ac->body, '回覆必填');
    $ac->post('admin/appeals.php', ['appeal_id' => (string)$appeal['id'], 'decision' => 'approved', 'reply' => '已確認就診證明，解除封鎖。']);
    assert_contains('申訴成立', $ac->body);
    assert_eq('active', db_value('SELECT status FROM users WHERE id = ?', [(int)$u['id']]));
    $a = db_one('SELECT * FROM appeals WHERE id = ?', [(int)$appeal['id']]);
    assert_eq('approved', $a['status']);
    assert_eq('已確認就診證明，解除封鎖。', $a['admin_reply']);
    $mail = last_mail_to($u['email']);
    assert_contains('申訴', $mail['subject']);
    assert_contains('解除封鎖', $mail['body']);
    assert_contains('已確認就診證明', $mail['body']);
    assert_eq(1, adm_t_log_count('approve_appeal', 'appeal', (int)$appeal['id']));
    assert_eq(1, adm_t_log_count('unblock_user', 'user', (int)$u['id']));

    $uc = login_as($u);
    $uc->get('appeal.php');
    assert_contains('已確認就診證明', $uc->body, '申訴列表顯示管理員回覆');
    assert_eq(1, adm_t_notif_count((int)$u['id'], 'appeal_result'));
});

test('AC-APL-02 內容下架申訴：核准後共筆恢復 active、商品恢復 available；駁回會通知', function () {
    $seller = make_user();
    $p = make_product((int)$seller['id'], ['status' => 'taken_down']);
    $note = adm_t_note((int)$seller['id'], ['status' => 'hidden']);
    while ((int)$note['id'] === (int)$p['id']) {   // 商品與共筆編號各自遞增，避免剛好相同造成同一編號的申訴
        $note = adm_t_note((int)$seller['id'], ['status' => 'hidden']);
    }
    $sc = login_as($seller);
    $sc->get('appeal.php', ['type' => 'takedown', 'related_id' => $note['id']]);
    assert_status(200, $sc);
    assert_contains('value="' . $note['id'] . '"', $sc->body, '應帶入相關編號');
    $sc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => '999999', 'content' => '這不是我的內容編號，應該被拒絕。']);
    assert_contains('找不到您被下架的商品或共筆', $sc->body);
    $sc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => (string)$note['id'], 'content' => '這份共筆是我自己手寫整理的筆記，不是翻拍課本。']);
    assert_contains('已收到您的申訴', $sc->body);
    $sc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => (string)$p['id'], 'content' => '這本是正版書，附上購書發票照片。']);
    $noteAppeal = (int)db_value("SELECT id FROM appeals WHERE user_id = ? AND related_id = ? AND appeal_type = 'takedown'", [(int)$seller['id'], (int)$note['id']]);
    $prodAppeal = (int)db_value("SELECT id FROM appeals WHERE user_id = ? AND related_id = ? AND appeal_type = 'takedown'", [(int)$seller['id'], (int)$p['id']]);
    assert_true($noteAppeal > 0 && $prodAppeal > 0);

    $ac = login_as(make_admin());
    $ac->get('admin/appeals.php');
    assert_contains('手寫整理的筆記', $ac->body);
    $ac->post('admin/appeals.php', ['appeal_id' => (string)$noteAppeal, 'decision' => 'approved', 'reply' => '確認為原創筆記']);
    $ac->post('admin/appeals.php', ['appeal_id' => (string)$prodAppeal, 'decision' => 'approved', 'reply' => '確認為正版書']);
    assert_eq('active', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));
    assert_eq('available', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]));
    assert_eq(2, (int)db_value("SELECT COUNT(*) FROM appeals WHERE id IN (?, ?) AND status = 'approved'", [$noteAppeal, $prodAppeal]));
    assert_true(adm_t_notif_count((int)$seller['id'], 'appeal_result') >= 2);

    // 駁回
    $note2 = adm_t_note((int)$seller['id'], ['status' => 'taken_down']);
    $sc->post('appeal.php', ['appeal_type' => 'takedown', 'related_id' => (string)$note2['id'], 'content' => '我覺得這份共筆沒有問題，請再審查一次。']);
    $a2 = (int)db_value("SELECT id FROM appeals WHERE user_id = ? AND related_id = ? AND status = 'pending'", [(int)$seller['id'], (int)$note2['id']]);
    $ac->post('admin/appeals.php', ['appeal_id' => (string)$a2, 'decision' => 'rejected', 'reply' => '內容確為課本翻拍']);
    assert_eq('rejected', db_value('SELECT status FROM appeals WHERE id = ?', [$a2]));
    assert_eq('taken_down', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note2['id']]), '駁回時內容維持下架');
    assert_eq(1, adm_t_log_count('reject_appeal', 'appeal', $a2));
});

test('AC-APL-03 檢舉結果申訴；未登入且非被封鎖者會被導向登入頁', function () {
    $guest = new TestClient();
    $guest->get('appeal.php', [], false);
    assert_contains('login.php', $guest->headers['location'] ?? '');

    $author = make_user();
    $reporter = make_user();
    $note = adm_t_note((int)$author['id']);
    $rc = login_as($reporter);
    $rc->post('report.php?type=note&id=' . $note['id'], ['reason' => 'infringement', 'detail' => '這份共筆疑似翻拍教科書內容。'], false);
    $rid = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'note'", [(int)$reporter['id']]);
    $ac = login_as(make_admin());
    $ac->post('admin/report.php?id=' . $rid, ['decision' => 'resolved', 'action' => 'takedown', 'admin_note' => '確認為翻拍']);
    assert_eq('taken_down', db_value('SELECT status FROM notes WHERE id = ?', [(int)$note['id']]));

    $auc = login_as($author);
    $auc->post('appeal.php', ['appeal_type' => 'report', 'related_id' => (string)$rid, 'content' => '我不同意這個檢舉結果，筆記是我手寫的。']);
    assert_contains('已收到您的申訴', $auc->body);
    $other = login_as(make_user());
    $other->post('appeal.php', ['appeal_type' => 'report', 'related_id' => (string)$rid, 'content' => '我跟這筆檢舉無關但想申訴看看。']);
    assert_contains('找不到與您有關且已處理的檢舉', $other->body);
    $other->post('appeal.php', ['appeal_type' => 'block', 'content' => '我沒有被封鎖但想提封鎖申訴。']);
    assert_contains('請選擇申訴類型', $other->body);
});

// ---------------------------------------------------------------- 管理員註冊頁（部署決策 #7）

test('AC-ADM-12 admin-setup：設定碼錯誤被拒，頁面顯示刪除提醒', function () {
    adm_t_without_admins(function () {
        $c = new TestClient();
        $c->get('admin-setup.php');
        assert_status(200, $c);
        assert_contains('建立完成後請刪除此檔案或移出 public/ 資料夾', $c->body);
        assert_contains('name="setup_token"', $c->body);
        $email = 'setup_bad_' . bin2hex(random_bytes(3)) . '@mail.test.edu.tw';
        $c->post('admin-setup.php', ['setup_token' => 'wrong-token', 'email' => $email, 'password' => 'Admin1234', 'password_confirm' => 'Admin1234', 'nickname' => '管理員', 'school' => '測試大學']);
        assert_contains('設定碼錯誤', $c->body);
        $c->post('admin-setup.php', ['email' => $email, 'password' => 'Admin1234', 'password_confirm' => 'Admin1234', 'nickname' => '管理員', 'school' => '測試大學']);
        assert_contains('設定碼錯誤', $c->body, '未填設定碼也要拒絕');
        assert_eq(0, (int)db_value('SELECT COUNT(*) FROM users WHERE email = ?', [$email]));
        $c->post('admin-setup.php', ['setup_token' => env('ADMIN_SETUP_TOKEN'), 'email' => 'x@gmail.com', 'password' => 'Admin1234', 'password_confirm' => 'Admin1234', 'nickname' => '管理員', 'school' => '測試大學']);
        assert_contains('.edu.tw', $c->body, '管理員也要用 .edu.tw 信箱');
        assert_eq(0, (int)db_value("SELECT COUNT(*) FROM users WHERE role = 'admin'"));
    });
});

test('AC-ADM-13 admin-setup：已有管理員時拒絕且不顯示表單', function () {
    make_admin();
    $c = new TestClient();
    $c->get('admin-setup.php');
    assert_status(403, $c);
    assert_contains('已經有管理員帳號', $c->body);
    assert_not_contains('name="setup_token"', $c->body);
    assert_contains('建立完成後請刪除此檔案或移出 public/ 資料夾', $c->body);
    $email = 'setup_dup_' . bin2hex(random_bytes(3)) . '@mail.test.edu.tw';
    $c->post('admin-setup.php', ['setup_token' => env('ADMIN_SETUP_TOKEN'), 'email' => $email, 'password' => 'Admin1234', 'password_confirm' => 'Admin1234', 'nickname' => '第二個管理員', 'school' => '測試大學']);
    assert_status(403, $c);
    assert_eq(0, (int)db_value('SELECT COUNT(*) FROM users WHERE email = ?', [$email]), '正確設定碼也不能再建立');
});

test('AC-ADM-14 admin-setup：成功建立管理員後仍需信箱驗證與二步驟登入', function () {
    adm_t_without_admins(function () {
        $email = 'setup_ok_' . bin2hex(random_bytes(3)) . '@mail.test.edu.tw';
        $c = new TestClient();
        $c->post('admin-setup.php', ['setup_token' => env('ADMIN_SETUP_TOKEN'), 'email' => $email, 'password' => 'Admin1234', 'password_confirm' => 'Admin1234', 'nickname' => '系統管理員', 'school' => '測試大學']);
        assert_contains('verify-email.php', $c->url, '建立後應導向信箱驗證頁');
        $u = db_one('SELECT * FROM users WHERE email = ?', [$email]);
        assert_true($u !== null, '應建立帳號');
        assert_eq('admin', $u['role']);
        assert_true($u['email_verified_at'] === null, '建立時尚未驗證信箱');
        assert_eq(1, adm_t_log_count('setup_admin', 'user', (int)$u['id']));
        $code = mail_code_for($email);
        assert_true($code !== null, '應寄出信箱驗證碼');

        // 未驗證前不能登入（會被導到驗證頁）
        $c2 = new TestClient();
        $c2->post('login.php', ['email' => $email, 'password' => 'Admin1234']);
        assert_contains('verify-email.php', $c2->url);

        $c->post('verify-email.php', ['code' => $code]);
        assert_contains('信箱驗證成功', $c->body);
        $ac = login_as(['email' => $email, 'password' => 'Admin1234']);
        $ac->get('admin/index.php');
        assert_status(200, $ac);
        assert_contains('管理後台', $ac->body);

        // 建立後頁面立即停用
        $c3 = new TestClient();
        $c3->get('admin-setup.php');
        assert_status(403, $c3);
        assert_not_contains('name="setup_token"', $c3->body);
    });
});

test('AC-ADM-15 後台與檢舉／申訴頁在有資料時正常顯示（無 PHP 警告、輸出經跳脫）', function () {
    $xss = '<script>alert("x")</script>';
    $seller = make_user(['nickname' => $xss]);
    $buyer = make_user();
    $p = make_product((int)$seller['id'], ['title' => $xss]);
    $order = make_order($p, (int)$buyer['id'], 'completed');
    db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], (int)$seller['id'], $xss]);
    $review = adm_t_review($order, (int)$seller['id'], 1, $xss);
    $note = adm_t_note((int)$seller['id'], ['title' => $xss]);
    $bc = login_as($buyer);
    foreach ([['user', $seller['id']], ['product', $p['id']], ['note', $note['id']], ['review', $review['id']], ['order', $order['id']]] as [$type, $id]) {
        $bc->get('report.php', ['type' => $type, 'id' => $id]);
        assert_status(200, $bc, "report.php?type={$type}");
        $bc->post("report.php?type={$type}&id={$id}", ['reason' => $type === 'order' ? 'no_show' : 'other', 'detail' => $xss . ' 這是 XSS 測試內容'], false);
        assert_eq(302, $bc->status, "檢舉 {$type}");
    }
    $bc->get('appeal.php');
    assert_status(200, $bc);

    $c = login_as(make_admin());
    $pages = ['admin/index.php', 'admin/users.php', 'admin/users.php?flag=1&sort=reports', 'admin/reports.php?status=all',
              'admin/appeals.php?status=all', 'admin/listings.php', 'admin/notes.php?status=hidden', 'admin/reviews.php?low=1&recent=1&hidden=0',
              'admin/logs.php', 'admin/user.php?id=' . $seller['id'], 'admin/user.php?id=' . $buyer['id']];
    foreach (db_all('SELECT id FROM reports ORDER BY id DESC LIMIT 15') as $r) {
        $pages[] = 'admin/report.php?id=' . $r['id'];
    }
    foreach ($pages as $page) {
        $c->get($page);
        assert_status(200, $c, $page);
        foreach (['Warning:', 'Notice:', 'Deprecated:', 'Fatal error', 'Uncaught'] as $bad) {
            assert_not_contains($bad, $c->body, "{$page} 出現 PHP 錯誤");
        }
        assert_not_contains($xss, $c->body, "{$page} 未跳脫輸出");
    }
    $c->get('admin/user.php', ['id' => 999999]);
    assert_status(404, $c);
    $c->get('admin/report.php', ['id' => 999999]);
    assert_status(404, $c);
});

test('AC-ADM-16 違規下架商品時，同一交易取消該商品所有待確認／已確認訂單並通知買家', function () {
    $seller = make_user();
    $b1 = make_user();
    $b2 = make_user();
    $b3 = make_user();
    $p = make_product((int)$seller['id'], ['status' => 'reserved']);
    $pending = make_order($p, (int)$b1['id'], 'pending');
    $confirmed = make_order($p, (int)$b2['id'], 'confirmed');
    $done = make_order($p, (int)$b3['id'], 'completed');
    $admin = make_admin();
    $c = login_as($admin);
    $c->post('admin/listings.php', ['action' => 'takedown', 'product_id' => (string)$p['id'], 'reason' => '盜版影印書']);
    assert_contains('已違規下架', $c->body);
    assert_eq('taken_down', db_value('SELECT status FROM products WHERE id = ?', [(int)$p['id']]), '商品狀態由 admin 設為 taken_down');
    foreach ([$pending, $confirmed] as $o) {
        $row = db_one('SELECT status, cancelled_by, cancel_reason FROM orders WHERE id = ?', [(int)$o['id']]);
        assert_eq('cancelled', $row['status'], '進行中訂單應取消');
        assert_eq((int)$admin['id'], (int)$row['cancelled_by']);
        assert_contains('下架', (string)$row['cancel_reason']);
    }
    assert_eq('completed', db_value('SELECT status FROM orders WHERE id = ?', [(int)$done['id']]), '已完成訂單不受影響');
    assert_eq(1, adm_t_notif_count((int)$b1['id'], 'order_cancelled'));
    assert_eq(1, adm_t_notif_count((int)$b2['id'], 'order_cancelled'));
    assert_eq(0, adm_t_notif_count((int)$b3['id'], 'order_cancelled'));
    assert_contains('取消進行中訂單 2 筆', (string)db_value("SELECT detail FROM admin_logs WHERE action = 'takedown_product' AND target_id = ?", [(int)$p['id']]));

    // 透過檢舉成立下架也一樣會取消
    $p2 = make_product((int)$seller['id']);
    $o2 = make_order($p2, (int)$b1['id'], 'pending');
    $rc = login_as($b2);
    $rc->post('report.php?type=product&id=' . $p2['id'], ['reason' => 'infringement', 'detail' => ADM_T_DETAIL], false);
    $rid = (int)db_value("SELECT id FROM reports WHERE reporter_id = ? AND target_type = 'product' AND target_id = ?", [(int)$b2['id'], (int)$p2['id']]);
    $c->post('admin/report.php?id=' . $rid, ['decision' => 'resolved', 'action' => 'takedown', 'admin_note' => '確認盜版']);
    assert_eq('taken_down', db_value('SELECT status FROM products WHERE id = ?', [(int)$p2['id']]));
    assert_eq('cancelled', db_value('SELECT status FROM orders WHERE id = ?', [(int)$o2['id']]));
    assert_eq(1, adm_t_log_count('resolve_report', 'report', $rid));
});

test('AC-ADM-17 封鎖使用者 → 其進行中的買賣訂單自動取消、交易中商品回到上架中、通知對方', function () {
    $admin = make_admin();
    $bad = make_user();
    $seller = make_user();
    $buyer = make_user();
    // 被封鎖者是買家：已確認的訂單（商品交易中）
    $p1 = make_product((int)$seller['id'], ['status' => 'reserved']);
    $o1 = make_order($p1, (int)$bad['id'], 'confirmed');
    // 被封鎖者是賣家：待確認的訂單
    $p2 = make_product((int)$bad['id']);
    $o2 = make_order($p2, (int)$buyer['id'], 'pending');
    // 已完成的訂單不受影響
    $p3 = make_product((int)$seller['id'], ['status' => 'sold']);
    $o3 = make_order($p3, (int)$bad['id'], 'completed');

    $c = login_as($admin);
    $c->post('admin/user.php?id=' . $bad['id'], ['action' => 'block', 'reason' => '多次放鳥經檢舉成立']);
    assert_eq('blocked', db_value('SELECT status FROM users WHERE id = ?', [(int)$bad['id']]));
    assert_eq('cancelled', db_value('SELECT status FROM orders WHERE id = ?', [(int)$o1['id']]));
    assert_eq('cancelled', db_value('SELECT status FROM orders WHERE id = ?', [(int)$o2['id']]));
    assert_eq('completed', db_value('SELECT status FROM orders WHERE id = ?', [(int)$o3['id']]));
    assert_eq('available', db_value('SELECT status FROM products WHERE id = ?', [(int)$p1['id']]), '交易中商品應回到上架中');
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'order_cancelled'", [(int)$seller['id']]), '賣家應收到取消通知');
    assert_eq(1, (int)db_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'order_cancelled'", [(int)$buyer['id']]), '買家應收到取消通知');
    assert_contains('取消進行中訂單 2 筆', (string)db_value("SELECT detail FROM admin_logs WHERE action = 'block_user' AND target_id = ? ORDER BY id DESC LIMIT 1", [(int)$bad['id']]));
});
