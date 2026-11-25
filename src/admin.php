<?php
declare(strict_types=1);

/**
 * 管理員後台（admin 模組）領域函式：操作紀錄、黑名單封鎖／解除、內容下架／恢復、評價隱藏、
 * 檢舉處理、申訴處理、儀表板統計。
 *
 * - 所有後台變更都呼叫 admin_log() 寫入 admin_logs。
 * - 狀態變更一律用「條件式 UPDATE（WHERE 目前狀態）＋交易」，影響列數不對就丟 AdminActionError 讓交易 rollback。
 * - Email（封鎖／解除封鎖／封鎖申訴結果）在交易 commit 之後才寄出（admin_tx 的延遲寄信佇列）。
 */

require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/orders.php';   // order_cancel_open_for_product()：商品違規下架時取消進行中訂單

const REPORT_REVIEW_THRESHOLD = 3;      // 成立＋未處理檢舉累計達 3 件 → 待審查使用者
const REPORT_SLA_BUSINESS_DAYS = 2;     // 管理員 2 個工作日內審查（章程 A8）
const REVIEW_ANOMALY_DAYS = 7;          // 評價異常：7 天內
const REVIEW_ANOMALY_MIN = 3;           //   ≥ 3 則
const REVIEW_LOW_RATING = 2;            //   ≤ 2 星

const REPORT_ACTION_LABELS = [
    'takedown'    => '下架內容',
    'hide_review' => '隱藏評價',
    'block_user'  => '封鎖被檢舉人',
    'warn'        => '站內警告',
    'none'        => '不做處置',
    'restore'     => '恢復內容',
];

const ADMIN_ACTION_LABELS = [
    'block_user'       => '封鎖使用者',
    'unblock_user'     => '解除封鎖',
    'warn_user'        => '警告使用者',
    'takedown_product' => '商品違規下架',
    'restore_product'  => '恢復商品',
    'takedown_note'    => '共筆違規下架',
    'restore_note'     => '恢復共筆',
    'hide_review'      => '隱藏評價',
    'unhide_review'    => '取消隱藏評價',
    'resolve_report'   => '檢舉成立',
    'dismiss_report'   => '檢舉不成立',
    'approve_appeal'   => '申訴成立',
    'reject_appeal'    => '申訴駁回',
    'setup_admin'      => '建立管理員',
];

/** 後台操作的業務錯誤（訊息直接顯示給管理員） */
final class AdminActionError extends RuntimeException
{
}

// ---------------------------------------------------------------- 基礎

function admin_log(int $adminId, string $action, string $targetType, ?int $targetId, string $detail = ''): void
{
    db_insert(
        'INSERT INTO admin_logs (admin_id, action, target_type, target_id, detail) VALUES (?, ?, ?, ?, ?)',
        [$adminId, mb_substr($action, 0, 50), mb_substr($targetType, 0, 20), $targetId, mb_substr($detail, 0, 500)]
    );
}

/** 交易 commit 後才寄出的信 */
function admin_defer_mail(string $to, string $subject, string $body): void
{
    $GLOBALS['_admin_mail_queue'][] = [$to, $subject, $body];
}

/** 後台交易：callback 內的變更全部成功才 commit，commit 後寄出延遲的信件 */
function admin_tx(callable $fn): mixed
{
    $GLOBALS['_admin_mail_queue'] = [];
    try {
        $result = db_transaction($fn);
    } catch (Throwable $e) {
        $GLOBALS['_admin_mail_queue'] = [];
        throw $e;
    }
    $queue = $GLOBALS['_admin_mail_queue'];
    $GLOBALS['_admin_mail_queue'] = [];
    foreach ($queue as [$to, $subject, $body]) {
        if (!send_mail($to, $subject, $body)) {
            app_log('warning', '後台通知信寄送失敗', ['subject' => $subject]);
        }
    }
    return $result;
}

function admin_mail_body(string $nickname, string $text): string
{
    return "{$nickname} 您好：\n\n{$text}\n\n— 二手教科書與共筆智慧媒合系統";
}

/** 表單的 return 參數：只接受後台頁面的相對路徑（防 open redirect） */
function admin_return_path(string $fallback): string
{
    $r = input('return');
    if ($r !== '' && preg_match('~^admin/[a-z\-]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$~', $r)) {
        return $r;
    }
    return $fallback;
}

/** 目前頁面（含白名單查詢參數）的路徑，給表單的 return 欄位用 */
function admin_current_path(array $keys): string
{
    $q = [];
    foreach ($keys as $k) {
        $v = $_GET[$k] ?? null;
        if (is_string($v) && $v !== '') {
            $q[$k] = $v;
        }
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
    return 'admin/' . $script . ($q ? '?' . http_build_query($q) : '');
}

/** LIKE 查詢的萬用字元跳脫 */
function admin_like(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}

/** 必填文字欄位檢查：空白時回「請填寫…」，否則檢查長度 */
function admin_text_problem(string $value, string $field, int $max, int $min = 2): ?string
{
    if ($value === '') {
        return "請填寫{$field}";
    }
    return length_problem($value, $field, $min, $max);
}

function admin_exists(): bool
{
    return (bool)db_value("SELECT 1 FROM users WHERE role = 'admin' LIMIT 1");
}

// ---------------------------------------------------------------- 黑名單

/**
 * 封鎖使用者（需在交易內呼叫）。$skipIfBlocked=true 時對已封鎖者不報錯，回傳 false。
 */
function admin_block_user_tx(array $admin, int $userId, string $reason, bool $skipIfBlocked = false): bool
{
    $reason = trim($reason);
    if ($p = admin_text_problem($reason, '封鎖原因', 200)) {
        throw new AdminActionError($p);
    }
    $u = db_one('SELECT id, email, nickname, role, status FROM users WHERE id = ? FOR UPDATE', [$userId]);
    if ($u === null) {
        throw new AdminActionError('找不到這個使用者');
    }
    if ((int)$u['id'] === (int)$admin['id']) {
        throw new AdminActionError('不能封鎖自己');
    }
    if ($u['role'] === 'admin') {
        throw new AdminActionError('不能封鎖管理員帳號');
    }
    if ($u['status'] === 'blocked') {
        if ($skipIfBlocked) {
            return false;
        }
        throw new AdminActionError('此使用者已經是封鎖狀態');
    }
    $n = db_exec(
        "UPDATE users SET status = 'blocked', blocked_reason = ?, blocked_at = NOW() WHERE id = ? AND status = 'active' AND role = 'user'",
        [$reason, $userId]
    );
    if ($n !== 1) {
        throw new AdminActionError('封鎖失敗，使用者狀態已變更，請重新整理後再試');
    }
    // 取消被封鎖者所有進行中的訂單（買或賣），並通知交易對方
    $cancelled = order_cancel_open_for_user($userId, '交易對方帳號已被停權', (int)$admin['id']);
    admin_log((int)$admin['id'], 'block_user', 'user', $userId, '原因：' . $reason . ($cancelled > 0 ? "；取消進行中訂單 {$cancelled} 筆" : ''));
    notify($userId, 'account', '您的帳號已被管理員封鎖（原因：' . str_limit($reason, 80) . '），如有異議可提出申訴。', 'appeal.php');
    admin_defer_mail($u['email'], '【二手書媒合】帳號封鎖通知', admin_mail_body(
        $u['nickname'],
        "您的帳號已於 " . format_datetime(now()) . " 被管理員封鎖。\n封鎖原因：{$reason}\n\n封鎖期間無法登入、上架與交易。"
        . "\n如有異議，請到登入頁輸入帳號密碼後點選「對封鎖提出申訴」，或前往：" . absolute_url('appeal.php')
    ));
    return true;
}

/** 解除封鎖（需在交易內呼叫）。$mail=false 時由呼叫端自行寄信（例如申訴結果信）。 */
function admin_unblock_user_tx(array $admin, int $userId, string $note = '', bool $mail = true): void
{
    $u = db_one('SELECT id, email, nickname, status, blocked_reason FROM users WHERE id = ? FOR UPDATE', [$userId]);
    if ($u === null) {
        throw new AdminActionError('找不到這個使用者');
    }
    if ($u['status'] !== 'blocked') {
        throw new AdminActionError('此使用者目前沒有被封鎖');
    }
    $n = db_exec(
        "UPDATE users SET status = 'active', blocked_reason = NULL, blocked_at = NULL WHERE id = ? AND status = 'blocked'",
        [$userId]
    );
    if ($n !== 1) {
        throw new AdminActionError('解除封鎖失敗，使用者狀態已變更，請重新整理後再試');
    }
    admin_log((int)$admin['id'], 'unblock_user', 'user', $userId, trim('原封鎖原因：' . ($u['blocked_reason'] ?? '') . ($note !== '' ? '；說明：' . $note : '')));
    notify($userId, 'account', '您的帳號已解除封鎖，可以正常使用。', 'index.php');
    if ($mail) {
        admin_defer_mail($u['email'], '【二手書媒合】帳號解除封鎖通知', admin_mail_body(
            $u['nickname'],
            '您的帳號已於 ' . format_datetime(now()) . " 由管理員解除封鎖，現在可以重新登入使用。"
            . ($note !== '' ? "\n管理員說明：{$note}" : '') . "\n登入：" . absolute_url('login.php')
        ));
    }
}

function admin_block_user(array $admin, int $userId, string $reason): void
{
    admin_tx(fn() => admin_block_user_tx($admin, $userId, $reason));
}

function admin_unblock_user(array $admin, int $userId, string $note = ''): void
{
    admin_tx(fn() => admin_unblock_user_tx($admin, $userId, $note));
}

/** 站內警告（需在交易內呼叫） */
function admin_warn_user_tx(array $admin, int $userId, string $message): void
{
    $message = trim($message);
    if ($p = admin_text_problem($message, '警告內容', 200)) {
        throw new AdminActionError($p);
    }
    if (!db_value('SELECT 1 FROM users WHERE id = ?', [$userId])) {
        throw new AdminActionError('找不到這個使用者');
    }
    admin_log((int)$admin['id'], 'warn_user', 'user', $userId, $message);
    notify($userId, 'account', '管理員警告：' . $message, 'terms.php');
}

// ---------------------------------------------------------------- 內容下架／恢復

function admin_product_takedown_tx(array $admin, int $productId, string $reason): void
{
    $reason = trim($reason);
    if ($p = admin_text_problem($reason, '下架原因', 200)) {
        throw new AdminActionError($p);
    }
    $p = db_one('SELECT id, seller_id, title, status FROM products WHERE id = ? FOR UPDATE', [$productId]);
    if ($p === null) {
        throw new AdminActionError('找不到這個商品');
    }
    if ($p['status'] === 'taken_down') {
        throw new AdminActionError('此商品已經是違規下架狀態');
    }
    if (db_exec("UPDATE products SET status = 'taken_down' WHERE id = ? AND status = ?", [$productId, $p['status']]) !== 1) {
        throw new AdminActionError('下架失敗，商品狀態已變更，請重新整理後再試');
    }
    // 同一交易內取消該商品所有 pending／confirmed 訂單並通知買家（orders 模組介面；先鎖商品再鎖訂單）
    $cancelled = order_cancel_open_for_product($productId, '商品因違反使用規範已被管理員下架', (int)$admin['id']);
    admin_log((int)$admin['id'], 'takedown_product', 'product', $productId, '原狀態：' . label(PRODUCT_STATUS_LABELS, $p['status']) . '；原因：' . $reason . ($cancelled > 0 ? '；取消進行中訂單 ' . $cancelled . ' 筆' : ''));
    notify(
        (int)$p['seller_id'],
        'content_takedown',
        '您的商品《' . str_limit($p['title'], 30) . '》因違反使用規範已被管理員下架（' . str_limit($reason, 60) . '）' . ($cancelled > 0 ? '，進行中的 ' . $cancelled . ' 筆訂單已取消' : '') . '，如有異議可提出申訴。',
        'appeal.php?type=takedown&related_id=' . $productId
    );
}

function admin_product_restore_tx(array $admin, int $productId, string $note = '', string $notifyType = 'content_takedown'): void
{
    $p = db_one('SELECT id, seller_id, title, status FROM products WHERE id = ? FOR UPDATE', [$productId]);
    if ($p === null) {
        throw new AdminActionError('找不到這個商品');
    }
    if (db_exec("UPDATE products SET status = 'available' WHERE id = ? AND status = 'taken_down'", [$productId]) !== 1) {
        throw new AdminActionError('只有「違規下架」的商品可以恢復');
    }
    admin_log((int)$admin['id'], 'restore_product', 'product', $productId, $note);
    notify((int)$p['seller_id'], $notifyType, '您的商品《' . str_limit($p['title'], 30) . '》已由管理員恢復上架。', 'listing.php?id=' . $productId);
}

function admin_note_takedown_tx(array $admin, int $noteId, string $reason): void
{
    $reason = trim($reason);
    if ($p = admin_text_problem($reason, '下架原因', 200)) {
        throw new AdminActionError($p);
    }
    $n = db_one('SELECT id, user_id, title, status FROM notes WHERE id = ? FOR UPDATE', [$noteId]);
    if ($n === null) {
        throw new AdminActionError('找不到這份共筆');
    }
    if (!in_array($n['status'], ['active', 'hidden'], true)) {
        throw new AdminActionError('此共筆目前為「' . label(NOTE_STATUS_LABELS, $n['status']) . '」，不能下架');
    }
    if (db_exec("UPDATE notes SET status = 'taken_down' WHERE id = ? AND status = ?", [$noteId, $n['status']]) !== 1) {
        throw new AdminActionError('下架失敗，共筆狀態已變更，請重新整理後再試');
    }
    admin_log((int)$admin['id'], 'takedown_note', 'note', $noteId, '原狀態：' . label(NOTE_STATUS_LABELS, $n['status']) . '；原因：' . $reason);
    notify(
        (int)$n['user_id'],
        'content_takedown',
        '您的共筆「' . str_limit($n['title'], 30) . '」經審查確認違規，已下架（' . str_limit($reason, 60) . '），如有異議可提出申訴。',
        'appeal.php?type=takedown&related_id=' . $noteId
    );
}

function admin_note_restore_tx(array $admin, int $noteId, string $note = '', string $notifyType = 'content_takedown'): void
{
    $n = db_one('SELECT id, user_id, title, status FROM notes WHERE id = ? FOR UPDATE', [$noteId]);
    if ($n === null) {
        throw new AdminActionError('找不到這份共筆');
    }
    if (!in_array($n['status'], ['hidden', 'taken_down'], true)
        || db_exec('UPDATE notes SET status = \'active\' WHERE id = ? AND status = ?', [$noteId, $n['status']]) !== 1) {
        throw new AdminActionError('只有「檢舉審查中」或「違規下架」的共筆可以恢復');
    }
    admin_log((int)$admin['id'], 'restore_note', 'note', $noteId, '原狀態：' . label(NOTE_STATUS_LABELS, $n['status']) . ($note !== '' ? '；' . $note : ''));
    notify((int)$n['user_id'], $notifyType, '您的共筆「' . str_limit($n['title'], 30) . '」經管理員審查已恢復公開。', 'note.php?id=' . $noteId);
}

function admin_review_set_hidden_tx(array $admin, int $reviewId, bool $hidden, string $note = ''): void
{
    $r = db_one('SELECT id, reviewer_id, reviewee_id, rating, is_hidden FROM reviews WHERE id = ? FOR UPDATE', [$reviewId]);
    if ($r === null) {
        throw new AdminActionError('找不到這則評價');
    }
    $n = db_exec('UPDATE reviews SET is_hidden = ? WHERE id = ? AND is_hidden = ?', [$hidden ? 1 : 0, $reviewId, $hidden ? 0 : 1]);
    if ($n !== 1) {
        throw new AdminActionError($hidden ? '這則評價已經是隱藏狀態' : '這則評價目前沒有被隱藏');
    }
    admin_log((int)$admin['id'], $hidden ? 'hide_review' : 'unhide_review', 'review', $reviewId, $r['rating'] . ' 星' . ($note !== '' ? '；' . $note : ''));
    if ($hidden) {
        notify((int)$r['reviewer_id'], 'account', '您給出的一則評價經管理員複查後已被隱藏，不列入對方的平均評價。', null);
    }
}

// ---------------------------------------------------------------- 檢舉處理

/** 各類檢舉成立時可選的處置 */
function report_actions_for(string $targetType): array
{
    return match ($targetType) {
        'product', 'note' => ['takedown', 'block_user', 'warn', 'none'],
        'review'          => ['hide_review', 'block_user', 'warn', 'none'],
        default           => ['block_user', 'warn', 'none'],
    };
}

function report_resolution_label(?string $resolution): string
{
    if ($resolution === null || $resolution === '') {
        return '';
    }
    return implode('＋', array_map(fn($r) => label(REPORT_ACTION_LABELS, $r), explode('+', $resolution)));
}

/**
 * 處理檢舉。
 * $decision：dismissed（不成立；被隱藏的共筆在沒有其他待處理檢舉時恢復 active）
 *            resolved（成立；依 $action 處置，$alsoBlock 可同時封鎖被檢舉人）
 * 回傳處置摘要文字。
 */
function admin_handle_report(array $admin, int $reportId, string $decision, string $action, string $note, bool $alsoBlock = false, string $blockReason = ''): string
{
    $note = trim($note);
    if (!in_array($decision, ['resolved', 'dismissed'], true)) {
        throw new AdminActionError('請選擇處理結果（成立或不成立）');
    }
    if ($p = admin_text_problem($note, '處理說明', 1000)) {
        throw new AdminActionError($p);
    }
    return admin_tx(function () use ($admin, $reportId, $decision, $action, $note, $alsoBlock, $blockReason): string {
        $adminId = (int)$admin['id'];
        $r = db_one('SELECT * FROM reports WHERE id = ? FOR UPDATE', [$reportId]);
        if ($r === null) {
            throw new AdminActionError('找不到這筆檢舉');
        }
        if ($r['status'] !== 'open') {
            throw new AdminActionError('這筆檢舉已經處理過了');
        }
        $type = (string)$r['target_type'];
        $targetId = (int)$r['target_id'];
        $reportedId = $r['reported_user_id'] !== null ? (int)$r['reported_user_id'] : null;
        $target = report_load_target($type, $targetId);
        $targetText = report_target_text($type, $targetId, $target['title'] ?? null);
        $done = [];

        if ($decision === 'dismissed') {
            if ($type === 'note' && $target !== null && $target['status'] === 'hidden') {
                $others = (int)db_value(
                    "SELECT COUNT(*) FROM reports WHERE target_type = 'note' AND target_id = ? AND status = 'open' AND id <> ?",
                    [$targetId, $reportId]
                );
                if ($others === 0) {
                    admin_note_restore_tx($admin, $targetId, '檢舉 #' . $reportId . ' 不成立');
                    $done[] = 'restore';
                }
            }
        } else {
            if (!in_array($action, report_actions_for($type), true)) {
                throw new AdminActionError('請選擇適用於此檢舉的處置');
            }
            if ($target === null && in_array($action, ['takedown', 'hide_review'], true)) {
                throw new AdminActionError('被檢舉的內容已不存在，無法執行此處置');
            }
            $needsBlock = $action === 'block_user' || $alsoBlock;
            if (($needsBlock || $action === 'warn') && $reportedId === null) {
                throw new AdminActionError('這筆檢舉沒有被檢舉人，無法封鎖或警告');
            }
            switch ($action) {
                case 'takedown':
                    if ($type === 'product') {
                        if ($target['status'] !== 'taken_down') {
                            admin_product_takedown_tx($admin, $targetId, '檢舉 #' . $reportId . ' 成立：' . label(REPORT_REASON_LABELS, $r['reason']));
                        }
                    } elseif ($target['status'] !== 'taken_down') {
                        admin_note_takedown_tx($admin, $targetId, '檢舉 #' . $reportId . ' 成立：' . label(REPORT_REASON_LABELS, $r['reason']));
                    }
                    $done[] = 'takedown';
                    break;
                case 'hide_review':
                    if ($target['status'] !== 'hidden') {
                        admin_review_set_hidden_tx($admin, $targetId, true, '檢舉 #' . $reportId . ' 成立');
                    }
                    $done[] = 'hide_review';
                    break;
                case 'warn':
                    admin_warn_user_tx($admin, $reportedId, '您的' . $targetText . '被檢舉「' . report_reason_label($type, $r['reason']) . '」經審查成立：' . str_limit($note, 120));
                    $done[] = 'warn';
                    break;
                case 'block_user':
                case 'none':
                    break;
            }
            if ($needsBlock) {
                $reason = trim($blockReason) !== '' ? trim($blockReason) : label(REPORT_REASON_LABELS, $r['reason']) . '（檢舉 #' . $reportId . ' 成立）';
                admin_block_user_tx($admin, $reportedId, $reason, true);
                $done[] = 'block_user';
            }
        }
        $resolution = $done ? implode('+', $done) : 'none';
        $n = db_exec(
            "UPDATE reports SET status = ?, resolution = ?, admin_note = ?, handled_by = ?, handled_at = NOW() WHERE id = ? AND status = 'open'",
            [$decision, $resolution, $note, $adminId, $reportId]
        );
        if ($n !== 1) {
            throw new AdminActionError('這筆檢舉已經處理過了');
        }
        $summary = label(REPORT_STATUS_LABELS, $decision) . '；處置：' . report_resolution_label($resolution);
        admin_log($adminId, $decision === 'resolved' ? 'resolve_report' : 'dismiss_report', 'report', $reportId, $targetText . '；' . $summary . '；說明：' . $note);

        // 通知檢舉人與被檢舉人
        notify(
            (int)$r['reporter_id'],
            'report_result',
            '您檢舉的' . $targetText . '處理結果：' . ($decision === 'resolved' ? '檢舉成立，已處置（' . report_resolution_label($resolution) . '）' : '檢舉不成立') . '。如有異議可提出申訴。',
            'appeal.php?type=report&related_id=' . $reportId
        );
        if ($reportedId !== null) {
            notify(
                $reportedId,
                'report_result',
                $decision === 'resolved'
                    ? '您的' . $targetText . '被檢舉「' . report_reason_label($type, $r['reason']) . '」經審查成立（處置：' . report_resolution_label($resolution) . '），如有異議可提出申訴。'
                    : '您的' . $targetText . '被檢舉經審查不成立' . (in_array('restore', $done, true) ? '，內容已恢復公開' : '') . '，無需處理。',
                'appeal.php?type=report&related_id=' . $reportId
            );
        }
        return $summary;
    });
}

// ---------------------------------------------------------------- 申訴處理

/**
 * 處理申訴。$decision：approved / rejected；$reply 必填。
 * 成立時：block → 解除封鎖並寄信；takedown → 恢復內容（共筆 → active、商品 taken_down → available）。
 * $restoreKind：下架申訴的編號同時對應到商品與共筆時，指定要恢復哪一個（product / note）。
 */
function admin_handle_appeal(array $admin, int $appealId, string $decision, string $reply, ?string $restoreKind = null): string
{
    $reply = trim($reply);
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        throw new AdminActionError('請選擇申訴成立或駁回');
    }
    if ($p = admin_text_problem($reply, '回覆內容', 1000)) {
        throw new AdminActionError($p);
    }
    return admin_tx(function () use ($admin, $appealId, $decision, $reply, $restoreKind): string {
        $adminId = (int)$admin['id'];
        $a = db_one('SELECT * FROM appeals WHERE id = ? FOR UPDATE', [$appealId]);
        if ($a === null) {
            throw new AdminActionError('找不到這筆申訴');
        }
        if ($a['status'] !== 'pending') {
            throw new AdminActionError('這筆申訴已經處理過了');
        }
        $userId = (int)$a['user_id'];
        $u = db_one('SELECT id, email, nickname, status FROM users WHERE id = ?', [$userId]);
        $effect = '';
        if ($decision === 'approved') {
            if ($a['appeal_type'] === 'block') {
                if ($u !== null && $u['status'] === 'blocked') {
                    admin_unblock_user_tx($admin, $userId, '封鎖申訴 #' . $appealId . ' 成立', false);
                    $effect = '已解除封鎖';
                }
            } elseif ($a['appeal_type'] === 'takedown' && $a['related_id'] !== null) {
                $candidates = appeal_takedown_candidates($userId, (int)$a['related_id']);
                if (count($candidates) > 1) {
                    $candidates = array_values(array_filter($candidates, fn($c) => $c['kind'] === $restoreKind));
                    if (count($candidates) !== 1) {
                        throw new AdminActionError('此編號同時對應到商品與共筆，請選擇要恢復的內容');
                    }
                }
                if ($candidates) {
                    $c = $candidates[0];
                    if ($c['kind'] === 'product') {
                        admin_product_restore_tx($admin, $c['id'], '下架申訴 #' . $appealId . ' 成立', 'appeal_result');
                        $effect = '已恢復商品 #' . $c['id'];
                    } else {
                        admin_note_restore_tx($admin, $c['id'], '下架申訴 #' . $appealId . ' 成立', 'appeal_result');
                        $effect = '已恢復共筆 #' . $c['id'];
                    }
                } else {
                    $effect = '內容已不在下架狀態，未變更';
                }
            }
        }
        $n = db_exec(
            "UPDATE appeals SET status = ?, admin_reply = ?, handled_by = ?, handled_at = NOW() WHERE id = ? AND status = 'pending'",
            [$decision, $reply, $adminId, $appealId]
        );
        if ($n !== 1) {
            throw new AdminActionError('這筆申訴已經處理過了');
        }
        $typeText = label(APPEAL_TYPE_LABELS, $a['appeal_type']);
        $resultText = label(APPEAL_STATUS_LABELS, $decision);
        admin_log($adminId, $decision === 'approved' ? 'approve_appeal' : 'reject_appeal', 'appeal', $appealId, $typeText . '；' . ($effect !== '' ? $effect . '；' : '') . '回覆：' . $reply);
        notify($userId, 'appeal_result', '您的' . $typeText . '（#' . $appealId . '）處理結果：' . $resultText . ($effect !== '' ? '，' . $effect : '') . '。', 'appeal.php');
        if ($a['appeal_type'] === 'block' && $u !== null) {
            // 封鎖申訴結果屬於重要通知，要寄 Email
            admin_defer_mail($u['email'], '【二手書媒合】封鎖申訴處理結果：' . $resultText, admin_mail_body(
                $u['nickname'],
                "您提出的帳號封鎖申訴（#{$appealId}）處理結果：{$resultText}。\n管理員回覆：{$reply}\n\n"
                . ($decision === 'approved' && $effect !== ''
                    ? '您的帳號已解除封鎖，現在可以重新登入：' . absolute_url('login.php')
                    : '您的帳號仍維持封鎖。')
            ));
        }
        return $resultText . ($effect !== '' ? '（' . $effect . '）' : '');
    });
}

// ---------------------------------------------------------------- 統計

/** 檢舉的審查期限：建立時間 + N 個工作日（略過週六、週日） */
function report_deadline(string $createdAt, int $businessDays = REPORT_SLA_BUSINESS_DAYS): DateTimeImmutable
{
    $t = new DateTimeImmutable($createdAt);
    $added = 0;
    while ($added < $businessDays) {
        $t = $t->modify('+1 day');
        if ((int)$t->format('N') <= 5) {
            $added++;
        }
    }
    return $t;
}

/** 是否已超過 2 個工作日未處理 */
function report_is_overdue(string $createdAt, ?DateTimeImmutable $now = null): bool
{
    return ($now ?? new DateTimeImmutable()) > report_deadline($createdAt);
}

/** 逾期未處理的檢舉編號 */
function overdue_report_ids(): array
{
    $ids = [];
    foreach (db_all("SELECT id, created_at FROM reports WHERE status = 'open'") as $r) {
        if (report_is_overdue((string)$r['created_at'])) {
            $ids[] = (int)$r['id'];
        }
    }
    return $ids;
}

/** 待審查使用者：成立＋未處理檢舉累計 ≥ 門檻、且目前未被封鎖 */
function admin_flagged_users(int $limit = 100): array
{
    return db_all(
        "SELECT u.id, u.email, u.nickname, u.school, u.status,
                COUNT(*) AS report_count,
                COALESCE(SUM(r.status = 'open'), 0) AS open_count,
                COALESCE(SUM(r.status = 'resolved'), 0) AS resolved_count
           FROM reports r JOIN users u ON u.id = r.reported_user_id
          WHERE r.status IN ('open', 'resolved') AND u.status = 'active'
          GROUP BY u.id, u.email, u.nickname, u.school, u.status
         HAVING COUNT(*) >= ?
          ORDER BY report_count DESC, u.id
          LIMIT ?",
        [REPORT_REVIEW_THRESHOLD, $limit]
    );
}

/**
 * 評價異常：7 天內收到 ≥3 則 ≤2 星評價的使用者（received）、7 天內給出 ≥3 則 ≤2 星評價的使用者（given）。
 * 已隱藏的評價不計入（管理員處理後異常即消失）。
 */
function review_anomalies(): array
{
    $params = [REVIEW_LOW_RATING, REVIEW_ANOMALY_DAYS, REVIEW_ANOMALY_MIN];
    return [
        'received' => db_all(
            'SELECT u.id, u.nickname, u.email, u.status, COUNT(*) AS low_count, MAX(r.created_at) AS last_at
               FROM reviews r JOIN users u ON u.id = r.reviewee_id
              WHERE r.rating <= ? AND r.is_hidden = 0 AND r.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
              GROUP BY u.id, u.nickname, u.email, u.status
             HAVING COUNT(*) >= ?
              ORDER BY low_count DESC, u.id',
            $params
        ),
        'given' => db_all(
            'SELECT u.id, u.nickname, u.email, u.status, COUNT(*) AS low_count, MAX(r.created_at) AS last_at
               FROM reviews r JOIN users u ON u.id = r.reviewer_id
              WHERE r.rating <= ? AND r.is_hidden = 0 AND r.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
              GROUP BY u.id, u.nickname, u.email, u.status
             HAVING COUNT(*) >= ?
              ORDER BY low_count DESC, u.id',
            $params
        ),
    ];
}

function admin_dashboard_stats(): array
{
    $anomalies = review_anomalies();
    return [
        'open_reports'    => (int)db_value("SELECT COUNT(*) FROM reports WHERE status = 'open'"),
        'overdue_reports' => count(overdue_report_ids()),
        'pending_appeals' => (int)db_value("SELECT COUNT(*) FROM appeals WHERE status = 'pending'"),
        'hidden_notes'    => (int)db_value("SELECT COUNT(*) FROM notes WHERE status = 'hidden'"),
        'flagged_users'   => count(admin_flagged_users()),
        'review_anomalies' => count($anomalies['received']) + count($anomalies['given']),
        'blocked_users'   => (int)db_value("SELECT COUNT(*) FROM users WHERE status = 'blocked'"),
        'taken_down'      => (int)db_value("SELECT COUNT(*) FROM products WHERE status = 'taken_down'"),
    ];
}

// ---------------------------------------------------------------- 版面

/** 後台頁首：載入 admin.css / admin.js，並輸出後台選單 */
function admin_header(string $title): void
{
    render_header($title . '｜管理後台', ['css' => ['admin.css'], 'js' => ['admin.js']]);
    echo admin_nav();
}

function admin_nav(): string
{
    $items = [
        'index.php'    => ['儀表板', null],
        'reports.php'  => ['檢舉', (int)db_value("SELECT COUNT(*) FROM reports WHERE status = 'open'")],
        'appeals.php'  => ['申訴', (int)db_value("SELECT COUNT(*) FROM appeals WHERE status = 'pending'")],
        'users.php'    => ['使用者', null],
        'listings.php' => ['商品', null],
        'notes.php'    => ['共筆', (int)db_value("SELECT COUNT(*) FROM notes WHERE status = 'hidden'")],
        'reviews.php'  => ['評價', null],
        'logs.php'     => ['操作紀錄', null],
    ];
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $current = ['user.php' => 'users.php', 'report.php' => 'reports.php'][$current] ?? $current;
    $html = '<nav class="admin-nav" aria-label="管理後台選單">';
    foreach ($items as $href => [$text, $count]) {
        $active = $href === $current ? ' class="active" aria-current="page"' : '';
        $badge = $count ? ' <span class="badge">' . (int)$count . '</span>' : '';
        $html .= '<a href="' . e(url('admin/' . $href)) . '"' . $active . '>' . e($text) . $badge . '</a>';
    }
    return $html . '</nav>';
}

/** 後台頁面中被檢舉對象的連結（後台管理頁） */
function admin_target_link(string $type, ?int $id): string
{
    if ($id === null) {
        return '';
    }
    return match ($type) {
        'user'    => 'admin/user.php?id=' . $id,
        'product' => 'admin/listings.php?id=' . $id,
        'note'    => 'admin/notes.php?id=' . $id,
        'review'  => 'admin/reviews.php?id=' . $id,
        'report'  => 'admin/report.php?id=' . $id,
        'appeal'  => 'admin/appeals.php?id=' . $id . '&status=all',
        'order'   => 'order.php?id=' . $id,
        default   => '',
    };
}
