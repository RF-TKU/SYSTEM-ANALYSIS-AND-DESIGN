<?php
declare(strict_types=1);

/**
 * 檢舉與申訴（admin 模組）— 使用者端領域函式，report.php、appeal.php、admin/* 共用。
 *
 * 規則（docs/ARCHITECTURE.md 第 6 節、章程 A8、部署決策 #5 #6）：
 * - 理由依檢舉對象限制（REPORT_REASONS_BY_TYPE）；放鳥／交易糾紛必須從訂單發起，檢舉人須為該訂單買方或賣方。
 * - 放鳥（no_show）必須附訂單留言紀錄：該訂單沒有任何留言時拒絕。
 * - 不能檢舉自己或自己的內容；同一人對同一對象已有待處理檢舉時拒絕。
 * - reported_user_id 一律由伺服器端算出。
 * - 對共筆的檢舉送出後立即把 active 的共筆改為 hidden（暫時下架待審），並通知作者。
 */

const REPORT_REASONS_BY_TYPE = [
    'order'   => ['no_show', 'dispute', 'harassment', 'other'],
    'product' => ['infringement', 'fake_info', 'other'],
    'note'    => ['infringement', 'fake_info', 'other'],
    'user'    => ['harassment', 'fake_info', 'other'],
    'review'  => ['harassment', 'fake_info', 'other'],
];

const REPORT_DETAIL_MIN = 10;
const REPORT_DETAIL_MAX = 1000;
const APPEAL_CONTENT_MIN = 10;
const APPEAL_CONTENT_MAX = 2000;

/** 檢舉／申訴的業務錯誤（交易會 rollback，訊息直接顯示給使用者） */
final class ReportError extends RuntimeException
{
}

/** 理由的顯示文字（評價的 harassment 顯示為「報復性或不當評價」） */
function report_reason_label(string $type, ?string $reason): string
{
    if ($type === 'review' && $reason === 'harassment') {
        return '報復性或不當評價';
    }
    return label(REPORT_REASON_LABELS, $reason);
}

/**
 * 載入被檢舉對象。回傳：
 *   type, id, owner_id（內容擁有者；訂單為 null，依檢舉人決定）, title, status, link（公開頁面）, row（原始資料）
 */
function report_load_target(string $type, int $id): ?array
{
    switch ($type) {
        case 'user':
            $row = db_one('SELECT id, nickname, school, department, role, status, created_at FROM users WHERE id = ?', [$id]);
            if ($row === null) {
                return null;
            }
            return ['type' => 'user', 'id' => $id, 'owner_id' => (int)$row['id'], 'title' => (string)$row['nickname'],
                    'status' => (string)$row['status'], 'link' => 'user.php?id=' . $id, 'row' => $row];
        case 'product':
            $row = db_one(
                'SELECT p.*, u.nickname AS seller_name FROM products p JOIN users u ON u.id = p.seller_id WHERE p.id = ?',
                [$id]
            );
            if ($row === null) {
                return null;
            }
            return ['type' => 'product', 'id' => $id, 'owner_id' => (int)$row['seller_id'], 'title' => (string)$row['title'],
                    'status' => (string)$row['status'], 'link' => 'listing.php?id=' . $id, 'row' => $row];
        case 'note':
            $row = db_one(
                'SELECT n.*, u.nickname AS author_name FROM notes n JOIN users u ON u.id = n.user_id WHERE n.id = ?',
                [$id]
            );
            if ($row === null) {
                return null;
            }
            return ['type' => 'note', 'id' => $id, 'owner_id' => (int)$row['user_id'], 'title' => (string)$row['title'],
                    'status' => (string)$row['status'], 'link' => 'note.php?id=' . $id, 'row' => $row];
        case 'review':
            $row = db_one(
                'SELECT r.*, a.nickname AS reviewer_name, b.nickname AS reviewee_name
                   FROM reviews r JOIN users a ON a.id = r.reviewer_id JOIN users b ON b.id = r.reviewee_id
                  WHERE r.id = ?',
                [$id]
            );
            if ($row === null) {
                return null;
            }
            return ['type' => 'review', 'id' => $id, 'owner_id' => (int)$row['reviewer_id'],
                    'title' => $row['reviewer_name'] . ' 對 ' . $row['reviewee_name'] . ' 的評價',
                    'status' => (int)$row['is_hidden'] === 1 ? 'hidden' : 'visible',
                    'link' => 'user.php?id=' . (int)$row['reviewee_id'], 'row' => $row];
        case 'order':
            $row = db_one(
                'SELECT o.*, p.title AS product_title, b.nickname AS buyer_name, s.nickname AS seller_name
                   FROM orders o
                   JOIN products p ON p.id = o.product_id
                   JOIN users b ON b.id = o.buyer_id
                   JOIN users s ON s.id = o.seller_id
                  WHERE o.id = ?',
                [$id]
            );
            if ($row === null) {
                return null;
            }
            return ['type' => 'order', 'id' => $id, 'owner_id' => null, 'title' => '訂單 #' . $id . '《' . $row['product_title'] . '》',
                    'status' => (string)$row['status'], 'link' => 'order.php?id=' . $id, 'row' => $row];
    }
    return null;
}

/**
 * 檢舉人是否看得到這個對象：與一般頁面的檢視權限一致（listing.php、note.php、user.php 會回 404 的內容，
 * 檢舉頁也不顯示），避免藉由 report.php?type=…&id=… 逐一讀取已下架商品、隱藏共筆／評價、未驗證帳號。
 * 管理員全部可看；訂單另由 report_is_order_party() 檢查；自己的內容另由 report_is_own() 回 403。
 */
function report_target_visible(array $target, array $viewer): bool
{
    if (($viewer['role'] ?? '') === 'admin' || $target['type'] === 'order') {
        return true;
    }
    if ($target['owner_id'] !== null && (int)$target['owner_id'] === (int)$viewer['id']) {
        return true;
    }
    $row = $target['row'];
    return match ($target['type']) {
        'user'    => db_value('SELECT email_verified_at FROM users WHERE id = ?', [(int)$row['id']]) !== null,
        'product' => in_array($row['status'], ['available', 'reserved', 'sold'], true)
                     && db_value('SELECT status FROM users WHERE id = ?', [(int)$row['seller_id']]) === 'active',
        // 檢舉審查中（hidden）的共筆仍可由其他人補充檢舉（admin_handle_report 會等所有檢舉都處理完才恢復）；頁面只顯示標題與課程，不顯示連結與說明
        'note'    => in_array($row['status'], ['active', 'hidden'], true)
                     && db_value('SELECT status FROM users WHERE id = ?', [(int)$row['user_id']]) === 'active',
        'review'  => (int)$row['is_hidden'] === 0,
        default   => false,
    };
}

/** 是否為訂單當事人（買方或賣方） */
function report_is_order_party(array $target, int $userId): bool
{
    return $target['type'] === 'order'
        && in_array($userId, [(int)$target['row']['buyer_id'], (int)$target['row']['seller_id']], true);
}

/** 是否在檢舉自己或自己的內容 */
function report_is_own(array $target, int $userId): bool
{
    if ($target['type'] === 'order') {
        // 訂單的被檢舉人是「另一方」；買賣同一人（不應發生）也視為檢舉自己
        return (int)$target['row']['buyer_id'] === (int)$target['row']['seller_id'];
    }
    return $target['owner_id'] !== null && (int)$target['owner_id'] === $userId;
}

/** 伺服器端算出被檢舉人：內容擁有者；訂單為檢舉人以外的另一方 */
function report_reported_user_id(array $target, int $reporterId): ?int
{
    if ($target['type'] === 'order') {
        $buyer = (int)$target['row']['buyer_id'];
        $seller = (int)$target['row']['seller_id'];
        return match ($reporterId) {
            $buyer  => $seller,
            $seller => $buyer,
            default => null,
        };
    }
    return $target['owner_id'] !== null ? (int)$target['owner_id'] : null;
}

/** 對象本身狀態不適合再檢舉時回傳原因 */
function report_target_problem(array $target): ?string
{
    return match ($target['type']) {
        'product' => $target['status'] === 'taken_down' ? '此商品已被管理員下架，不需要再檢舉' : null,
        'note'    => in_array($target['status'], ['taken_down', 'removed'], true) ? '此共筆已下架或已刪除，不需要再檢舉' : null,
        'review'  => $target['status'] === 'hidden' ? '此評價已被管理員隱藏，不需要再檢舉' : null,
        default   => null,
    };
}

/** 訂單留言串（放鳥／交易糾紛的佐證） */
function report_order_messages(int $orderId): array
{
    return db_all(
        'SELECT m.id, m.sender_id, m.body, m.created_at, u.nickname AS sender_name
           FROM order_messages m JOIN users u ON u.id = m.sender_id
          WHERE m.order_id = ?
          ORDER BY m.created_at, m.id',
        [$orderId]
    );
}

/** 同一人對同一對象是否已有待處理檢舉 */
function report_has_open(int $reporterId, string $type, int $targetId): bool
{
    return (bool)db_value(
        "SELECT 1 FROM reports WHERE reporter_id = ? AND target_type = ? AND target_id = ? AND status = 'open' LIMIT 1",
        [$reporterId, $type, $targetId]
    );
}

/** 驗證檢舉表單，回傳 [欄位 => 錯誤訊息] */
function report_validate(array $reporter, array $target, string $reason, string $detail): array
{
    $errors = [];
    $uid = (int)$reporter['id'];
    $type = $target['type'];
    if ($type === 'order' && !report_is_order_party($target, $uid)) {
        $errors['target'] = '只有這筆訂單的買方或賣方可以檢舉此訂單';
    }
    if (report_is_own($target, $uid)) {
        $errors['target'] = '不能檢舉自己或自己的內容';
    }
    if ($p = report_target_problem($target)) {
        $errors['target'] = $p;
    }
    if (!in_array($reason, REPORT_REASONS_BY_TYPE[$type] ?? [], true)) {
        $errors['reason'] = '請選擇檢舉理由';
    } elseif ($reason === 'no_show' && !report_order_messages((int)$target['id'])) {
        $errors['reason'] = '檢舉放鳥必須附上訂單留言紀錄，這筆訂單目前沒有任何留言，請先在訂單頁留言約定面交細節';
    }
    if ($p = length_problem($detail, '檢舉說明', REPORT_DETAIL_MIN, REPORT_DETAIL_MAX)) {
        $errors['detail'] = $p;
    }
    if (!$errors && report_has_open($uid, $type, (int)$target['id'])) {
        $errors['target'] = '您已經檢舉過這個項目，管理員處理中，請勿重複檢舉';
    }
    return $errors;
}

/**
 * 建立檢舉（呼叫前先通過 report_validate）。
 * 交易內鎖住檢舉人那一列，避免同時送出造成重複檢舉。
 * @return array{id:int, note_hidden:bool}
 */
function report_create(array $reporter, array $target, string $reason, string $detail): array
{
    $uid = (int)$reporter['id'];
    $type = $target['type'];
    $targetId = (int)$target['id'];
    $reportedUserId = report_reported_user_id($target, $uid);
    if ($reportedUserId === null || $reportedUserId === $uid) {
        throw new ReportError('不能檢舉自己或自己的內容');
    }
    return db_transaction(function () use ($uid, $type, $targetId, $reportedUserId, $reason, $detail, $target): array {
        db_one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$uid]);
        if (report_has_open($uid, $type, $targetId)) {
            throw new ReportError('您已經檢舉過這個項目，管理員處理中，請勿重複檢舉');
        }
        if ($reason === 'no_show' && !report_order_messages($targetId)) {
            throw new ReportError('檢舉放鳥必須附上訂單留言紀錄');
        }
        $reportId = db_insert(
            'INSERT INTO reports (reporter_id, target_type, target_id, reported_user_id, order_id, reason, detail) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$uid, $type, $targetId, $reportedUserId, $type === 'order' ? $targetId : null, $reason, $detail]
        );
        $hidden = false;
        if ($type === 'note') {
            // 部署決策 #6：共筆有人檢舉就下架（暫時隱藏，待管理員審查）
            $hidden = db_exec("UPDATE notes SET status = 'hidden' WHERE id = ? AND status = 'active'", [$targetId]) === 1;
            if ($hidden) {
                notify(
                    $reportedUserId,
                    'content_takedown',
                    '您的共筆「' . str_limit($target['title'], 40) . '」被檢舉，已暫時下架，管理員將於 2 個工作日內審查。如有異議可提出申訴。',
                    'appeal.php?type=takedown&related_id=' . $targetId
                );
            }
        }
        return ['id' => $reportId, 'note_hidden' => $hidden];
    });
}

/** 檢舉成功後導回的頁面 */
function report_after_redirect(array $target): string
{
    return match ($target['type']) {
        'note'   => 'notes.php',                       // 共筆已隱藏，回共筆列表
        'review' => 'user.php?id=' . (int)$target['row']['reviewee_id'],
        default  => $target['link'],
    };
}

/** 某使用者被檢舉的累計數 */
function report_user_counts(int $userId): array
{
    $row = db_one(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'open'), 0) AS open_count,
                COALESCE(SUM(status = 'resolved'), 0) AS resolved_count,
                COALESCE(SUM(status = 'dismissed'), 0) AS dismissed_count
           FROM reports WHERE reported_user_id = ?",
        [$userId]
    ) ?? [];
    return [
        'total'     => (int)($row['total'] ?? 0),
        'open'      => (int)($row['open_count'] ?? 0),
        'resolved'  => (int)($row['resolved_count'] ?? 0),
        'dismissed' => (int)($row['dismissed_count'] ?? 0),
    ];
}

/** 被檢舉對象的簡短文字，例如「商品 #3《資料庫系統》」 */
function report_target_text(string $type, int $id, ?string $title = null): string
{
    $text = label(REPORT_TARGET_LABELS, $type) . ' #' . $id;
    if ($title !== null && $title !== '') {
        $text .= in_array($type, ['product', 'note'], true) ? '《' . str_limit($title, 30) . '》' : '（' . str_limit($title, 30) . '）';
    }
    return $text;
}

// ---------------------------------------------------------------- 申訴

/** 使用者目前被下架的內容（商品 taken_down、共筆 hidden / taken_down） */
function user_takedown_contents(int $userId): array
{
    $items = [];
    foreach (db_all("SELECT id, title, status FROM products WHERE seller_id = ? AND status = 'taken_down' ORDER BY id DESC", [$userId]) as $p) {
        $items[] = ['kind' => 'product', 'id' => (int)$p['id'], 'title' => (string)$p['title'], 'status' => (string)$p['status']];
    }
    foreach (db_all("SELECT id, title, status FROM notes WHERE user_id = ? AND status IN ('hidden', 'taken_down') ORDER BY id DESC", [$userId]) as $n) {
        $items[] = ['kind' => 'note', 'id' => (int)$n['id'], 'title' => (string)$n['title'], 'status' => (string)$n['status']];
    }
    return $items;
}

/**
 * 下架申訴的相關編號可能是商品或共筆（appeals 沒有存類型），依「擁有者＋目前為下架狀態」找出候選。
 * @return list<array{kind:string,id:int,title:string,status:string}>
 */
function appeal_takedown_candidates(int $userId, int $relatedId): array
{
    return array_values(array_filter(user_takedown_contents($userId), fn($c) => $c['id'] === $relatedId));
}

/** 檢舉結果申訴：使用者必須是該檢舉的檢舉人或被檢舉人，且檢舉已處理 */
function appeal_report_for(int $userId, int $reportId): ?array
{
    return db_one(
        "SELECT * FROM reports WHERE id = ? AND (reporter_id = ? OR reported_user_id = ?) AND status IN ('resolved', 'dismissed')",
        [$reportId, $userId, $userId]
    );
}

/** 使用者可以提出檢舉結果申訴的檢舉（最近 20 筆） */
function appeal_report_options(int $userId): array
{
    return db_all(
        "SELECT id, target_type, target_id, reason, status, reporter_id, handled_at FROM reports
          WHERE (reporter_id = ? OR reported_user_id = ?) AND status IN ('resolved', 'dismissed')
          ORDER BY id DESC LIMIT 20",
        [$userId, $userId]
    );
}

function appeal_has_pending(int $userId, string $type, ?int $relatedId): bool
{
    return (bool)db_value(
        "SELECT 1 FROM appeals WHERE user_id = ? AND appeal_type = ? AND related_id <=> ? AND status = 'pending' LIMIT 1",
        [$userId, $type, $relatedId]
    );
}

/**
 * 驗證申訴表單。$isBlocked = 被封鎖者（只能提 block 申訴）。
 * @return array<string,string>
 */
function appeal_validate(int $userId, bool $isBlocked, string $type, ?int $relatedId, string $content): array
{
    $errors = [];
    $allowed = $isBlocked ? ['block'] : ['takedown', 'report'];
    if (!in_array($type, $allowed, true)) {
        $errors['appeal_type'] = $isBlocked ? '帳號被封鎖時只能提出封鎖申訴' : '請選擇申訴類型';
    } elseif ($type === 'takedown') {
        if ($relatedId === null || $relatedId <= 0) {
            $errors['related_id'] = '請填寫被下架的商品或共筆編號';
        } elseif (!appeal_takedown_candidates($userId, $relatedId)) {
            $errors['related_id'] = '找不到您被下架的商品或共筆 #' . $relatedId;
        }
    } elseif ($type === 'report') {
        if ($relatedId === null || $relatedId <= 0) {
            $errors['related_id'] = '請填寫檢舉編號';
        } elseif (!appeal_report_for($userId, $relatedId)) {
            $errors['related_id'] = '找不到與您有關且已處理的檢舉 #' . $relatedId;
        }
    }
    if ($p = length_problem($content, '申訴內容', APPEAL_CONTENT_MIN, APPEAL_CONTENT_MAX)) {
        $errors['content'] = $p;
    }
    if (!$errors && appeal_has_pending($userId, $type, $type === 'block' ? null : $relatedId)) {
        $errors['appeal_type'] = '您已經對同一事項提出申訴，管理員處理中，請耐心等候';
    }
    return $errors;
}

/** 建立申訴（呼叫前先通過 appeal_validate） */
function appeal_create(int $userId, string $type, ?int $relatedId, string $content): int
{
    $relatedId = $type === 'block' ? null : $relatedId;
    return db_transaction(function () use ($userId, $type, $relatedId, $content): int {
        db_one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
        if (appeal_has_pending($userId, $type, $relatedId)) {
            throw new ReportError('您已經對同一事項提出申訴，管理員處理中，請耐心等候');
        }
        return db_insert(
            'INSERT INTO appeals (user_id, appeal_type, related_id, content) VALUES (?, ?, ?, ?)',
            [$userId, $type, $relatedId, $content]
        );
    });
}

/** 申訴的相關編號顯示文字 */
function appeal_related_text(string $type, ?int $relatedId): string
{
    if ($relatedId === null) {
        return '—';
    }
    return match ($type) {
        'takedown' => '商品／共筆 #' . $relatedId,
        'report'   => '檢舉 #' . $relatedId,
        default    => '#' . $relatedId,
    };
}

// ---------------------------------------------------------------- 狀態標籤（前台申訴頁與後台共用）

/** 狀態標籤 */
function admin_status_tag(string $text, string $tone = ''): string
{
    $cls = match ($tone) {
        'green' => ' tag-green', 'orange' => ' tag-orange', 'red' => ' tag-red', 'gray' => ' tag-gray', default => '',
    };
    return '<span class="tag' . $cls . '">' . e($text) . '</span>';
}

function report_status_tag(string $status): string
{
    return admin_status_tag(label(REPORT_STATUS_LABELS, $status), ['open' => 'orange', 'resolved' => 'red', 'dismissed' => 'gray'][$status] ?? '');
}

function appeal_status_tag(string $status): string
{
    return admin_status_tag(label(APPEAL_STATUS_LABELS, $status), ['pending' => 'orange', 'approved' => 'green', 'rejected' => 'gray'][$status] ?? '');
}

function admin_user_tag(string $status): string
{
    return admin_status_tag(label(USER_STATUS_LABELS, $status), $status === 'blocked' ? 'red' : 'green');
}

function admin_product_tag(string $status): string
{
    return admin_status_tag(label(PRODUCT_STATUS_LABELS, $status), ['available' => 'green', 'reserved' => 'orange', 'taken_down' => 'red'][$status] ?? 'gray');
}

function admin_note_tag(string $status): string
{
    return admin_status_tag(label(NOTE_STATUS_LABELS, $status), ['active' => 'green', 'hidden' => 'orange', 'taken_down' => 'red'][$status] ?? 'gray');
}
